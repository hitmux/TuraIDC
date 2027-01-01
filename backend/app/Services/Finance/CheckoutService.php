<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\User;
use App\Models\UserSocialBinding;
use App\Services\Order\Concerns\HandlesOrderCalculation;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductFullPathResolver;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\DownstreamOrderIdentity;
use App\Support\DatabaseSchema;
use App\Support\Money;
use App\Support\OrderInvoiceNoGenerator;
use App\Support\ProductConfigOptionPresenter;
use App\Support\ProductPayType;
use App\Support\StockReservation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 账单购买结算服务（Invoice-first Checkout）
 * 直接创建 Invoice，Order 仅作为内部开通投影，不对用户展示为交易主模型。
 */
class CheckoutService
{
    use HandlesOrderCalculation;

    // RANGE_TYPES / OS_TYPES / BILLING_CYCLE_MONTHS / TYPE_FIELD_MAP 已移入 HandlesOrderCalculation Trait

    public function __construct(
        private InvoiceService $invoiceService,
        private PaymentService $paymentService,
        private ProductCatalogService $productCatalogService,
        private CheckoutSecurityService $checkoutSecurityService,
        private CouponService $couponService,
        private OperationLogService $operationLogService,
        private AdminOrderNotificationService $adminOrderNotificationService,
        private ?AgentDiscountService $agentDiscountService = null,
        private ?ProductDisplayNameResolver $productDisplayNameResolver = null,
    ) {}

    /**
     * 只读购买选项：供开放接口/上游协议展示当前商品可售周期与配置项。
     * 不签发报价、不预占库存、不改变普通下单流程。
     *
     * @return array<string, mixed>
     */
    public function purchaseOptions(Product $product): array
    {
        $cycles = [];
        foreach (array_keys((array) $product->pricing) as $cycle) {
            if (BillingCycle::months((string) $cycle) === null
                || BillingCycle::normalize((string) $cycle) === BillingCycle::ON_TRIAL
                || $product->getPriceByBillingCycle((string) $cycle) <= 0) {
                continue;
            }

            $cycles[] = ['code' => $cycle, 'label' => BillingCycle::label($cycle)];
        }
        usort($cycles, fn (array $left, array $right): int => BillingCycle::sortRank((string) $left['code']) <=> BillingCycle::sortRank((string) $right['code']));

        $options = [];
        foreach ($this->chargeableConfigOptions($product) as $item) {
            $key = $this->parseField($item);
            if ($key === '') {
                continue;
            }

            $option = [
                'key' => $key,
                'name' => $this->resolveConfigLabel($item, $key),
                'required' => (int) ($item['required'] ?? 0) === 1,
            ];
            if (ProductConfigOptionPresenter::isRangeOptionType((int) ($item['option_type'] ?? 0))
                || ($item['option_mode'] ?? '') === 'range') {
                $min = max(0, (int) ($item['qty_minimum'] ?? 0));
                $max = (int) ($item['qty_maximum'] ?? 0);
                if ($max > 0 && $max >= $min) {
                    $options[] = [...$option, 'type' => 'range', 'min' => $min, 'max' => $max, 'step' => (int) ($item['qty_step'] ?? 1), 'unit' => (string) ($item['unit'] ?? '')];
                }

                continue;
            }

            $choices = $this->purchaseConfigChoices($item, $key);
            if ($choices !== []) {
                $options[] = [...$option, 'type' => 'select', 'choices' => $choices];
            }
        }

        return [
            'product_id' => (int) $product->id,
            'billing_cycles' => $cycles,
            'config_options' => $options,
        ];
    }

    /**
     * 目录/导入起价使用本地价表：逐周期取每个必选项的最低可选配置价，并按
     * discount_exempt（管理端 is_discount=false）拆出可打折与豁免金额；子项初装费另计，
     * 供调用方与 priceQuoteForUser() 同口径计算起价。
     *
     * @param  array<int, string>  $cycles
     * @param  array<int, string>  $optionalFields
     * @return array<string, array{discountable: float, exempt: float, setup_fee: float}>
     */
    public function minimumLocalConfigBreakdown(Product $product, array $cycles, array $optionalFields): array
    {
        $amounts = [];
        foreach ($cycles as $cycle) {
            $amounts[$cycle] = ['discountable' => 0.0, 'exempt' => 0.0, 'setup_fee' => 0.0];
        }

        foreach ($this->chargeableConfigOptions($product) as $item) {
            $field = $this->parseField($item);
            if ($field === '' || $field === 'os' || (int) ($item['option_type'] ?? 0) === 5
                || (empty($item['required']) && in_array($field, $optionalFields, true))) {
                continue;
            }
            $range = ProductConfigOptionPresenter::isRangeOptionType((int) ($item['option_type'] ?? 0))
                || ($item['option_mode'] ?? '') === 'range';
            $exempt = (bool) ($item['discount_exempt'] ?? false);

            foreach ($cycles as $cycle) {
                $minimumAmount = INF;
                $setupAtMinimum = 0.0;
                foreach ((array) ($item['sub'] ?? []) as $sub) {
                    if (! empty($sub['hidden'])) {
                        continue;
                    }
                    $subSetup = 0.0;
                    if ($range) {
                        // 单个阶梯的增量非负，只需比较各可选阶梯中第一个符合步长的值。
                        $start = (int) ($item['qty_minimum'] ?? 0);
                        $step = max((int) ($item['qty_step'] ?? 1), 1);
                        $value = $start + (int) ceil(max(0, (int) ($sub['qty_minimum'] ?? 0) - $start) / $step) * $step;
                        if ($value > min((int) ($item['qty_maximum'] ?? 0), (int) ($sub['qty_maximum'] ?? ($item['qty_maximum'] ?? 0)))) {
                            continue;
                        }
                        $amount = (float) $this->calculateRangeOptionExtraDetail($item, $cycle, [$field => $value], $field)['amount'];
                    } else {
                        $extra = $this->findSelectedOptionExtra(
                            $item,
                            (string) ($sub['option_name_first'] ?? $sub['option_name'] ?? $sub['id'] ?? ''),
                            $cycle
                        );
                        $amount = (float) $extra['amount'];
                        $subSetup = max((float) $extra['setup_fee'], 0.0);
                    }
                    $amount = max(0.0, $amount);
                    if ($amount < $minimumAmount || ($amount === $minimumAmount && $subSetup < $setupAtMinimum)) {
                        $minimumAmount = $amount;
                        $setupAtMinimum = $subSetup;
                    }
                }
                if ($minimumAmount === INF) {
                    continue;
                }
                $bucket = $exempt ? 'exempt' : 'discountable';
                $amounts[$cycle][$bucket] = Money::add($amounts[$cycle][$bucket], $minimumAmount);
                $amounts[$cycle]['setup_fee'] = Money::add($amounts[$cycle]['setup_fee'], $setupAtMinimum);
            }
        }

        return $amounts;
    }

