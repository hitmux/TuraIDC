<?php

declare(strict_types=1);

use App\Constants\BillingCycle;
use App\Support\ProductPayType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 存量商品 pay_type 幂等回填：
 *
 * `2026_12_16_000003_add_pay_type_to_products_table` 新增 `pay_type` 列默认值为
 * `recurring`，导致历史纯免费（仅 `free >= 0`）或纯一次性买断（仅 `one_time >= 0`）
 * 商品在升级后仍被标为 `recurring`，前台与报价校验会拒绝合法下单。
 *
 * 本迁移直接读取原始 `products.pricing` JSON（严禁经过 Eloquent `Product::pricing`
 * 访问器），按非负有效周期精准回填：
 *   - 空/非法/全负（含弹性配置项定价商品）→ 保守保持 `recurring`；
 *   - 仅含 `free`（>= 0）→ 更新为 `free`；
 *   - 仅含 `one_time`（>= 0）→ 更新为 `onetime`；
 *   - 其余混合周期 → 保守保持 `recurring`。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'pay_type')) {
            return;
        }

        DB::table('products')
            ->select(['id', 'pay_type', 'pricing'])
            ->where('pay_type', ProductPayType::RECURRING)
            ->chunkById(500, function ($rows): void {
                $freeIds = [];
                $onetimeIds = [];

                foreach ($rows as $row) {
                    $rawPricing = $row->pricing;
                    $decoded = is_string($rawPricing) && trim($rawPricing) !== ''
                        ? json_decode($rawPricing, true)
                        : null;

                    if (! is_array($decoded)) {
                        continue;
                    }

                    $nonNegative = [];
                    foreach ($decoded as $cycle => $amount) {
                        $normalizedCycle = BillingCycle::normalize((string) $cycle);
                        if ($normalizedCycle === '' || ! is_numeric($amount) || (float) $amount < 0) {
                            continue;
                        }

                        $nonNegative[$normalizedCycle] = (float) $amount;
                    }

                    if ($nonNegative === []) {
                        continue;
                    }

                    if (count($nonNegative) === 1 && array_key_exists(BillingCycle::FREE, $nonNegative)) {
                        $freeIds[] = (int) $row->id;
                    } elseif (count($nonNegative) === 1 && array_key_exists(BillingCycle::ONE_TIME, $nonNegative)) {
                        $onetimeIds[] = (int) $row->id;
                    }
                }

                $now = now();

                if ($freeIds !== []) {
                    DB::table('products')
                        ->whereIn('id', $freeIds)
                        ->where('pay_type', ProductPayType::RECURRING)
                        ->update([
                            'pay_type' => ProductPayType::FREE,
                            'updated_at' => $now,
                        ]);
                }

                if ($onetimeIds !== []) {
                    DB::table('products')
                        ->whereIn('id', $onetimeIds)
                        ->where('pay_type', ProductPayType::RECURRING)
                        ->update([
                            'pay_type' => ProductPayType::ONETIME,
                            'updated_at' => $now,
                        ]);
                }
            });
    }

    public function down(): void
    {
        // 只新增不回滚：保留已回填的 pay_type，避免覆盖后续由管理员手工调整的商品付费类型。
    }
};
