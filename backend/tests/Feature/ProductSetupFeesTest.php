<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\Site\V2\SiteProductCardResource;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use App\Services\ProductCatalog\ProductV2QueryService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 每周期独立初装费（对齐魔方定价表「每周期两个数：初装费 + 价格」）：
 * setup_fees[cycle] 优先，未配置周期回落全局 setup_fee 列。
 */
class ProductSetupFeesTest extends TestCase
{
    /** @var list<int> */
    private array $productIds = [];

    protected function tearDown(): void
    {
        if ($this->productIds !== []) {
            DB::table('products')->whereIn('id', $this->productIds)->delete();
        }

        parent::tearDown();
    }

    public function test_per_cycle_setup_fee_overrides_global_and_falls_back(): void
    {
        $product = Product::query()->create([
            'name' => 'setup-fees-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '10.00',
            'setup_fees' => ['monthly' => '5.00', 'annually' => '99.00'],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        // monthly 有独立值 → 5.00；annually 有独立值 → 99.00；
        // quarterly 未配置 → 回落全局 10.00
        $this->assertSame(5.0, $product->getSetupFeeByBillingCycle('monthly'));
        $this->assertSame(99.0, $product->getSetupFeeByBillingCycle('annually'));
        $this->assertSame(10.0, $product->getSetupFeeByBillingCycle('quarterly'));
    }

    public function test_quote_uses_per_cycle_setup_fee(): void
    {
        $product = Product::query()->create([
            'name' => 'setup-fees-quote-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '10.00',
            'setup_fees' => ['monthly' => '5.00'],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', [], 1);

        // 月付初装费走独立值 5.00（而非全局 10.00），合计 9.90 + 5.00
        $this->assertSame('5.00', $quote['unit_setup_fee']);
        $this->assertSame('14.90', $quote['total_amount']);
    }

    public function test_site_product_card_resource_uses_per_cycle_setup_fee_and_query_service_selects_extended_columns(): void
    {
        $product = Product::query()->create([
            'name' => 'setup-fees-card-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00', 'quarterly' => '30.00', 'annually' => '100.00'],
            'setup_fee' => '8.00',
            'setup_fees' => ['monthly' => '2.00', 'annually' => '0.00'],
            'allow_qty' => 1,
            'pay_type' => 'recurring',
            'referral_reward_rate' => '15.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        // 1. ProductV2QueryService::findAdminProduct 必须选出新增列（不漏列）
        $adminLoaded = app(ProductV2QueryService::class)->findAdminProduct((int) $product->id);
        $this->assertSame(1, (int) $adminLoaded->allow_qty);
        $this->assertSame('recurring', $adminLoaded->payType());
        $this->assertSame(15.0, $adminLoaded->referralRewardRate());
        $this->assertSame(['monthly' => '2.00', 'annually' => '0.00'], $adminLoaded->setupFeesArray());

        // 2. SiteProductCardResource 按周期取初装费（monthly=2.00, quarterly回落8.00, annually=0.00）
        $card = (new SiteProductCardResource($adminLoaded))->resolve();
        $entriesByCycle = collect($card['pricing_entries'])->keyBy('cycle');
        $this->assertSame('2.00', $entriesByCycle['monthly']['setup_fee']);
        $this->assertSame('12.00', $entriesByCycle['monthly']['total_amount']);
        $this->assertSame('8.00', $entriesByCycle['quarterly']['setup_fee']);
        $this->assertSame('38.00', $entriesByCycle['quarterly']['total_amount']);
        $this->assertSame('0.00', $entriesByCycle['annually']['setup_fee']);
        $this->assertSame('100.00', $entriesByCycle['annually']['total_amount']);
    }
}