    /**
     * 兼容只加总配置周期价的调用方（不含子项初装费，初装费见 minimumLocalConfigBreakdown）。
     *
     * @param  array<int, string>  $cycles
     * @param  array<int, string>  $optionalFields
     * @return array<string, float>
     */
    public function minimumLocalConfigAmounts(Product $product, array $cycles, array $optionalFields): array
    {
        $amounts = [];
        foreach ($this->minimumLocalConfigBreakdown($product, $cycles, $optionalFields) as $cycle => $breakdown) {
            $amounts[$cycle] = Money::add($breakdown['discountable'], $breakdown['exempt']);
        }

        return $amounts;
    }

    /**
     * 对 quote() 结果应用与结算一致的折扣拆分：
     * 折扣基数 = base_amount + setup_fee + discountable_config_amount；
     * discount_exempt_config_amount（is_discount=false）不参与折扣，折后原样加回。
     * 标准价（price_basis=standard）或没有登录账号时直接返回原价，
     * 不调用 AgentDiscountService，避免 null 用户回退到默认客户组折扣。
     *
     * @param  array<string, mixed>  $quote  quote() 的返回结构
     * @return array{amount: float, original_amount: float, discount_base_amount: float, discount_exempt_amount: float, rate: float, standard: bool, pricing: array<string, mixed>}
     */
    public function priceQuoteForUser(Product $product, ?User $user, array $quote, bool $standard = false): array
    {
        $discountBaseAmount = Money::add(
            (float) ($quote['discountable_config_amount'] ?? 0),
            (float) ($quote['base_amount'] ?? 0),
            (float) ($quote['setup_fee'] ?? 0),
        );
        $exemptConfigAmount = Money::round((float) ($quote['discount_exempt_config_amount'] ?? 0));
        $originalAmount = Money::round((float) ($quote['total_amount'] ?? 0));

        if ($standard || ! $user instanceof User) {
            $amount = Money::round($originalAmount);

            return [
                'amount' => $amount,
                'original_amount' => $amount,
                'discount_base_amount' => Money::round($discountBaseAmount),
                'discount_exempt_amount' => Money::round($exemptConfigAmount),
                'rate' => 1.0,
                'standard' => true,
                'pricing' => [
                    'discount_kind' => 'standard',
                    'discount_source' => 'standard',
                    'original_amount' => $amount,
                    'discounted_amount' => $amount,
                    'discount_amount' => 0.0,
                    'discount_rate' => 100.0,
                    'cost_rate' => 0.0,
                    'cost_amount' => 0.0,
                    'agent_group_id' => null,
                    'agent_group_name' => null,
                    'product_discount_group_id' => null,
                    'customer_group_id' => null,
                    'customer_group_name' => null,
                ],
            ];
        }

        $pricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, $user, $discountBaseAmount);
        $amount = Money::add((float) $pricing['discounted_amount'], $exemptConfigAmount);

