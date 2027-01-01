<?php

declare(strict_types=1);

namespace App\Services\Site;

use App\Constants\ProductType;
use App\Models\Product;
use App\Models\User;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class SiteProductQuoteService
{
    public function __construct(
        private CheckoutService $checkoutService,
        private CheckoutSecurityService $checkoutSecurityService,
        private CouponService $couponService,
        private ?AgentDiscountService $agentDiscountService = null,
    ) {}

    public function resolveQuotePayload(int $productId, array $validated, array $requestContext = []): ?array
    {
        $product = $this->findSaleProductForQuote($productId);

        if (! $product) {
            return null;
        }

        $user = $requestContext['user'] ?? null;

        return $user instanceof User
            ? $this->quoteForUser($product, $validated, $user, $requestContext)
            : $this->quote($product, $validated, $requestContext);
    }

    public function quote(Product $product, array $validated, array $requestContext = []): array
    {
        $billingCycle = (string) $validated['billing_cycle'];
        $quantity = max((int) ($validated['quantity'] ?? 1), 1);
        $userId = (int) ($requestContext['user_id'] ?? 0);
        $normalizedConfig = $this->checkoutService->normalizeConfig($product, (array) ($validated['config'] ?? []));
        $quote = $this->checkoutService->quote($product, $billingCycle, $normalizedConfig, $quantity);

        // 访客询价也应用客户组折扣（未登录 → 默认客户组）：
        // 商品卡对访客展示的就是这个折扣价，询价数字必须与卡片一致，否则是虚假标价。
        // 没配默认客户组时 apply() 返回原价，行为与从前完全相同。
        // 与 CheckoutService 同口径：配置项级 discount_exempt 豁免部分不进折扣基数，打折后原样叠加。
        $originalAmount = (float) ($quote['total_amount'] ?? 0);
        $exemptConfigAmount = array_key_exists('discount_exempt_amount', $quote)
            ? (float) ($quote['discount_exempt_amount'] ?? 0)
            : (float) ($quote['discount_exempt_config_amount'] ?? 0);
        $discountBaseAmount = array_key_exists('discount_base_amount', $quote)
            ? (float) ($quote['discount_base_amount'] ?? 0)
            : (array_key_exists('discountable_config_amount', $quote)
                ? Money::add(
                    (float) ($quote['base_amount'] ?? 0),
                    (float) ($quote['discountable_config_amount'] ?? 0),
                    (float) ($quote['setup_fee'] ?? 0),
                )
                : $originalAmount);
        $pricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, null, $discountBaseAmount);
        $discountableSubtotal = (float) $pricing['discounted_amount'];
        $subtotalAmount = Money::add($discountableSubtotal, $exemptConfigAmount);
        $effectiveCostAmount = $exemptConfigAmount > 0
            ? Money::add((string) $pricing['cost_amount'], (string) $exemptConfigAmount)
            : (float) $pricing['cost_amount'];

        $coupon = $userId > 0
            ? $this->couponService->previewOwnedCoupon(
                isset($validated['user_coupon_id']) ? (int) $validated['user_coupon_id'] : null,
                $userId,
                $product,
                $billingCycle,
                $discountableSubtotal,
                'new'
            )
            : null;
        $availableCoupons = $userId > 0
            ? $this->couponService->availableCouponsForCheckout(
                $userId,
                $product,
                $billingCycle,
                $discountableSubtotal,
                'new'
            )
            : [];

        $discountAmount = (float) ($coupon['discount_amount'] ?? 0);
        $quote['original_total_amount'] = number_format($originalAmount, 2, '.', '');
        $quote['discount_kind'] = (string) ($pricing['discount_kind'] ?? '');
        $quote['agent_discount_rate'] = number_format((float) $pricing['discount_rate'], 2, '.', '');
        $quote['agent_discount_amount'] = number_format((float) $pricing['discount_amount'], 2, '.', '');
        $quote['agent_amount'] = number_format($subtotalAmount, 2, '.', '');
        $quote['cost_amount'] = number_format($effectiveCostAmount, 2, '.', '');
        $quote['agent_group_id'] = $pricing['agent_group_id'];
        $quote['agent_group_name'] = $pricing['agent_group_name'];
        $quote['customer_group_id'] = $pricing['customer_group_id'] ?? null;
        $quote['customer_group_name'] = $pricing['customer_group_name'] ?? null;
        $quote['product_discount_group_id'] = $pricing['product_discount_group_id'];
        $quote['cost_rate'] = number_format((float) $pricing['cost_rate'], 2, '.', '');
        $quote['subtotal_amount'] = number_format($subtotalAmount, 2, '.', '');
        $quote['discount_amount'] = number_format($discountAmount, 2, '.', '');
        $quote['total_amount'] = number_format(CheckoutService::payableAmount($subtotalAmount, $discountAmount, $effectiveCostAmount), 2, '.', '');
        $quote['coupon'] = $coupon;
        $quote['user_coupon_id'] = (int) ($coupon['user_coupon_id'] ?? 0);
        $quote['available_coupons'] = array_values(array_filter(
            $availableCoupons,
            static fn (array $coupon): bool => Money::add((float) $coupon['final_amount'], $exemptConfigAmount) >= Money::round($effectiveCostAmount)
        ));

        $securityPayload = $this->checkoutSecurityService->issueQuoteToken(
            (int) $product->id,
            $billingCycle,
            $normalizedConfig,
            $quote,
            [
                'user_id' => $userId,
                'request_id' => (string) ($requestContext['request_id'] ?? ''),
                'ip_address' => (string) ($requestContext['ip_address'] ?? ''),
                'upstream_purchase_fingerprint' => $this->managedFingerprint($product),
            ]
        );

        return array_merge($quote, $securityPayload);
    }

    public function quoteForUser(Product $product, array $validated, ?User $user = null, array $requestContext = []): array
    {
        $billingCycle = (string) $validated['billing_cycle'];
        $quantity = max((int) ($validated['quantity'] ?? 1), 1);
        $normalizedConfig = $this->checkoutService->normalizeConfig($product, (array) ($validated['config'] ?? []));
        $quote = $this->checkoutService->quote($product, $billingCycle, $normalizedConfig, $quantity);
        $originalAmount = (float) ($quote['total_amount'] ?? 0);
        $exemptConfigAmount = array_key_exists('discount_exempt_amount', $quote)
            ? (float) ($quote['discount_exempt_amount'] ?? 0)
            : (float) ($quote['discount_exempt_config_amount'] ?? 0);
        $discountBaseAmount = array_key_exists('discount_base_amount', $quote)
            ? (float) ($quote['discount_base_amount'] ?? 0)
            : (array_key_exists('discountable_config_amount', $quote)
                ? Money::add(
                    (float) ($quote['base_amount'] ?? 0),
                    (float) ($quote['discountable_config_amount'] ?? 0),
                    (float) ($quote['setup_fee'] ?? 0),
                )
                : $originalAmount);
        $pricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, $user, $discountBaseAmount);
        $discountableSubtotal = (float) $pricing['discounted_amount'];
        $agentAmount = Money::add($discountableSubtotal, $exemptConfigAmount);
        $effectiveCostAmount = $exemptConfigAmount > 0
            ? Money::add((string) $pricing['cost_amount'], (string) $exemptConfigAmount)
            : (float) $pricing['cost_amount'];
        $userId = (int) ($user->id ?? ($requestContext['user_id'] ?? 0));
        $coupon = $userId > 0
            ? $this->couponService->previewOwnedCoupon(
                isset($validated['user_coupon_id']) ? (int) $validated['user_coupon_id'] : null,
                $userId,
                $product,
                $billingCycle,
                $discountableSubtotal,
                'new'
            )
            : null;
        $discountAmount = (float) ($coupon['discount_amount'] ?? 0);
        $quote['original_total_amount'] = number_format($originalAmount, 2, '.', '');
        $quote['discount_kind'] = (string) ($pricing['discount_kind'] ?? '');
        $quote['agent_discount_rate'] = number_format((float) $pricing['discount_rate'], 2, '.', '');
        $quote['agent_discount_amount'] = number_format((float) $pricing['discount_amount'], 2, '.', '');
        $quote['agent_amount'] = number_format($agentAmount, 2, '.', '');
        $quote['cost_amount'] = number_format($effectiveCostAmount, 2, '.', '');
        $quote['agent_group_id'] = $pricing['agent_group_id'];
        $quote['agent_group_name'] = $pricing['agent_group_name'];
        $quote['customer_group_id'] = $pricing['customer_group_id'] ?? null;
        $quote['customer_group_name'] = $pricing['customer_group_name'] ?? null;
        $quote['product_discount_group_id'] = $pricing['product_discount_group_id'];
        $quote['cost_rate'] = number_format((float) $pricing['cost_rate'], 2, '.', '');
        $quote['subtotal_amount'] = number_format($agentAmount, 2, '.', '');
        $quote['discount_amount'] = number_format($discountAmount, 2, '.', '');
        $quote['total_amount'] = number_format(CheckoutService::payableAmount($agentAmount, $discountAmount, $effectiveCostAmount), 2, '.', '');
        $quote['coupon'] = $coupon;
        $quote['user_coupon_id'] = (int) ($coupon['user_coupon_id'] ?? 0);

        $availableCoupons = $userId > 0
            ? $this->couponService->availableCouponsForCheckout($userId, $product, $billingCycle, $discountableSubtotal, 'new')
            : [];
        $quote['available_coupons'] = array_values(array_filter(
            $availableCoupons,
            static fn (array $coupon): bool => Money::add((float) $coupon['final_amount'], $exemptConfigAmount) >= Money::round($effectiveCostAmount)
        ));

        return array_merge($quote, $this->checkoutSecurityService->issueQuoteToken(
            (int) $product->id,
            $billingCycle,
            $normalizedConfig,
            $quote,
            [
                'user_id' => $userId,
                'request_id' => (string) ($requestContext['request_id'] ?? ''),
                'ip_address' => (string) ($requestContext['ip_address'] ?? ''),
                'upstream_purchase_fingerprint' => $this->managedFingerprint($product),
            ]
        ));
    }

    private function managedFingerprint(Product $product): ?string
    {
        if (! app()->bound(ProviderResolver::class) && ! app()->bound(ProviderRegistry::class)) {
            return null;
        }

        if (! app(ProviderResolver::class)->resolveForProduct($product)->supports(ProvidesManagedProductImport::class)) {
            return null;
        }

        return $this->checkoutService->managedUpstreamPurchaseFingerprint($product);
    }

    /**
     * 开放接口等只读场景复用官网报价的同一可见商品边界：
     * 上架 + 已挂分组 + 三层分组全部可见 + 商品类型未被后台隐藏。
     */
    public function findVisibleSaleProduct(int $productId): ?Product
    {
        $product = $this->saleProductQuery()->whereKey($productId)->first();

        return $product instanceof Product ? $product : null;
    }

    /**
     * 按商品编号批量读取可见在售商品，返回以整数 id 为键的集合。
     *
     * @param  array<int, int|string>  $productIds
     * @return EloquentCollection<int, Product>
     */
    public function findVisibleSaleProducts(array $productIds): EloquentCollection
    {
        $ids = array_values(array_filter(
            array_map('intval', $productIds),
            static fn (int $id): bool => $id > 0
        ));
        if ($ids === []) {
            return new EloquentCollection;
        }

        /** @var EloquentCollection<int, Product> $products */
        $products = $this->saleProductQuery()->whereKey($ids)->get();

        return $products->keyBy(static fn (Product $product): int => (int) $product->id);
    }

    /**
     * @return Builder<Product>
     */
    private function saleProductQuery(): Builder
    {
        $visibleProductTypes = ProductType::visibleValues();

        if ($visibleProductTypes === []) {
            return Product::query()->whereRaw('1 = 0');
        }

        return Product::query()
            ->onSale()
            ->whereNotNull('product_group_id')
            ->withVisibleProductGroupPath($visibleProductTypes);
    }

    private function findSaleProductForQuote(int $productId): ?Product
    {
        return $this->saleProductQuery()
            ->select([
                'id',
                'product_group_id',
                'service_type_code',
                'product_type',
                'pricing',
                'setup_fee',
                'setup_fees',
                'config_options',
                'purchase_requires',
                'product_discount_group_id',
                // 试用与付款类型必须在列里：报价链路要读 trialPrice()/
                // trialCycleType()/hasTrial()，漏列会静默读到 0 ——
                // 正是「选中试用后合计显示 ¥0.00」的成因（生产实测 2630）。
                ...Product::optionalSelectColumns([
                    'pay_type',
                    'allow_qty',
                    'trial_enabled',
                    'trial_days',
                    'trial_price',
                    'trial_once_per_user',
                    'trial_cycle_type',
                    'trial_max_per_user',
                    'trial_num_rule',
                    'trial_conditions',
                ]),
            ])
            ->whereKey($productId)
            ->first();
    }
}
