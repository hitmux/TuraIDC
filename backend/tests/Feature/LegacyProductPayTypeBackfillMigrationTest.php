<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\BillingCycle;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use App\Services\ZjmfUpstream\ProductService as ZjmfProductService;
use App\Support\ProductPayType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 存量商品 pay_type 幂等回填迁移测试：
 * 覆盖 6 类历史定价样本，验证按原始 JSON 准确回填、避免误伤弹性配置商品、
 * 多次执行幂等以及回填后报价可正常下单。
 */
class LegacyProductPayTypeBackfillMigrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_backfill_migration_classifies_legacy_products_idempotently_and_preserves_elastic_products(): void
    {
        $suffix = bin2hex(random_bytes(4));

        // 1. 纯 free: 0.00 → 回填为 free
        $pureFree = $this->createRawLegacyProduct($suffix.'-pure-free', ['free' => '0.00']);

        // 2. free: 0.00 + monthly: -1（其余周期禁用）→ 回填为 free
        $freeWithDisabledMonthly = $this->createRawLegacyProduct($suffix.'-free-neg-monthly', [
            'free' => '0.00',
            'monthly' => '-1',
        ]);

        // 3. 纯 one_time: 199.00 → 回填为 onetime
        $pureOnetime = $this->createRawLegacyProduct($suffix.'-pure-onetime', ['one_time' => '199.00']);

        // 4. 纯 one_time: 0.00（搭配可计价配置项）→ 回填为 onetime
        $zeroOnetime = $this->createRawLegacyProduct($suffix.'-zero-onetime', ['one_time' => '0.00'], [
            [
                'id' => 101,
                'field' => 'cpu',
                'name' => 'CPU',
                'option_type' => 6,
                'sub' => [
                    [
                        'id' => 1001,
                        'option_name' => '2核',
                        'value' => '2',
                        'pricing' => ['one_time' => '50.00'],
                    ],
                ],
            ],
        ]);

        // 5. 混合 monthly + one_time → 保守保持 recurring
        $mixed = $this->createRawLegacyProduct($suffix.'-mixed', [
            'monthly' => '19.00',
            'one_time' => '199.00',
        ]);

        // 6a. 弹性配置商品：pricing 为空数组 []（价格全在配置项里）→ 保持 recurring，绝不误判为 free
        $elasticEmpty = $this->createRawLegacyProduct($suffix.'-elastic-empty', [], [
            [
                'id' => 102,
                'field' => 'cpu',
                'name' => 'CPU',
                'option_type' => 6,
                'sub' => [
                    [
                        'id' => 1002,
                        'option_name' => '2核',
                        'value' => '2',
                        'pricing' => ['monthly' => '29.00'],
                    ],
                ],
            ],
        ]);

        // 6b. 弹性配置商品：pricing 为 monthly: 0.00 → 保持 recurring
        $elasticZeroMonthly = $this->createRawLegacyProduct($suffix.'-elastic-zero-monthly', [
            'monthly' => '0.00',
        ], [
            [
                'id' => 103,
                'field' => 'cpu',
                'name' => 'CPU',
                'option_type' => 6,
                'sub' => [
                    [
                        'id' => 1003,
                        'option_name' => '4核',
                        'value' => '4',
                        'pricing' => ['monthly' => '49.00'],
                    ],
                ],
            ],
        ]);

        $migration = require base_path('database/migrations/2026_12_23_000001_backfill_legacy_product_pay_type.php');
        $migration->up();

        // 再次运行验证幂等
        $migration->up();

        $this->assertSame(ProductPayType::FREE, (string) DB::table('products')->where('id', $pureFree->id)->value('pay_type'));
        $this->assertSame(ProductPayType::FREE, (string) DB::table('products')->where('id', $freeWithDisabledMonthly->id)->value('pay_type'));
        $this->assertSame(ProductPayType::ONETIME, (string) DB::table('products')->where('id', $pureOnetime->id)->value('pay_type'));
        $this->assertSame(ProductPayType::ONETIME, (string) DB::table('products')->where('id', $zeroOnetime->id)->value('pay_type'));
        $this->assertSame(ProductPayType::RECURRING, (string) DB::table('products')->where('id', $mixed->id)->value('pay_type'));
        $this->assertSame(ProductPayType::RECURRING, (string) DB::table('products')->where('id', $elasticEmpty->id)->value('pay_type'));
        $this->assertSame(ProductPayType::RECURRING, (string) DB::table('products')->where('id', $elasticZeroMonthly->id)->value('pay_type'));

        // 回填后报价可正常下单
        $checkout = app(CheckoutService::class);

        $freeQuote = $checkout->quote($pureFree->fresh(), BillingCycle::FREE);
        $this->assertSame('0.00', $freeQuote['total_amount']);

        $freeDisabledQuote = $checkout->quote($freeWithDisabledMonthly->fresh(), BillingCycle::FREE);
        $this->assertSame('0.00', $freeDisabledQuote['total_amount']);

        $onetimeQuote = $checkout->quote($pureOnetime->fresh(), BillingCycle::ONE_TIME);
        $this->assertSame('199.00', $onetimeQuote['total_amount']);

        $zeroOnetimeQuote = $checkout->quote($zeroOnetime->fresh(), BillingCycle::ONE_TIME, ['cpu' => '2']);
        $this->assertSame('50.00', $zeroOnetimeQuote['total_amount']);

        $elasticQuote = $checkout->quote($elasticEmpty->fresh(), BillingCycle::MONTHLY, ['cpu' => '2']);
        $this->assertSame('29.00', $elasticQuote['total_amount']);

        $elasticZeroMonthlyQuote = $checkout->quote($elasticZeroMonthly->fresh(), BillingCycle::MONTHLY, ['cpu' => '4']);
        $this->assertSame('49.00', $elasticZeroMonthlyQuote['total_amount']);

        // ZjmfUpstream 商品导出：空基础价且未填写 pay_type 的历史弹性商品保守回落 recurring，不再误判为 free
        DB::table('products')->where('id', $elasticEmpty->id)->update(['pay_type' => '']);
        $upstreamConfig = app(ZjmfProductService::class)->config((int) $elasticEmpty->id);
        $exportedPayType = json_decode((string) data_get($upstreamConfig, 'data.products.pay_type', '{}'), true);
        $this->assertSame(ProductPayType::RECURRING, $exportedPayType['pay_type'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $rawPricing
     * @param  array<int, array<string, mixed>>  $configOptions
     */
    private function createRawLegacyProduct(string $nameSuffix, array $rawPricing, array $configOptions = []): Product
    {
        $product = Product::query()->create([
            'custom_display_name' => 'Legacy PayType '.$nameSuffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => $configOptions,
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'pay_type' => ProductPayType::RECURRING,
        ]);

        // 直接写库模拟升级前未清洗的原始 pricing JSON 与默认 recurring pay_type
        DB::table('products')->where('id', (int) $product->id)->update([
            'pay_type' => ProductPayType::RECURRING,
            'pricing' => json_encode($rawPricing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $product->fresh();
    }
}