        return [
            'amount' => $amount,
            'original_amount' => $originalAmount,
            'discount_base_amount' => Money::round($discountBaseAmount),
            'discount_exempt_amount' => Money::round($exemptConfigAmount),
            'rate' => (float) $pricing['discount_rate'] / 100,
            'standard' => false,
            'pricing' => $pricing,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function purchaseConfigChoices(array $item, string $field): array
    {
        // 只有未配置子项的商品才读旧参数串，避免把隐藏子项从参数串重新暴露。
        $children = ($item['sub'] ?? []) !== [] ? $item['sub'] : $this->parseConfigParameterOptions((string) ($item['parameter'] ?? ''));
        $choices = [];

        foreach ((array) $children as $child) {
            if ((int) ($child['hidden'] ?? 0) === 1) {
                continue;
            }

            $value = (string) ($child['value'] ?? $child['option_name_first'] ?? $child['id'] ?? '');
            if ($value === '') {
                continue;
            }

            try {
                if ($this->normalizeConfigValue($item, $field, $value) !== $value) {
                    continue;
                }
            } catch (BusinessException) {
                continue;
            }

            $label = trim((string) ($child['version'] ?? $child['label'] ?? $child['option_name'] ?? ''));
            $choices[$value] ??= ['value' => $value, 'label' => $label === '' ? $value : $label];
        }

        return array_values($choices);
    }

    /**
     * 创建新购账单
     */
    public function create(int $userId, array $data, array $context = [], ?\Closure $onCreated = null): Invoice
    {
        $productId = (int) ($data['product_id'] ?? 0);
        $billingCycle = trim((string) ($data['billing_cycle'] ?? ''));
        $quantity = max((int) ($data['quantity'] ?? 1), 1);
        $rawConfig = (array) ($data['config'] ?? []);
        $quoteToken = trim((string) ($data['quote_token'] ?? ''));
        $userCouponId = (int) ($data['user_coupon_id'] ?? 0);
        $idempotencyKey = trim((string) ($context['idempotency_key'] ?? ''));
        $startedAt = microtime(true);

        throw_if($productId <= 0, new BusinessException('商品信息错误'));
        throw_if($billingCycle === '', new BusinessException('计费周期不能为空'));
        // 当前履约链路按单笔订单开通单台实例并锁定单台续费基价；
        // 在按 quantity 拆台履约落地前，无论商品是否标记 allow_qty，一律拒绝 quantity > 1，
        // 避免收 N 倍款、扣 N 份库存却只开通 1 台且将 N 倍总价锁为单台续费原价。
        throw_if($quantity > 1, new BusinessException('当前暂不支持单笔订单多件开通，请分单下单', 42200, 422));
        throw_if($quoteToken === '', new BusinessException('报价凭证已失效，请刷新配置后重试'));
        throw_if($idempotencyKey === '', new BusinessException('请求缺少幂等标识，请刷新页面后重试'));

        $lockKey = 'lock:invoice:create:'.$userId.':'.sha1($idempotencyKey);

        try {
            $invoice = Cache::lock($lockKey, 20)->block(5, function () use (
                $userId,
                $productId,
                $billingCycle,
                $quantity,
                $rawConfig,
                $quoteToken,
                $userCouponId,
                $idempotencyKey,
                $onCreated,
                $context
            ) {
                $idempotentInvoiceId = $this->checkoutSecurityService->resolveIdempotentInvoiceId($userId, $idempotencyKey)
                    ?: (int) Invoice::query()->where('user_id', $userId)->where('idempotency_key', $idempotencyKey)->value('id');
                if ($idempotentInvoiceId) {
                    $existing = $this->freshCheckoutInvoice($idempotentInvoiceId);
                    if ($existing) {
                        return $existing;
                    }
                }

                // 远端报价和库存读取都必须在本地预留事务之前完成。
                $preflight = $this->inspectBeforeCheckout($productId, $billingCycle, $quantity, $rawConfig);

                return DB::transaction(function () use (
                    $userId,
                    $productId,
                    $billingCycle,
                    $quantity,
                    $quoteToken,
                    $userCouponId,
                    $idempotencyKey,
                    $preflight,
                    $onCreated,
                    $context
                ) {
                    // 统一锁序：User -> Supplier -> Product -> Coupon -> UserCoupon，避免与取消/付款链路发生 AB-BA 死锁
                    $user = User::query()->lockForUpdate()->findOrFail($userId);
                    $supplierId = (int) ($preflight['binding']['supplier_id'] ?? 0);
                    if ($supplierId > 0) {
                        // 同供应商的多个本地商品可能共享同一份上游库存。只在本地预留阶段互斥。
                        $supplier = Supplier::query()->lockForUpdate()->find($supplierId);
                        throw_if(! $supplier instanceof Supplier || (int) $supplier->status !== 1,
                            new BusinessException('商品的上游供应商不可用，请稍后重试', 50301, 503));
                    }
                    $product = Product::query()->lockForUpdate()->findOrFail($productId);
                    throw_if($product->status !== 1, new BusinessException('产品已下架'));
                    $this->assertBillingCycleAllowedForProduct($product, $billingCycle);
                    throw_if(
                        $this->checkoutBindingIdentity(StockReservation::lockUpstreamBinding($product), lock: true) !== $preflight['binding'],
                        new BusinessException('商品的上游绑定已变更，请稍后重试', 50301, 503)
                    );
                    throw_if($this->checkoutPricingIdentity($product) !== $preflight['pricing'],
                        new BusinessException('商品价格或选配已更新，请刷新配置后重试'));
                    $product->loadMissing('supplier');
                    // 上游实时库存校验已移到事务外（见 inspectStockBeforeCheckout）。
                    // 它走 strict 模式：不读缓存、直接打上游面板，并把结果回写 products.stock。
                    // 原来在这里执行 = 持着 products 行锁做一次网络往返（最坏 60 秒），
                    // 同一商品的其他用户全部阻塞在这把行锁上，超过
                    // innodb_lock_wait_timeout（默认 50 秒）直接 SQLSTATE 1205 → 下单 500。

                    // free 周期只属于 pay_type=free 的免费领取商品；付费商品带 free 进来
                    // 不能借零元豁免绕过金额校验（quote() 内同样拦截，这里是结算入口的兜底）。
                    throw_if(
                        $billingCycle === BillingCycle::FREE && $product->payType() !== ProductPayType::FREE,
                        new BusinessException('无效的计费周期')
                    );

                    $normalizedConfig = $preflight['config'];
                    // V10 报价绑定上游采购指纹；受托管的固定套餐始终冻结绑定身份。
                    $managedImport = app(ProviderResolver::class)
                        ->resolveForProduct($product)
                        ->supports(ProvidesManagedProductImport::class);
                    $upstreamPurchaseFingerprint = (($context['enforce_upstream_purchase_fingerprint'] ?? false) === true || $managedImport)
                        ? $this->managedUpstreamPurchaseFingerprint($product)
                        : null;
                    $fingerprintConfig = $upstreamPurchaseFingerprint === null
                        ? $normalizedConfig
                        : $normalizedConfig + ['_upstream_purchase_fingerprint' => $upstreamPurchaseFingerprint];
                    $fingerprint = $this->checkoutSecurityService->buildCheckoutFingerprint(
                        $product->id, $billingCycle, $quantity, $fingerprintConfig, $userCouponId
                    );
                    // 同一对接账号可能代多个下游客户在短时间内购买完全相同的配置；
                    // 只有同一外部订单（相同幂等键）允许按请求指纹复用未付账单。
                    if (($context['isolate_external_order'] ?? false) === true) {
                        $fingerprint = hash('sha256', $idempotencyKey.'|'.$fingerprint);
                    }

                    $recentInvoiceId = $this->checkoutSecurityService->resolveFingerprintInvoiceId($userId, $fingerprint);
                    if ($recentInvoiceId) {
                        $recent = $this->freshCheckoutInvoice($recentInvoiceId);
                        if ($recent instanceof Invoice && $this->isReusableByFingerprint($recent)) {
                            $this->checkoutSecurityService->rememberCreatedInvoice($userId, $idempotencyKey, $fingerprint, (int) $recent->id);

                            return $recent;
                        }
                    }

                    // DB 层幂等兜底：volatile 缓存映射只有 15 分钟 TTL，驱逐/重启后同一幂等键的
                    // 重试仍必须复用既有账单，不能重复建单扣费。invoices 上有
                    // (user_id, idempotency_key) 唯一索引兜住并发极端场景：后到者撞索引回滚，
                    // 重试即命中这里。
                    $idempotentInvoiceId = (int) (Invoice::query()
                        ->where('user_id', $userId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->value('id') ?? 0);
                    if ($idempotentInvoiceId > 0) {
                        $idempotentInvoice = $this->freshCheckoutInvoice($idempotentInvoiceId);
                        if ($idempotentInvoice) {
                            $this->checkoutSecurityService->rememberCreatedInvoice($userId, $idempotencyKey, $fingerprint, $idempotentInvoiceId);

                            return $idempotentInvoice;
                        }
                    }

                    // 购买约束与试用资格：在幂等/指纹复用之后、且持有 User + Product 行锁的事务内校验，
                    // 既避免同一请求的幂等重试被自己预占的未付账单误杀，又堵住并发/多件超买超领。
                    $this->assertPurchaseRequires($product, $userId, $quantity);
                    if ($billingCycle === BillingCycle::ON_TRIAL) {
                        $this->assertTrialQualification($product, $user, $quantity);
                    }

                    $quote = $preflight['quote'];
                    // 配置项级 is_discount：豁免的配置项金额与豁免配置项初装费不进折扣基数与优惠券抵扣基数，
                    // 代理/客户组折扣与优惠券均只作用于非豁免部分，且豁免金额纳入成本底价保护。
                    $originalAmount = (float) ($quote['total_amount'] ?? 0);
                    $exemptConfigAmount = array_key_exists('discount_exempt_amount', $quote)
                        ? (float) ($quote['discount_exempt_amount'] ?? 0)
                        : (float) ($quote['discount_exempt_config_amount'] ?? 0);
                    $discountBaseAmount = array_key_exists('discount_base_amount', $quote)
                        ? (float) ($quote['discount_base_amount'] ?? 0)
                        : (array_key_exists('discountable_config_amount', $quote)
                            ? Money::add(
                                (float) ($quote['discountable_config_amount'] ?? 0),
                                (float) ($quote['base_amount'] ?? 0),
                                (float) ($quote['setup_fee'] ?? 0),
                            )
                            : $originalAmount);
                    $agentPricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, $user, $discountBaseAmount);
                    $discountableSubtotal = (float) $agentPricing['discounted_amount'];
                    $amount = Money::add($discountableSubtotal, $exemptConfigAmount);
                    $effectiveCostAmount = $exemptConfigAmount > 0
                        ? Money::add((string) $agentPricing['cost_amount'], (string) $exemptConfigAmount)
                        : (float) $agentPricing['cost_amount'];
                    $agentPricing['agent_amount'] = $amount;
                    $agentPricing['cost_amount'] = $effectiveCostAmount;
                    $quote['original_total_amount'] = $this->formatAmount($originalAmount);
                    $quote['discount_kind'] = (string) ($agentPricing['discount_kind'] ?? '');
                    $quote['agent_discount_rate'] = $this->formatAmount($agentPricing['discount_rate']);
                    $quote['agent_discount_amount'] = $this->formatAmount($agentPricing['discount_amount']);
                    $quote['agent_amount'] = $this->formatAmount($amount);
                    $quote['cost_amount'] = $this->formatAmount($effectiveCostAmount);
                    $quote['agent_group_id'] = $agentPricing['agent_group_id'];
                    $quote['agent_group_name'] = $agentPricing['agent_group_name'];
                    $quote['customer_group_id'] = $agentPricing['customer_group_id'] ?? null;
                    $quote['customer_group_name'] = $agentPricing['customer_group_name'] ?? null;
                    $quote['product_discount_group_id'] = $agentPricing['product_discount_group_id'];
                    $quote['cost_rate'] = $this->formatAmount($agentPricing['cost_rate']);
                    $configPricingSnapshot = $preflight['pricing_snapshot'];
                    if (($context['exclude_setup_fee_from_renewal'] ?? false) === true) {
                        // 新购总额仍含初装费；另存续费原价，供开通锁价与后续续费折扣使用。
                        $configPricingSnapshot['renew_base_amount'] = Money::format(
                            Money::add($quote['base_amount'], $quote['config_amount'])
                        );
                    }
                    if ($upstreamPurchaseFingerprint !== null) {
                        $configPricingSnapshot['upstream_purchase_fingerprint'] = $upstreamPurchaseFingerprint;
                    }
                    $displayNamePayload = $this->resolveProductDisplayNameResolver()->resolveForProduct($product, $normalizedConfig);
                    $productDisplayName = $this->resolveCheckoutProductDisplayName($displayNamePayload);
                    $invoiceConfigSnapshot = $this->withProductDisplaySnapshot($product, $normalizedConfig, $productDisplayName);
                    // 预扣库存并把实际预扣量写入快照：取消/退款侧（StockReservation::restore）
                    // 按该记录精确回补，避免对未预扣订单（库存 0 或 -1 无上限）误加库存
                    if (is_int($preflight['remote_stock']) && $preflight['remote_stock'] >= 0 && $supplierId > 0) {
                        $aliasIds = ProductUpstreamBinding::query()
                            ->where('upstream_product_id', $preflight['binding']['upstream_product_id'])
                            ->whereHas('supplierPluginBinding', fn ($query) => $query->where('supplier_id', $supplierId))
                            ->distinct()
                            ->pluck('product_id')
                            ->map(fn ($id): int => (int) $id)
                            ->all();
                        $reserved = array_sum(StockReservation::openQuantities($aliasIds));
                        throw_if($quantity > $preflight['remote_stock'] - $reserved, new BusinessException('该商品库存不足，无法继续下单'));
                    }
                    $invoiceConfigSnapshot['stock_reserved'] = StockReservation::reserve($product, $quantity);
                    $invoiceConfigSnapshot['stock_unlimited_at_reserve'] = (int) $product->stock === -1;
                    // 试用单可以是 0 元（免费试用）；免费领取（pay_type=free + free 周期）
                    // 同样是 0 元单，但非免费商品严禁通过伪造 billing_cycle=free 绕过金额校验。
                    $isFreeClaim = $billingCycle === BillingCycle::FREE
                        && $product->payType() === ProductPayType::FREE;
                    throw_if(
                        $billingCycle === BillingCycle::FREE && ! $isFreeClaim,
                        new BusinessException('无效的计费周期')
                    );
                    throw_if(
                        ! $isFreeClaim && $amount <= 0,
                        new BusinessException('无效的计费周期')
                    );

                    $couponPayload = $this->couponService->reserveOwnedCouponForInvoice(
                        $userCouponId, $userId, $product, $billingCycle, $discountableSubtotal, InvoiceType::NEW_PURCHASE
                    );
                    $discountAmount = (float) ($couponPayload['discount_amount'] ?? 0);
                    $payableAmount = self::payableAmount($amount, $discountAmount, $effectiveCostAmount);

                    $this->checkoutSecurityService->assertQuoteToken(
                        $quoteToken, $product->id, $billingCycle, $quantity, $normalizedConfig,
                        $this->formatAmount($amount), $this->formatAmount($payableAmount),
                        $couponPayload['user_coupon_id'] ?? $userCouponId,
                        $agentPricing,
                        $userId,
                        $upstreamPurchaseFingerprint
                    );

                    $invoice = Invoice::query()->create([
                        'invoice_no' => Invoice::generateInvoiceNo(),
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'product_spec_snapshot' => $productDisplayName,
                        'product_type_snapshot' => (string) $product->product_type,
                        'coupon_id' => $couponPayload['id'] ?? null,
                        'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                        'coupon_code' => $couponPayload['code'] ?? null,
                        'type' => InvoiceType::NEW_PURCHASE,
                        'amount' => $payableAmount,
                        'discount' => $discountAmount,
                        'billing_cycle' => $billingCycle,
                        'quantity' => $quantity,
                        'config_snapshot' => $invoiceConfigSnapshot,
                        'config_pricing_snapshot' => $configPricingSnapshot,
                        'coupon_snapshot' => $couponPayload,
                        'status' => InvoiceStatus::UNPAID,
                        'due_date' => now()->addDays(7),
                        'trace_id' => (string) ($context['trace_id'] ?? ''),
                        'idempotency_key' => $idempotencyKey,
                    ]);
                    $this->invoiceService->syncProjection($invoice);

                    // 创建 shadow Order 记录：不对用户展示，仅供上游开通链路使用。
                    // Invoice 是用户侧唯一业务凭证；Order 是内部基础设施。
                    $this->createShadowOrderForInvoice(
                        $invoice,
                        $userId,
                        $product,
                        $billingCycle,
                        $quantity,
                        $invoiceConfigSnapshot,
                        $configPricingSnapshot,
                        $productDisplayName,
                        $amount,
                        $discountAmount,
                        $payableAmount,
                        $couponPayload
                    );

                    // 需与账单原子保存的外部订单关联只在首次建单时写入，失败一起回滚。
                    if ($onCreated !== null) {
                        $onCreated($invoice, $product);
                    }

                    // 库存预扣已由 StockReservation::reserve 完成并写入快照（见上方）
                    $this->checkoutSecurityService->rememberCreatedInvoice(
                        $userId, $idempotencyKey, $fingerprint, (int) $invoice->id
                    );

                    $this->operationLogService->write(
                        userId: $userId,
                        userType: 'client',
                        action: 'invoice.create',
                        module: 'invoice',
                        targetId: (int) $invoice->id,
                        detail: [
                            'invoice_no' => (string) $invoice->invoice_no,
                            'product_id' => (int) $product->id,
                            'product_name' => $productDisplayName,
                            'product_full_path' => (string) ($invoiceConfigSnapshot['product_full_path'] ?? ''),
                            'billing_cycle' => $billingCycle,
                            'quantity' => $quantity,
                            'amount' => $this->formatAmount($amount),
                            'discount' => $this->formatAmount($discountAmount),
                            'coupon_code' => (string) ($couponPayload['code'] ?? ''),
                            'quote_token_hash' => substr(hash('sha256', $quoteToken), 0, 16),
                            'idempotency_key_hash' => substr(hash('sha256', $idempotencyKey), 0, 16),
                            'trace_id' => (string) ($context['trace_id'] ?? ''),
                        ],
                        ipAddress: (string) ($context['ip_address'] ?? ''),
                    );

                    return $invoice->load('product');
                }, 3);
            });

            if ($invoice instanceof Invoice && $invoice->wasRecentlyCreated) {
                // 使用 invoice-only 通知通道
                $this->adminOrderNotificationService->notifyInvoicePaidAfterResponse($invoice);
            }

            $this->safeLog('info', '[购买链路] 下单耗时', [
                'result' => $invoice->wasRecentlyCreated ? 'created' : 'reused',
                'user_id' => $userId,
                'product_id' => $productId,
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            return $invoice;
        } catch (LockTimeoutException) {
            throw new BusinessException('订单正在处理中，请勿重复提交');
        } catch (QueryException $exception) {
            // 幂等键撞唯一索引：上面按键查到账单但它已作废（freshCheckoutInvoice 返回 null），
            // 于是仍拿同一个 idempotency_key 插入，撞 invoices_user_idempotency_key_unique。
            // 事务已回滚，这里按 (user_id, idempotency_key) 再查一次，避免把可恢复冲突变成 500。
            if ($this->isIdempotencyKeyConflict($exception)) {
                return $this->reuseInvoiceOnIdempotencyKeyConflict($userId, $idempotencyKey);
            }

            throw $exception;
        }
    }

    public static function payableAmount(float $subtotal, float $discount, float $cost): float
    {
        $payable = max(Money::subtract($subtotal, $discount), 0.0);
        throw_if($payable < Money::round($cost), new BusinessException('当前优惠无法与此商品价格叠加'));

        return $payable;
    }

    /**
     * 取消账单（未支付的用户端取消）
     */
    public function cancel(Invoice $invoice, array $context = []): Invoice
    {
        $lockKey = "lock:pay:invoice:{$invoice->id}";

        try {
            $updatedInvoice = Cache::lock($lockKey, 20)->block(5, function () use ($invoice, $context) {
                return DB::transaction(function () use ($invoice, $context) {
                    // 统一锁序：Invoice -> Order -> Payment -> User -> Product -> Coupon/UserCoupon
                    $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                    if ((int) $lockedInvoice->status === InvoiceStatus::CANCELLED
                        && DownstreamOrderIdentity::isPurchaseInvoice($lockedInvoice)) {
                        return null;
                    }

                    throw_if(
                        ! in_array((int) $lockedInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true),
                        new BusinessException('当前账单状态不支持取消')
                    );

                    throw_if(
                        $lockedInvoice->requiresPaymentReconciliation(),
                        new BusinessException('历史交易仍在对账，暂不能取消账单')
                    );

                    $linkedOrder = $lockedInvoice->order_id
                        ? Order::query()->lockForUpdate()->find((int) $lockedInvoice->order_id)
                        : null;

                    $pendingPayments = Payment::query()
                        ->where('invoice_id', $lockedInvoice->id)
                        ->where('status', PaymentStatus::PENDING)
                        ->lockForUpdate()
                        ->get();

                    foreach ($pendingPayments as $pending) {
                        if ($this->paymentService->restoreReservedMixBalance($pending, [
                            'trace_id' => (string) ($context['trace_id'] ?? ''),
                            'closed_reason' => 'invoice_cancelled',
                        ])) {
                            continue;
                        }

                        $callbackRaw = (array) ($pending->callback_raw ?? []);
                        $callbackRaw['closed_reason'] = 'invoice_cancelled';
                        $callbackRaw['closed_by'] = (string) ($context['actor_type'] ?? 'system');
                        $callbackRaw['trace_id'] = (string) ($context['trace_id'] ?? '');

                        $pending->forceFill([
                            'status' => PaymentStatus::FAILED,
                            'callback_raw' => $callbackRaw,
                        ])->save();
                        $this->paymentService->syncProjection($pending);
                    }

                    $wasInFlight = $linkedOrder instanceof Order
                        && (int) $linkedOrder->status === OrderStatus::PENDING
                        && StockReservation::countsAsOpen($linkedOrder, (int) $lockedInvoice->product_id, $lockedInvoice);

                    $releasedV10Stock = ZjmfV10Reservation::release($lockedInvoice);
                    $lockedInvoice->forceFill(['status' => InvoiceStatus::CANCELLED])->save();

                    if ($linkedOrder instanceof Order && (int) $linkedOrder->status === OrderStatus::PENDING) {
                        $linkedOrder->forceFill(['status' => OrderStatus::CANCELLED])->save();
                    }

                    // 新购账单取消时按快照精确回补库存（先 Product 后 Coupon/UserCoupon）
                    if (! $releasedV10Stock && in_array((string) $lockedInvoice->type, [InvoiceType::NEW_PURCHASE, 'normal'], true) && $lockedInvoice->product_id) {
                        $product = Product::query()->lockForUpdate()->find($lockedInvoice->product_id);
                        if ($product instanceof Product) {
                            StockReservation::restore($product, $lockedInvoice->config_snapshot, (int) ($lockedInvoice->quantity ?? 1), $wasInFlight);
                        }
                    }

                    $this->couponService->releaseInvoiceCoupon($lockedInvoice);

                    return $lockedInvoice->fresh(['user:id,email,nickname', 'product', 'service']) ?? $lockedInvoice;
                }, 3);
            });
        } catch (LockTimeoutException) {
            throw new BusinessException('账单正在处理中，请稍后重试');
        }

        if ($updatedInvoice === null) {
            return $invoice->fresh(['user:id,email,nickname', 'product', 'service']) ?? $invoice;
        }

        $actorType = trim((string) ($context['actor_type'] ?? 'system')) ?: 'system';
        $actorUserId = isset($context['actor_user_id']) ? (int) $context['actor_user_id'] : 0;
        if ($actorType === 'client' && $actorUserId <= 0) {
            $actorUserId = (int) $updatedInvoice->user_id;
        }

        $this->operationLogService->write(
            userId: $actorUserId > 0 ? $actorUserId : null,
            userType: $actorType,
            action: 'invoice.cancel',
            module: 'invoice',
            targetId: (int) $updatedInvoice->id,
            detail: [
                'invoice_no' => (string) $updatedInvoice->invoice_no,
                'invoice_type' => (string) $updatedInvoice->type,
                'product_id' => (int) ($updatedInvoice->product_id ?? 0),
                'actor_name' => (string) ($context['actor_name'] ?? ''),
                'reason' => (string) ($context['reason'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ],
            ipAddress: ($context['ip_address'] ?? null) ? (string) $context['ip_address'] : null,
        );

        return $updatedInvoice;
    }

    public function cancelExpiredUnpaidInvoice(Invoice $invoice, array $context = []): Invoice
    {
        $freshInvoice = $invoice->fresh() ?? $invoice;

        if (! in_array((int) $freshInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return $freshInvoice;
        }

        // 合法 0 元账单（不含负金额、充值单与试用单）在支付窗口过期时走 0 元收口，避免被误取消；
        // 非法或负金额账单不走 0 元自动履约。
        if ($this->paymentService->needsZeroAmountSettlement($freshInvoice)) {
            $user = User::query()->find((int) $freshInvoice->user_id);
            if ($user instanceof User) {
                try {
                    return $this->paymentService->settleZeroAmountInvoice($freshInvoice, $user, array_merge([
                        'operator' => 'system',
                        'operator_name' => 'payment-window-expired',
                        'reason' => 'zero_amount_settlement',
                    ], $context));
                } catch (\Throwable $exception) {
                    Log::warning('[账务] 0 元账单在支付窗口过期时收口失败，保留待支付', [
                        'invoice_id' => (int) $freshInvoice->id,
                        'invoice_no' => (string) $freshInvoice->invoice_no,
                        'message' => $exception->getMessage(),
                        'exception' => $exception::class,
                    ]);
                }
            }

            return $freshInvoice;
        }

        if (! $this->checkoutSecurityService->invoiceAutoCancellationExpired($freshInvoice)) {
            return $freshInvoice;
        }

        return $this->cancel($freshInvoice, array_merge([
            'actor_type' => 'system',
            'actor_name' => 'payment-window-expired',
            'reason' => 'payment_window_expired',
        ], $context));
    }

    public function cancelExpiredUnpaidInvoicesForUser(int $userId, array $context = []): int
    {
        if (! app(SettingService::class)->pendingOrderCleanupEnabled()) {
            return 0;
        }

        $threshold = now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds());
        $invoices = Invoice::query()
            ->where('user_id', $userId)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->where('created_at', '<=', $threshold)
            ->get();

        $count = 0;

        foreach ($invoices as $invoice) {
            $updated = $this->cancelExpiredUnpaidInvoice($invoice, $context);
            if ((int) $updated->status === InvoiceStatus::CANCELLED) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 为账单创建影子 Order 记录：仅内部使用，不对用户展示。
     * 目的是让原本依赖 Order 的上游开通链路、优惠券统计、退款等逻辑继续工作。
     *
     * @param  array<string,mixed>  $couponPayload
     * @param  array<string,mixed>  $configSnapshot
     * @param  array<string,mixed>  $configPricingSnapshot
     */
    private function createShadowOrderForInvoice(
        Invoice $invoice,
        int $userId,
        Product $product,
        string $billingCycle,
        int $quantity,
        array $configSnapshot,
        array $configPricingSnapshot,
        string $productDisplayName,
        float $amount,
        float $discountAmount,
        float $payableAmount,
        ?array $couponPayload,
    ): Order {
        $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $invoice->invoice_no)
            ?? Order::generateOrderNo();

        $order = Order::query()->create([
            'order_no' => $orderNo,
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => $userId,
            'product_id' => $product->id,
            'product_spec_snapshot' => $productDisplayName,
            'product_type_snapshot' => (string) $product->product_type,
            'type' => OrderType::NEW,
            'coupon_id' => $couponPayload['id'] ?? null,
            'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
            'coupon_code' => $couponPayload['code'] ?? null,
            'amount' => $payableAmount,
            'discount' => $discountAmount,
            'paid_amount' => 0,
            'billing_cycle' => $billingCycle,
            'quantity' => $quantity,
            'config_snapshot' => $configSnapshot,
            'config_pricing_snapshot' => $configPricingSnapshot,
            'coupon_snapshot' => $couponPayload,
            'status' => OrderStatus::PENDING,
        ]);

        // 双向绑定
        $invoice->forceFill(['order_id' => $order->id])->save();

        return $order;
    }

    /**
     * @param  array<string, mixed>  $displayNamePayload
     */
    private function resolveCheckoutProductDisplayName(array $displayNamePayload): string
    {
        foreach (['combined_display_name', 'product_spec_display', 'product_display_name'] as $key) {
            $value = trim((string) ($displayNamePayload[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function inspectBeforeCheckout(int $productId, string $billingCycle, int $quantity, array $rawConfig): array
    {
        $product = Product::query()->with('supplier')->find($productId);

        if (! $product instanceof Product) {
            throw new BusinessException('产品不存在或已下架');
        }

        throw_if($product->status !== 1, new BusinessException('产品已下架'));

        $binding = StockReservation::upstreamBinding($product);
        $binding?->loadMissing('supplierPluginBinding.supplier');
        $identity = $this->checkoutBindingIdentity($binding);
        if ($binding !== null) {
            $supplierBinding = $binding->supplierPluginBinding;
            $supplier = $supplierBinding instanceof SupplierPluginBinding ? $supplierBinding->supplier : null;
            throw_if(
                $identity['status'] !== 1 || $identity['supplier_status'] !== 1
                    || $identity['provider_key'] !== $identity['supplier_provider_key']
                    || ! $supplier instanceof Supplier
                    || (int) $supplier->status !== 1,
                new BusinessException('商品缺少可用的上游绑定，请联系管理员', 50301, 503));
            $product->setRelation('upstreamBindings', new Collection([$binding]));
        }

        // 同一次上游选配报价用于应收计算与账单明细。
        $this->assertBillingCycleAllowedForProduct($product, $billingCycle);
        $pricing = $this->checkoutPricingIdentity($product);
        $config = $this->normalizeConfig($product, $rawConfig);
        $this->assertConfigDependencies($product, $config);
        $baseAmount = $this->resolveBaseAmountForCycle($product, $billingCycle);
        $upstreamQuote = $this->resolveUpstreamConfigQuote($product, $config, $billingCycle);
        $quote = $this->composeQuote($product, $billingCycle, $config, $quantity, $baseAmount, $upstreamQuote);
        $pricingSnapshot = $this->composeConfigPricingSnapshot($product, $billingCycle, $config, $quantity, $upstreamQuote);
        $this->productCatalogService->assertProductCanBeProvisioned($product, $quantity);

        return [
            'binding' => $identity,
            'pricing' => $pricing,
            'config' => $config,
            'quote' => $quote,
            'pricing_snapshot' => $pricingSnapshot,
            'remote_stock' => $product->getAttribute('checked_remote_stock'),
        ];
    }

    private function checkoutPricingIdentity(Product $product): array
    {
        return [
            $product->getRawOriginal('pricing'),
            $product->getRawOriginal('config_options'),
            $product->getRawOriginal('setup_fee'),
            $product->getRawOriginal('setup_fees'),
            $product->getRawOriginal('pay_type'),
            $product->getRawOriginal('trial_enabled'),
            $product->getRawOriginal('trial_price'),
            $product->getRawOriginal('trial_days'),
            $product->getRawOriginal('trial_cycle_type'),
        ];
    }

    private function checkoutBindingIdentity(?ProductUpstreamBinding $binding, bool $lock = false): ?array
    {
        if ($binding === null) {
            return null;
        }

        $supplierBinding = $lock
            ? $binding->supplierPluginBinding()->lockForUpdate()->first()
            : $binding->supplierPluginBinding;
        $supplierBinding = $supplierBinding instanceof SupplierPluginBinding ? $supplierBinding : null;

        return [
            'id' => (int) $binding->id,
            'status' => (int) $binding->status,
            'provider_key' => (string) $binding->provider_key,
            'upstream_product_id' => (string) $binding->upstream_product_id,
            'supplier_binding_id' => (int) $binding->supplier_plugin_binding_id,
            'supplier_id' => (int) ($supplierBinding !== null ? $supplierBinding->supplier_id : 0),
            'supplier_status' => (int) ($supplierBinding !== null ? $supplierBinding->status : 0),
            'supplier_provider_key' => (string) ($supplierBinding !== null ? $supplierBinding->provider_key : ''),
            'supplier_base_url' => (string) ($supplierBinding !== null ? $supplierBinding->base_url : ''),
            'supplier_account_name' => (string) ($supplierBinding !== null ? $supplierBinding->account_name : ''),
        ];
    }

    /**
     * 商品级附加要求：只有配了 purchase_requires 的商品才成立，与账户级策略是叠加关系（两者都要满足）。
     * 账户级要求（实名 / 手机号 / 邮箱是否强制）见 App\Services\Auth\AccountPolicyService，
     * 由下单入口统一断言，这里不要重复实现。
     */
    /**
     * 试用资格校验（对齐魔方 CartController 的 ontrial 校验 + judgeOntrialNum）。
     *
     * 条件来自 `trial_conditions`（email/phone/wechat/realname 子集），
     * 台数上限来自 `trial_max_per_user`（0=不允许试用，-1=不限），
     * `trial_num_rule=1` 时只统计已开通状态的服务。
     * 提示文案与魔方一致：「试用需要实名认证,手机验证」。
     */
    private function assertTrialQualification(Product $product, User $user, int $quantity): void
    {
        throw_unless($product->hasTrial(), new BusinessException('该商品未开放试用'));

        $maxPerUser = $product->trialMaxPerUser();
        if ($maxPerUser >= 0) {
            $countedStatuses = $product->trialCountsActiveOnly()
                ? [ServiceStatus::ACTIVE]
                : null;

            $query = Service::query()
                ->where('user_id', (int) $user->id)
                ->where('product_id', (int) $product->id)
                ->where('billing_cycle', BillingCycle::ON_TRIAL)
                ->when($countedStatuses !== null, fn ($builder) => $builder->whereIn('status', $countedStatuses));

            // 同步计入未取消/未退款的试用账单（UNPAID/OVERDUE/PAID），封堵：
            // 1) 连续创建多张未付试用单绕过上限；
            // 2) 0 元免费试用账单已置 PAID 但异步开通尚未落盘 Service 或 Service 尚在 PENDING 窗口内重复下单。
            // 仅计入尚未关联到已统计 Service 的账单（service_id IS NULL 且未通过 order_id/invoice_id 落盘对应已统计 Service，
            // 或在仅统计已开通模式下关联服务处于 PENDING），杜绝已付待开通订单被 Service 与 Invoice 双重计数。
            $hasServiceDeletedAt = DatabaseSchema::hasColumn('services', 'deleted_at');
            $hasServiceInvoiceId = DatabaseSchema::hasColumn('services', 'invoice_id');
            $openTrialInvoiceQty = (int) Invoice::query()
                ->where('user_id', (int) $user->id)
                ->where('product_id', (int) $product->id)
                ->where('billing_cycle', BillingCycle::ON_TRIAL)
                ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE, InvoiceStatus::PAID])
                ->where(function ($builder) use ($countedStatuses, $hasServiceDeletedAt, $hasServiceInvoiceId): void {
                    $builder->where(function ($unlinked) use ($countedStatuses, $hasServiceDeletedAt, $hasServiceInvoiceId): void {
                        $unlinked->whereNull('service_id')
                            ->whereNotExists(function ($sub) use ($countedStatuses, $hasServiceDeletedAt, $hasServiceInvoiceId): void {
                                $sub->selectRaw('1')
                                    ->from('services')
                                    ->where(function ($match) use ($hasServiceInvoiceId): void {
                                        $match->where(function ($byOrder): void {
                                            $byOrder->whereNotNull('invoices.order_id')
                                                ->whereColumn('services.order_id', 'invoices.order_id');
                                        });
                                        if ($hasServiceInvoiceId) {
                                            $match->orWhereColumn('services.invoice_id', 'invoices.id');
                                        }
                                    })
                                    ->when($hasServiceDeletedAt, static fn ($q) => $q->whereNull('services.deleted_at'))
                                    ->when($countedStatuses !== null, static fn ($q) => $q->where('services.status', '!=', ServiceStatus::PENDING));
                            });
                    });

                    if ($countedStatuses !== null) {
                        $builder->orWhereHas('service', static function ($serviceBuilder): void {
                            $serviceBuilder->where('status', ServiceStatus::PENDING);
                        });
                    }
                })
                ->sum('quantity');

            $held = (int) $query->count() + $openTrialInvoiceQty + max($quantity, 1);

            throw_if(
                $held > $maxPerUser,
                new BusinessException($maxPerUser <= 0
                    ? '该商品不允许试用'
                    : sprintf('该商品每人最多试用 %d 台', $maxPerUser))
            );
        }

        $missing = [];
        foreach ($product->rawTrialConditions() as $condition) {
            $satisfied = match ($condition) {
                'realname' => $user->hasCompletedVerification(),
                'email' => trim((string) ($user->email ?? '')) !== '',
                'phone' => trim((string) ($user->phone ?? '')) !== '',
                'wechat' => $this->hasWechatBinding((int) $user->id),
                default => false,
            };

            if (! $satisfied) {
                $missing[] = match ($condition) {
                    'realname' => '实名认证',
                    'email' => '邮箱验证',
                    'phone' => '手机验证',
                    'wechat' => '微信绑定',
                    default => '暂不支持的试用资格条件（'.$condition.'）',
                };
            }
        }

        throw_if(
            $missing !== [],
            new BusinessException('试用需要'.implode('、', $missing), 40301)
        );
    }

    /**
     * 微信绑定判定：第三方登录绑定里存在微信渠道即视为已绑定。
     * 没有微信绑定概念的站点自然判否——与魔方 empty(wechat_id) 同语义。
     */
    private function hasWechatBinding(int $userId): bool
    {
        return UserSocialBinding::query()
            ->where('user_id', $userId)
            ->where(fn ($builder) => $builder
                ->where('provider', 'like', '%wechat%')
                ->orWhere('channel', 'like', '%wechat%'))
            ->exists();
    }

    private function assertPurchaseRequires(Product $product, int $userId, int $quantity = 1): void
    {
        $requires = (array) ($product->purchase_requires ?? []);

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        if (! empty($requires['require_verification'])) {
            throw_if(
                ! $user->hasCompletedVerification(),
                new BusinessException('该商品需要实名认证后才能购买，请先完成实名认证', 40301)
            );
        }

        if (! empty($requires['require_phone'])) {
            throw_if(
                empty(trim((string) ($user->phone ?? ''))),
                new BusinessException('该商品需要绑定手机号后才能购买，请先添加手机号', 40302)
            );
        }

        // 单账户持有上限（对齐魔方 clientscount）：按计数规则统计已持有台数。
        // 'active'（默认）= 开通中/已开通/已暂停/已到期都占名额，已取消不占；
        // 'any' = 任意状态都算（魔方的「按任意状态计数」口径）。
        $maxPerUser = (int) ($requires['max_per_user'] ?? 0);
        if ($maxPerUser > 0) {
            $countAnyStatus = (($requires['max_per_user_rule'] ?? 'active') === 'any');

            $query = Service::query()
                ->where('user_id', $userId)
                ->where('product_id', $product->id);

            if ($countAnyStatus) {
                $owned = (int) $query->count();
            } else {
                $owned = (int) $query->whereIn('status', [
                    ServiceStatus::PENDING,
                    ServiceStatus::ACTIVE,
                    ServiceStatus::SUSPENDED,
                    ServiceStatus::EXPIRED,
                ])->count();
            }

            // 同步计入未取消/未退款且尚未落盘 Service 的新购账单数量，防止在未付/待开通窗口
            // 通过连续下单或单次多件购买（quantity > 1）绕过 max_per_user 上限；
            // 同时按 order_id / invoice_id 去重，杜绝已付待开通（PENDING）订单被 Service 与 Invoice 双重计数。
            $hasServiceDeletedAt = DatabaseSchema::hasColumn('services', 'deleted_at');
            $hasServiceInvoiceId = DatabaseSchema::hasColumn('services', 'invoice_id');
            $pendingQty = (int) Invoice::query()
                ->where('user_id', $userId)
                ->where('product_id', $product->id)
                ->whereIn('type', [InvoiceType::NEW_PURCHASE, 'normal'])
                ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE, InvoiceStatus::PAID])
                ->whereNull('service_id')
                ->whereNotExists(function ($sub) use ($hasServiceDeletedAt, $hasServiceInvoiceId): void {
                    $sub->selectRaw('1')
                        ->from('services')
                        ->where(function ($match) use ($hasServiceInvoiceId): void {
                            $match->where(function ($byOrder): void {
                                $byOrder->whereNotNull('invoices.order_id')
                                    ->whereColumn('services.order_id', 'invoices.order_id');
                            });
                            if ($hasServiceInvoiceId) {
                                $match->orWhereColumn('services.invoice_id', 'invoices.id');
                            }
                        })
                        ->when($hasServiceDeletedAt, static fn ($q) => $q->whereNull('services.deleted_at'));
                })
                ->sum('quantity');

            $requestedQty = max($quantity, 1);

            throw_if(
                ($owned + $pendingQty + $requestedQty) > $maxPerUser,
                new BusinessException(
                    "该商品每个账户最多可持有 {$maxPerUser} 台，你当前已持有 {$owned} 台",
                    40303
                )
            );
        }
    }

    private function freshCheckoutInvoice(int $invoiceId): ?Invoice
    {
        return Invoice::query()
            ->with(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service'])
            ->where('status', '!=', InvoiceStatus::CANCELLED)
            ->find($invoiceId);
    }

    /**
     * 指纹去重只复用「仍可支付」的账单：未付/逾期且支付窗口未过期。
     * 已支付、已退款、已取消的账单代表一次已经完成的交易，复用会把旧账单当作新下单结果
     * 返回，用户会以为自己又买了一台，实际没有新服务。
     */
    private function isReusableByFingerprint(Invoice $invoice): bool
    {
        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return false;
        }

        return ! $this->checkoutSecurityService->isPaymentSessionExpired($invoice);
    }

    private function isIdempotencyKeyConflict(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'invoices_user_idempotency_key_unique')) {
            return true;
        }

        // SQLite 等驱动只给列名：UNIQUE constraint failed: invoices.user_id, invoices.idempotency_key
        return str_contains($message, 'invoices')
            && str_contains($message, 'idempotency_key')
            && str_contains(strtolower($message), 'unique');
    }

    private function reuseInvoiceOnIdempotencyKeyConflict(int $userId, string $idempotencyKey): Invoice
    {
        $conflictInvoiceId = (int) (Invoice::query()
            ->where('user_id', $userId)
            ->where('idempotency_key', $idempotencyKey)
            ->value('id') ?? 0);

        $conflictInvoice = $conflictInvoiceId > 0 ? $this->freshCheckoutInvoice($conflictInvoiceId) : null;
        if ($conflictInvoice instanceof Invoice) {
            $this->safeLog('warning', '[购买链路] 幂等键冲突后复用既有账单', [
                'user_id' => $userId,
                'invoice_id' => (int) $conflictInvoice->id,
                'idempotency_key_hash' => substr(hash('sha256', $idempotencyKey), 0, 16),
            ]);

            return $conflictInvoice;
        }

        // 同键账单已作废（或查不到）：不能继续用这个键建单，给用户明确的重下单指引。
        throw new BusinessException('该次下单已作废，请重新下单');
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function resolveProductDisplayNameResolver(): ProductDisplayNameResolver
    {
        return $this->productDisplayNameResolver ??= new ProductDisplayNameResolver;
    }

    private function withProductDisplaySnapshot(Product $product, array $configSnapshot, string $productDisplayName): array
    {
        return array_merge(
            $configSnapshot,
            (new ProductFullPathResolver($this->resolveProductDisplayNameResolver()))
                ->snapshotForProduct($product, $productDisplayName, $configSnapshot)
        );
    }

    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (\Throwable) {
        }
    }
}
