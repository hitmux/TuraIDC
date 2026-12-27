<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog\Actions;

use App\Constants\BillingCycle;
use App\ValueObjects\Money;

/**
 * 上游商品多周期定价组装与标准化动作。
 *
 * 职责边界：
 * - 将上游基础售价、单周期售价与选配子项定价统一转换为本地多周期定价矩阵；
 * - 全程通过 `App\ValueObjects\Money`（整数分）执行周期换算与格式化，杜绝 `19.99 * 12` 类浮点尾差；
 * - 纯无状态计算动作，不涉及数据库写锁与网络 I/O，支持无副作用幂等重算；
 * - 弹性配置商品（无基础月价）返回显式全零价矩阵，避免把配置合计错写为基础价造成双重计价。
 */
final class SyncSupplierProductPricingAction
{
    /** @var array<string, int> */
    private const array IMPORT_PRICING_MONTHS = BillingCycle::RENEWABLE_MONTHS;

    /** @var array<string, string> */
    private const array SUB_PRICING_CYCLE_MAP = [
        'hour' => 'hour',
        'day' => 'day',
        'ontrial' => 'ontrial',
        'monthly' => 'monthly',
        'quarterly' => 'quarterly',
        'semiannually' => 'semiannually',
        'annually' => 'annually',
        'biennially' => 'biennially',
        'triennially' => 'triennially',
        'fourly' => 'fourly',
        'fively' => 'fively',
        'sixly' => 'sixly',
        'sevenly' => 'sevenly',
        'eightly' => 'eightly',
        'ninely' => 'ninely',
        'tenly' => 'tenly',
        'onetime' => 'one_time',
        'one_time' => 'one_time',
    ];

    /**
     * 基于上游商品条目构建本地全可续周期定价矩阵；缺失有效正价时返回空数组。
     *
     * @param  array<string, mixed>  $supplierProduct
     * @return array<string, string>
     */
    public function buildImportedPricing(array $supplierProduct): array
    {
        $monthlyBase = $this->resolveMonthlyBaseAmount(
            $supplierProduct['monthly_price'] ?? null,
            $supplierProduct['product_price'] ?? null,
            $supplierProduct['billingcycle'] ?? ''
        );

        if ($monthlyBase === null) {
            return [];
        }

        // 以整数分按月数倍增，杜绝浮点乘法（如 19.99 * 12）产生一分钱边界误差。
        $pricing = [];
        foreach (self::IMPORT_PRICING_MONTHS as $cycle => $months) {
            $pricing[$cycle] = $monthlyBase->multiplyInt($months)->toYuanString();
        }

        return $pricing;
    }

    /**
     * 构建全可续周期零价矩阵（用于上游把价格全放在配置项里的弹性商品）。
     *
     * @return array<string, string>
     */
    public function buildZeroPricing(): array
    {
        $zero = Money::zero()->toYuanString();
        $pricing = [];

        foreach (array_keys(self::IMPORT_PRICING_MONTHS) as $cycle) {
            $pricing[$cycle] = $zero;
        }

        return $pricing;
    }

    /**
     * 标准化上游配置项子选项的多周期定价，同时保留上游明确标记为免费（0.00）的周期。
     *
     * @return array<string, string>
     */
    public function normalizeImportedSubPricing(mixed $pricing): array
    {
        /** @var array<string, mixed> $pricingData */
        $pricingData = [];

        if (is_array($pricing)) {
            $pricingData = isset($pricing[0]) && is_array($pricing[0])
                ? $pricing[0]
                : $pricing;
        }

        $cyclePrices = $this->normalizeImportedPricingKeys($pricingData);
        $explicitZeroPrices = [];
        foreach ($cyclePrices as $cycle => $amount) {
            if (is_numeric($amount) && (float) $amount === 0.0) {
                $explicitZeroPrices[$cycle] = Money::zero()->toYuanString();
            }
        }

        // 选配可在某个周期明确免费，其余周期仍沿用已有回填规则。
        $directPricing = $this->normalizePricing($cyclePrices);
        if ($directPricing !== []) {
            return array_replace($directPricing, $explicitZeroPrices);
        }

        $monthlyBase = $this->resolveMonthlyBaseAmount(
            $pricingData['monthly'] ?? null,
            $this->resolveFirstAvailablePricingValue($pricingData),
            $this->resolveFirstAvailablePricingCycle($pricingData)
        );

        if ($monthlyBase === null) {
            return $explicitZeroPrices;
        }

        $normalized = [];
        foreach (self::IMPORT_PRICING_MONTHS as $cycle => $months) {
            $normalized[$cycle] = $monthlyBase->multiplyInt($months)->toYuanString();
        }

        return array_replace($normalized, $explicitZeroPrices);
    }

