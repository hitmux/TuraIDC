<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Arr;

final class ClientPricingData
{
    /** @param array<string, mixed> $preview */
    public static function renewal(array $preview): array
    {
        $result = Arr::only($preview, [
            'service_id', 'service_name', 'billing_cycle', 'billing_cycle_label', 'expires_at',
            'renew_price', 'auto_renew', 'supports_upstream', 'upstream_cycles_unavailable',
            'default_cycle', 'available_coupons', 'selected_user_coupon_id', 'selected_coupon',
            'has_locked_pricing', 'has_custom_renew_pricing',
        ]);
        $result['cycles'] = array_map(static fn (array $cycle): array => Arr::only($cycle, [
            'billing_cycle', 'billing_cycle_label', 'original_amount', 'discount_amount', 'amount',
            'discount_kind', 'agent_discount_rate', 'agent_discount_amount',
        ]), $preview['cycles'] ?? []);

        foreach (['available_coupons', 'selected_coupon'] as $key) {
            if (is_array($result[$key] ?? null)) {
                $result[$key] = self::snapshot($result[$key]);
            }
        }

        return $result;
    }

    /** 历史配置包含商品自定义键，保留规格及展示价格，剔除内部报价和供应商字段。 */
    public static function snapshot(array $snapshot): array
    {
        foreach ($snapshot as $key => $value) {
            if (! self::allowsSnapshotKey((string) $key)) {
                unset($snapshot[$key]);
            } elseif (is_array($value)) {
                $snapshot[$key] = self::snapshot($value);
            }
        }

        return $snapshot;
    }

    /** 运行态报价保留对接方消费的 quote 容器。 */
    public static function serviceQuote(array $payload): array
    {
        $quote = $payload['quote'] ?? null;
        $payload = self::snapshot($payload);
        if (is_array($quote)) {
            $payload['quote'] = self::snapshot($quote);
        }

        return $payload;
    }

    public static function allowsSnapshotKey(string $key): bool
    {
        $key = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key));

        return ! in_array($key, ['quote', 'remote_error', 'supplier_id', 'provider_key', 'product_discount_group_id', 'min_discount_rate', 'stock_reserved', 'stock_unlimited_at_reserve'], true)
            && ! str_starts_with($key, 'cost_')
            && ! str_starts_with($key, 'upstream_');
    }
}
