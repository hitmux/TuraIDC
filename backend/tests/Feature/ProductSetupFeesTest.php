<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Resources\Site\V2\SiteProductCardResource;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Services\Finance\CheckoutService;
use App\Services\ProductCatalog\ProductV2QueryService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 每周期独立初装费（对齐魔方定价表「每周期两个数：初装费 + 价格」）：
 * setup_fees[cycle] 优先，未配置周期回落全局 setup_fee 列。
 */
class ProductSetupFeesTest extends TestCase
{
    use DatabaseTransactions;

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

    public function test_admin_product_detail_exposes_setup_fees_under_pricing_and_round_trips_via_put(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'setup-fee-role-'.$suffix,
            'label' => 'Setup Fee Role',
            'permissions' => [AdminPermissions::PRODUCT_LIST, AdminPermissions::PRODUCT_MANAGE],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'setup-fee-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Setup Fee Admin',
            'email' => 'setup-fee-'.$suffix.'@example.com',
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);

        $firstGroup = FirstProductGroup::query()->create([
            'code' => 'setup-fee-'.$suffix,
            'name' => 'Setup Fee First '.$suffix,
            'slug' => 'setup-fee-'.$suffix,
            'description' => 'Setup Fee',
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
        ]);
        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => 'Setup Fee Second '.$suffix,
            'slug' => 'setup-fee-second-'.$suffix,
            'description' => 'Setup Fee Second',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
        $thirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => 'Setup Fee Third '.$suffix,
            'slug' => 'setup-fee-third-'.$suffix,
            'description' => 'Setup Fee Third',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);

        $product = Product::query()->create([
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => (string) $firstGroup->code,
            'custom_display_name' => '初装费回环商品 '.$suffix,
            'product_type' => (string) $firstGroup->code,
            'pricing' => [
                'monthly' => '20.00',
                'annually' => '200.00',
                'biennially' => '360.00',
            ],
            'setup_fee' => '8.00',
            'setup_fees' => [
                'monthly' => '3.50',
                'annually' => '15.00',
                'biennially' => '25.00',
            ],
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        // 1. GET 详情：setup_fees 位于 data.product.pricing.setup_fees，不在 data.product 顶层
        $detailResponse = $this->getJson('/api/v2/admin/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.product.pricing.setup_fees.monthly', '3.50')
            ->assertJsonPath('data.product.pricing.setup_fees.annually', '15.00')
            ->assertJsonPath('data.product.pricing.setup_fees.biennially', '25.00')
            ->assertJsonMissingPath('data.product.setup_fees');

        $loadedSetupFees = (array) $detailResponse->json('data.product.pricing.setup_fees');
        $loadedPricing = (array) $detailResponse->json('data.product.pricing.items');

        // 2. PUT 回传：按 pricing.setup_fees 原样回填并更新其中一项，不能把其他周期清零
        $loadedSetupFees['monthly'] = '4.00';
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '初装费回环商品-更新 '.$suffix,
            'third_product_group_id' => (int) $thirdGroup->id,
            'pricing' => $loadedPricing,
            'setup_fee' => '8.00',
            'setup_fees' => $loadedSetupFees,
        ])
            ->assertOk()
            ->assertJsonPath('data.product.pricing.setup_fees.monthly', '4.00')
            ->assertJsonPath('data.product.pricing.setup_fees.annually', '15.00')
            ->assertJsonPath('data.product.pricing.setup_fees.biennially', '25.00')
            ->assertJsonMissingPath('data.product.setup_fees');

        $reloaded = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(
            ['monthly' => '4.00', 'annually' => '15.00', 'biennially' => '25.00'],
            $reloaded->setupFeesArray()
        );
    }
}
