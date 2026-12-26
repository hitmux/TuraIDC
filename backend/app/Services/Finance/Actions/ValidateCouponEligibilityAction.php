<?php

declare(strict_types=1);

namespace App\Services\Finance\Actions;

use App\Constants\BillingCycle;
use App\Constants\CouponStatus;
use App\Constants\InvoiceType;
use App\Constants\UserCouponStatus;
use App\Enums\InvoiceStatusEnum;
use App\Exceptions\BusinessException;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * 优惠券可用性校验与折扣金额精确换算动作。
 *
 * 设计约束：
 * - 全部门槛比对、满减/折扣换算、上限封顶与 0.01 元最低保留额均基于 Money（整数分 + 基点）完成；
 * - 保持与 CouponService 既有校验顺序、报错文案与返回载荷结构 100% 一致。
 */
final readonly class ValidateCouponEligibilityAction
{
    /**
     * 非业务消费账单类型：充值、退款红字、扣款、推荐奖励不消耗新用户的首单资格。
     *
     * @var list<string>
     */
    private const array NON_ORDER_INVOICE_TYPES = [
        InvoiceType::RECHARGE,
        InvoiceType::REFUND,
        InvoiceType::DEDUCTION,
        InvoiceType::REFERRAL_CREDIT,
    ];

    /**
     * @var array<string, string>
     */
    private const array SUPPORTED_BILLING_CYCLE_LABELS = BillingCycle::RENEWABLE_LABELS;

    /**
     * 校验持有券在指定商品/周期/金额下的可用性并构造标准结算载荷。
     *
     * @param  (callable(Coupon): array<int, string>)|null  $resolveProductNameMap
     * @return array<string, mixed>
     */
    public function evaluate(
        UserCoupon $userCoupon,
        Product $product,
        string $billingCycle,
        float $amount,
        ?int $userId = null,
        string $orderType = 'new',
        ?int $excludeInvoiceId = null,
        ?callable $resolveProductNameMap = null,
    ): array {
        $coupon = $userCoupon->coupon;
        if (! $coupon instanceof Coupon) {
            throw new BusinessException('优惠券不存在或已失效');
        }

        if ((int) $userCoupon->status !== UserCouponStatus::OWNED) {
            throw new BusinessException('优惠券已失效');
        }

        $now = now();
        if ((int) $coupon->status !== CouponStatus::ACTIVE) {
            throw new BusinessException('优惠券已停用');
        }

        if ($userId !== null && $userId > 0 && ! (bool) ($coupon->allow_agent ?? true)) {
            $user = User::query()->select(['id', 'agent_group_id'])->find($userId);
            if ($user instanceof User && (int) ($user->agent_group_id ?? 0) > 0) {
                throw new BusinessException('代理用户不可使用当前优惠券');
            }
        }

        if ((string) ($coupon->distribution_type ?? 'public') === 'private'
            && (string) ($userCoupon->receive_type ?? 'claim') !== 'grant') {
            throw new BusinessException('当前优惠券仅对指定用户发放');
        }

        $startsAt = self::parseDateTime($coupon->starts_at);
        if ($startsAt !== null && $startsAt->gt($now)) {
            throw new BusinessException('优惠券尚未开始使用');
        }

        $expiresAt = self::parseDateTime($coupon->expires_at);
        if ($expiresAt !== null && $expiresAt->lt($now)) {
            throw new BusinessException('优惠券已过期');
        }

        $discountScope = (string) ($coupon->discount_scope ?? 'first_month');
        if (! $this->isScopeAllowedForOrderType($discountScope, $orderType)) {
            throw new BusinessException($orderType === 'renew' ? '该优惠券不支持续费使用' : '该优惠券仅支持续费使用');
        }

        $rawProductIds = self::decodeArrayAttribute($coupon->product_ids);
        $normalizedProductIds = $this->normalizeProductIds($rawProductIds);
        if ($normalizedProductIds !== [] && ! in_array((int) $product->id, $normalizedProductIds, true)) {
            throw new BusinessException('该商品不可使用当前优惠券');
        }

        $rawBillingCycles = self::decodeArrayAttribute($coupon->billing_cycles);
        $normalizedBillingCycles = $this->normalizeBillingCycles($rawBillingCycles);
        if ($this->hasConfiguredBillingCycles($rawBillingCycles) && $normalizedBillingCycles === []) {
            throw new BusinessException('当前优惠券未配置可用计费周期');
        }

        if ($normalizedBillingCycles !== [] && ! in_array($billingCycle, $normalizedBillingCycles, true)) {
            throw new BusinessException('当前计费周期不可使用此优惠券');
        }

        $orderMoney = self::toMoney($amount);
        $minAmountMoney = self::toMoney($coupon->min_amount);
        if ($orderMoney->lessThan($minAmountMoney)) {
            throw new BusinessException('未达到优惠券最低消费门槛');
        }

        $userUsedCount = 0;
        if ($userId !== null && $userId > 0) {
            if ((bool) $coupon->first_order_only && $this->hasUserPlacedOrder($userId, $excludeInvoiceId)) {
                throw new BusinessException('该优惠券仅限首单使用');
            }

            if ($coupon->per_user_limit !== null && (int) $coupon->per_user_limit > 0) {
                $usageQuery = Invoice::query()
                    ->where('user_id', $userId)
                    ->where('coupon_id', $coupon->id)
                    ->where('status', '!=', InvoiceStatusEnum::Cancelled->value);

                if ($excludeInvoiceId !== null && $excludeInvoiceId > 0) {
                    $usageQuery->where('id', '!=', $excludeInvoiceId);
                }

                $userUsedCount = $usageQuery->count();

                if ($userUsedCount >= (int) $coupon->per_user_limit) {
                    throw new BusinessException('该优惠券已达到使用上限');
                }
            }
        }

        $discountMoney = $this->calculateDiscount($coupon, $orderMoney);
        if (! $discountMoney->isPositive()) {
            throw new BusinessException('当前优惠券不可用');
        }

        $finalMoney = $this->calculateFinalAmount($orderMoney, $discountMoney);
        $productNameMap = $resolveProductNameMap !== null ? $resolveProductNameMap($coupon) : [];

        return [
            'id' => (int) $coupon->id,
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'code' => (string) $coupon->code,
            'name' => (string) $coupon->name,
            'description' => (string) ($coupon->description ?? ''),
            'discount_scope' => $discountScope,
            'discount_scope_label' => $this->resolveDiscountScopeLabel($discountScope),
            'discount_type' => (string) $coupon->discount_type,
            'discount_value' => self::toMoney($coupon->discount_value)->toYuanString(),
            'discount_label' => $this->buildDiscountLabel($coupon),
            'discount_amount' => $discountMoney->toYuanString(),
            'final_amount' => $finalMoney->toYuanString(),
            'min_amount' => $minAmountMoney->toYuanString(),
            'max_discount_amount' => $coupon->max_discount_amount !== null
                ? self::toMoney($coupon->max_discount_amount)->toYuanString()
                : null,
            'first_order_only' => (bool) $coupon->first_order_only,
            'per_user_limit' => $coupon->per_user_limit !== null && (int) $coupon->per_user_limit > 0
                ? (int) $coupon->per_user_limit
                : null,
            'used_times' => $userUsedCount,
            'product_scope_text' => $this->formatProductScopeText($normalizedProductIds, $productNameMap),
            'billing_cycle_text' => $this->formatBillingCycleText($rawBillingCycles),
            'validity_text' => $this->formatValidityText($coupon),
            'expires_at' => $expiresAt?->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * 使用 Money（整数分 + 基点）精确计算优惠金额，保证最低保留 0.01 元应付额。
     */
    public function calculateDiscount(Coupon $coupon, Money $orderAmount): Money
    {
        if (! $orderAmount->isPositive()) {
            return Money::zero();
        }

        $discountMoney = Money::zero();
        $discountType = trim((string) $coupon->discount_type);
        $discountValue = self::toFloat($coupon->discount_value);

        if ($discountType === 'fixed') {
            $discountMoney = self::toMoney($discountValue)->max(Money::zero());
        } elseif ($discountType === 'percentage') {
            // 折扣值按“折率百分比”语义存储（如 80 表示 8 折，即减免 20% = 2000 基点）
            $discountRate = max(min($discountValue, 100.0), 0.0);
            $discountBasisPoints = (int) round((100.0 - $discountRate) * 100.0);
            $discountMoney = $orderAmount->multiplyPercentage($discountBasisPoints);
        }

        if ($coupon->max_discount_amount !== null) {
            $maxDiscountMoney = self::toMoney($coupon->max_discount_amount);
            if ($maxDiscountMoney->isPositive()) {
                $discountMoney = $discountMoney->min($maxDiscountMoney);
            }
        }

        // 业务底线：优惠券最多抵扣至 0.01 元，避免出现负金额
        $maxAllowedDiscount = $orderAmount->subtract(Money::fromCents(1))->max(Money::zero());

        return $discountMoney->min($maxAllowedDiscount)->max(Money::zero());
    }

    /**
     * 计算折后应付金额（不低于 0.00）。
     */
    public function calculateFinalAmount(Money $orderAmount, Money $discountAmount): Money
    {
        return $orderAmount->subtract($discountAmount)->max(Money::zero());
    }

    /**
     * 校验优惠适用范围是否匹配当前订单类型（新购 / 续费）。
     */
    public function isScopeAllowedForOrderType(string $discountScope, string $orderType): bool
    {
        $normalizedOrderType = trim($orderType) === 'renew' ? 'renew' : 'new';

        return match ($discountScope) {
            'renew' => $normalizedOrderType === 'renew',
            'recurring' => true,
            default => $normalizedOrderType === 'new',
        };
    }

    /**
     * 判断用户是否已产生有效业务消费账单（用于首单资格判定）。
     */
    public function hasUserPlacedOrder(int $userId, ?int $excludeInvoiceId = null): bool
    {
        $query = Invoice::query()
            ->where('user_id', $userId)
            ->where('status', '!=', InvoiceStatusEnum::Cancelled->value)
            ->whereNotIn('type', self::NON_ORDER_INVOICE_TYPES);

        if ($excludeInvoiceId !== null && $excludeInvoiceId > 0) {
            $query->where('id', '!=', $excludeInvoiceId);
        }

        return $query->exists();
    }

    /**
     * 归一化商品 ID 列表（过滤分类节点标识 group-* 及非正整数）。
     *
     * @param  array<int|string, mixed>  $productIds
     * @return list<int>
     */
    public function normalizeProductIds(array $productIds): array
    {
        $normalized = [];

        foreach ($productIds as $id) {
            if (is_string($id) && str_starts_with($id, 'group-')) {
                continue;
            }

            $intId = is_numeric($id) ? (int) $id : 0;
            if ($intId > 0) {
                $normalized[$intId] = $intId;
            }
        }

        return array_values($normalized);
    }

    /**
     * 归一化受支持的计费周期列表。
     *
     * @param  array<int|string, mixed>  $billingCycles
     * @return list<string>
     */
    public function normalizeBillingCycles(array $billingCycles): array
    {
        $normalized = [];

        foreach ($billingCycles as $item) {
            $cycle = trim((string) $item);
            if ($cycle !== '' && array_key_exists($cycle, self::SUPPORTED_BILLING_CYCLE_LABELS)) {
                $normalized[$cycle] = $cycle;
            }
        }

        return array_values($normalized);
    }

    /**
     * 判断是否显式配置了计费周期限制。
     *
     * @param  array<int|string, mixed>  $billingCycles
     */
    public function hasConfiguredBillingCycles(array $billingCycles): bool
    {
        foreach ($billingCycles as $item) {
            if (trim((string) $item) !== '') {
                return true;
            }
        }

        return false;
    }

    private function resolveDiscountScopeLabel(string $discountScope): string
    {
        return match ($discountScope) {
            'recurring' => '持续优惠',
            'renew' => '续费优惠',
            default => '首月优惠',
        };
    }

    private function buildDiscountLabel(Coupon $coupon): string
    {
        $discountType = trim((string) $coupon->discount_type);
        $discountValue = self::toFloat($coupon->discount_value);

        if ($discountType === 'fixed') {
            return '立减 ¥'.self::toMoney($discountValue)->toYuanString();
        }

        if ($discountType === 'percentage') {
            return rtrim(rtrim(number_format($discountValue / 10, 1, '.', ''), '0'), '.').' 折优惠';
        }

        return '优惠券';
    }

    /**
     * @param  list<int>  $productIds
     * @param  array<int, string>  $productNameMap
     */
    private function formatProductScopeText(array $productIds, array $productNameMap): string
    {
        if ($productIds === []) {
            return '全站商品可用';
        }

        $productNames = [];
        foreach ($productIds as $productId) {
            $name = $productNameMap[$productId] ?? '';
            if ($name !== '') {
                $productNames[] = $name;
            }
        }

        if ($productNames === []) {
            return '指定商品可用';
        }

        return implode(' / ', $productNames);
    }

    /**
     * @param  array<int|string, mixed>  $billingCycles
     */
    private function formatBillingCycleText(array $billingCycles): string
    {
        if (! $this->hasConfiguredBillingCycles($billingCycles)) {
            return '全部周期可用';
        }

        $normalizedBillingCycles = $this->normalizeBillingCycles($billingCycles);
        if ($normalizedBillingCycles === []) {
            return '未配置可用周期';
        }

        $labels = [];
        foreach ($normalizedBillingCycles as $cycle) {
            $labels[] = self::SUPPORTED_BILLING_CYCLE_LABELS[$cycle];
        }

        return implode(' / ', $labels);
    }

    private function formatValidityText(Coupon $coupon): string
    {
        $start = self::parseDateTime($coupon->starts_at)?->format('Y-m-d H:i');
        $end = self::parseDateTime($coupon->expires_at)?->format('Y-m-d H:i');

        if ($start !== null && $end !== null) {
            return $start.' - '.$end;
        }

        if ($end !== null) {
            return '截止至 '.$end;
        }

        if ($start !== null) {
            return '自 '.$start.' 起';
        }

        return '长期有效';
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function decodeArrayAttribute(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private static function parseDateTime(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse($value);
        }

        return null;
    }

    private static function toFloat(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function toMoney(mixed $value): Money
    {
        if (! is_numeric($value)) {
            return Money::zero();
        }

        return Money::fromYuan(number_format(round((float) $value, 2), 2, '.', ''));
    }
}