    /**
     * 标准化本地或上游多周期定价：仅保留正价并按月价补全缺失可续周期。
     *
     * @return array<string, string>
     */
    public function normalizePricing(mixed $pricing): array
    {
        if (! is_array($pricing)) {
            return [];
        }

        $normalized = [];
        $monthlyMoney = null;

        foreach ($pricing as $cycle => $amount) {
            $money = $this->parsePositiveMoney($amount);
            if ($money === null) {
                continue;
            }

            $cycleKey = (string) $cycle;
            $normalized[$cycleKey] = $money->toYuanString();
            if ($cycleKey === 'monthly') {
                $monthlyMoney = $money;
            }
        }

        if ($monthlyMoney instanceof Money) {
            foreach (self::IMPORT_PRICING_MONTHS as $cycle => $months) {
                if (! array_key_exists($cycle, $normalized)) {
                    $normalized[$cycle] = $monthlyMoney->multiplyInt($months)->toYuanString();
                }
            }
        }

        return $normalized;
    }

    /**
     * 标准化单个正金额字段；空值、非数字或非正数返回 null。
     */
    public function normalizeImportedAmount(mixed $value): ?string
    {
        $money = $this->parsePositiveMoney($value);

        return $money?->toYuanString();
    }

    /**
     * 推导上游商品的折算月基准价（返回不可变 Money 值对象）。
     */
    public function resolveMonthlyBaseAmount(mixed $monthlyCandidate, mixed $productPriceCandidate, mixed $billingCycle): ?Money
    {
        $monthlyMoney = $this->parsePositiveMoney($monthlyCandidate);
        if ($monthlyMoney instanceof Money) {
            return $monthlyMoney;
        }

        $productPriceMoney = $this->parsePositiveMoney($productPriceCandidate);
        if (! $productPriceMoney instanceof Money) {
            return null;
        }

        $months = $this->resolveBillingCycleMonths($billingCycle);
        if ($months <= 0) {
            return null;
        }

        return Money::fromCents((int) round($productPriceMoney->cents() / $months));
    }

    /**
     * 将上游周期别名归一为本地标准计费周期键。
     */
    public function mapSupplierBillingCycle(mixed $billingCycle): string
    {
        return match (strtolower(trim((string) $billingCycle))) {
            'free', 'monthly' => 'monthly',
            'quarterly' => 'quarterly',
            'semiannually', 'semi-annually', 'semi_annual', 'semi' => 'semiannually',
            'annually', 'yearly' => 'annually',
            'biennially', 'biennial' => 'biennially',
            'triennially', 'triennial' => 'triennially',
            'onetime', 'one_time', 'once' => 'onetime',
            default => 'monthly',
        };
    }

    /**
     * 解析计费周期对应的折算月数。
     */
    public function resolveBillingCycleMonths(mixed $billingCycle): int
    {
        $cycle = $this->mapSupplierBillingCycle($billingCycle);

        return self::IMPORT_PRICING_MONTHS[$cycle] ?? 1;
    }

    /**
     * 标准化上游周期字段键名（如 onetime -> one_time）。
     *
     * @param  array<string, mixed>  $pricingData
     * @return array<string, mixed>
     */
    public function normalizeImportedPricingKeys(array $pricingData): array
    {
        $normalized = [];

        foreach (self::SUB_PRICING_CYCLE_MAP as $source => $target) {
            if (! array_key_exists($source, $pricingData)) {
                continue;
            }

            $normalized[$target] = $pricingData[$source];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $pricingData
     */
    private function resolveFirstAvailablePricingValue(array $pricingData): mixed
    {
        foreach (array_keys(self::IMPORT_PRICING_MONTHS) as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $pricingData[$cycle];
            }
        }

        foreach (['biennially', 'triennially', 'onetime', 'onetime_fee', 'yearly'] as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $pricingData[$cycle];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $pricingData
     */
    private function resolveFirstAvailablePricingCycle(array $pricingData): string
    {
        foreach (array_keys(self::IMPORT_PRICING_MONTHS) as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $cycle;
            }
        }

        foreach (['biennially', 'triennially', 'onetime', 'onetime_fee', 'yearly'] as $cycle) {
            if (($pricingData[$cycle] ?? null) !== null && $pricingData[$cycle] !== '') {
                return $cycle;
            }
        }

        return 'monthly';
    }

    private function parsePositiveMoney(mixed $value): ?Money
    {
        if ($value instanceof Money) {
            return $value->isPositive() ? $value : null;
        }

        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value > 0 ? Money::fromYuan($value) : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $trimmed) === 1) {
                $money = Money::fromYuan($trimmed, allowRounding: true);

                return $money->isPositive() ? $money : null;
            }
        }

        $floatAmount = (float) $value;
        if ($floatAmount <= 0.0) {
            return null;
        }

        $money = Money::fromYuan(number_format($floatAmount, 2, '.', ''));

        return $money->isPositive() ? $money : null;
    }
}
