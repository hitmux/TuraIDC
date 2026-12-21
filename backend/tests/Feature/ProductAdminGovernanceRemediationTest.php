<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use App\Services\ProductCatalog\ProductAdminService;
use App\Services\ProductCatalog\ProductGroupV2QueryService;
use App\Services\ProductCatalog\ProductSiteService;
use App\Services\ProductCatalog\ProductV2QueryService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 商品管理与查询白名单回归测试：
 * - P1 #3: provision_credential_rule 落库保留 enabled=true，二次编辑不丢失且兼容历史无 enabled 数据；
 * - P2 #8: pay_type=free 免正周期价、pay_type=onetime 校验 pricing.one_time、Request 校验枚举与费率范围；
 * - P1 #1: ProductV2QueryService / ProductGroupV2QueryService / ProductSiteService 选列白名单含扩展列。
 */
class ProductAdminGovernanceRemediationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_provision_password_rule_retains_enabled_across_partial_updates_and_supports_legacy_shape(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $thirdGroup = $this->createProductGroupHierarchy();
        $adminService = app(ProductAdminService::class);

        $created = $adminService->createProduct([
            'display_name' => '密码规则测试商品',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pricing' => ['monthly' => '29.00'],
            'purchase_requires' => [
                'provision_credential_rule' => [
                    'enabled' => true,
                    'length' => 14,
                    'uppercase' => true,
                    'lowercase' => true,
                    'digits' => true,
                    'special' => false,
                ],
            ],
        ]);

        $savedRule = $created->purchase_requires['provision_credential_rule'] ?? null;
        $this->assertIsArray($savedRule);
        $this->assertTrue((bool) ($savedRule['enabled'] ?? false));
        $this->assertSame(14, (int) ($savedRule['length'] ?? 0));

        // 再次编辑仅修改名称（不传 purchase_requires）：不能因为回填缺少 enabled 而静默抹除规则
        $updated = $adminService->updateProduct($created, [
            'display_name' => '密码规则测试商品-二次编辑',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pricing' => ['monthly' => '29.00'],
        ]);

        $afterUpdate = $updated->fresh()->purchase_requires['provision_credential_rule'] ?? null;
        $this->assertIsArray($afterUpdate);
        $this->assertTrue((bool) ($afterUpdate['enabled'] ?? false));
        $this->assertSame(14, (int) ($afterUpdate['length'] ?? 0));
        $this->assertTrue((bool) ($afterUpdate['uppercase'] ?? false));

        // 兼容历史库里缺少 enabled 键的旧数据：再次编辑回填时应自动补齐 enabled=true 而非清空
        Product::query()->whereKey((int) $created->id)->update([
            'purchase_requires' => json_encode([
                'provision_credential_rule' => [
                    'length' => 12,
                    'uppercase' => true,
                    'lowercase' => false,
                    'digits' => true,
                    'special' => false,
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $legacyMigrated = $adminService->updateProduct($created->fresh(), [
            'display_name' => '密码规则测试商品-旧数据兼容',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pricing' => ['monthly' => '29.00'],
        ]);
        $legacyRule = $legacyMigrated->fresh()->purchase_requires['provision_credential_rule'] ?? null;
        $this->assertIsArray($legacyRule);
        $this->assertTrue((bool) ($legacyRule['enabled'] ?? false));
        $this->assertSame(12, (int) ($legacyRule['length'] ?? 0));

        // 显式关闭 enabled=false 时清空规则
        $disabled = $adminService->updateProduct($created->fresh(), [
            'display_name' => '密码规则测试商品-关闭',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pricing' => ['monthly' => '29.00'],
            'purchase_requires' => [
                'provision_credential_rule' => [
                    'enabled' => false,
                    'length' => 12,
                    'uppercase' => true,
                ],
            ],
        ]);
        $this->assertArrayNotHasKey('provision_credential_rule', (array) $disabled->fresh()->purchase_requires);
    }

    public function test_free_and_onetime_product_creation_and_request_validation(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $thirdGroup = $this->createProductGroupHierarchy();

        // 1. pay_type=free 创建时允许空 pricing / 不传 pricing
        $freeResp = $this->postJson('/api/v2/admin/products', [
            'display_name' => '免费领取测试商品',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pay_type' => 'free',
            'pricing' => [],
        ])->assertOk();
        $freeId = (int) ($freeResp->json('data.product.id') ?? $freeResp->json('data.id') ?? 0);
        $this->assertGreaterThan(0, $freeId);
        $this->assertSame('free', Product::query()->findOrFail($freeId)->payType());

        // 2. pay_type=onetime 正确保存 pricing.one_time 与 setup_fees.one_time
        $onetimeResp = $this->postJson('/api/v2/admin/products', [
            'display_name' => '一次性买断测试商品',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pay_type' => 'onetime',
            'pricing' => ['one_time' => '199.00'],
            'setup_fees' => ['one_time' => '15.00'],
            'referral_reward_rate' => 20,
        ])->assertOk();
        $onetimeId = (int) ($onetimeResp->json('data.product.id') ?? $onetimeResp->json('data.id') ?? 0);
        $onetimeProduct = Product::query()->findOrFail($onetimeId);
        $this->assertSame('onetime', $onetimeProduct->payType());
        $this->assertSame('199.00', (string) ($onetimeProduct->pricing['one_time'] ?? ''));
        $this->assertSame(15.0, $onetimeProduct->getSetupFeeByBillingCycle('one_time'));

        // 3. pay_type=onetime 缺少 pricing.one_time 被服务层拦截
        try {
            app(ProductAdminService::class)->createProduct([
                'display_name' => '一次性缺价格',
                'third_product_group_id' => (int) $thirdGroup->id,
                'pay_type' => 'onetime',
                'pricing' => ['monthly' => '10.00'],
            ]);
            $this->fail('pay_type=onetime 缺少 one_time 价格必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('一次性价格', $exception->getMessage());
        }

        // 4. 非法 pay_type 与超界 referral_reward_rate 被 FormRequest 422 拦截
        $this->postJson('/api/v2/admin/products', [
            'display_name' => '非法付费类型',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pay_type' => 'invalid_type',
            'pricing' => ['monthly' => '10.00'],
        ])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['pay_type']]]);

        $this->postJson('/api/v2/admin/products', [
            'display_name' => '超界推介费率',
            'third_product_group_id' => (int) $thirdGroup->id,
            'pay_type' => 'recurring',
            'pricing' => ['monthly' => '10.00'],
            'referral_reward_rate' => 150,
        ])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['referral_reward_rate']]]);
    }

    public function test_product_query_services_select_extended_columns_for_site_and_group_lists(): void
    {
        $thirdGroup = $this->createProductGroupHierarchy();
        $firstGroup = $thirdGroup->secondProductGroup->firstProductGroup;

        $product = Product::query()->create([
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => (string) $firstGroup->code,
            'custom_display_name' => '扩展列白名单校验商品',
            'product_type' => (string) $firstGroup->code,
            'pricing' => ['monthly' => '20.00', 'annually' => '200.00'],
            'setup_fee' => '10.00',
            'setup_fees' => ['monthly' => '3.00', 'annually' => '0.00'],
            'allow_qty' => 1,
            'pay_type' => 'recurring',
            'referral_reward_rate' => '12.50',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 0,
        ]);

        // ProductGroupV2QueryService::paginateSiteProducts
        $groupPage = app(ProductGroupV2QueryService::class)->paginateSiteProducts((int) $thirdGroup->id, 3, ['page' => 1, 'page_size' => 10]);
        $groupItem = collect($groupPage->items())->firstWhere('id', (int) $product->id);
        $this->assertInstanceOf(Product::class, $groupItem);
        $this->assertSame(1, (int) $groupItem->allow_qty);
        $this->assertSame('recurring', $groupItem->payType());
        $this->assertSame(12.5, $groupItem->referralRewardRate());
        $this->assertSame(3.0, $groupItem->getSetupFeeByBillingCycle('monthly'));

        // ProductSiteService::siteProductsByGroupIds
        $siteGroups = app(ProductSiteService::class)->siteProductsByGroupIds([(int) $thirdGroup->id]);
        $siteCard = collect($siteGroups)->flatMap(fn (array $g) => (array) ($g['products'] ?? []))->firstWhere('id', (int) $product->id);
        $this->assertIsArray($siteCard);
        $entries = collect($siteCard['pricing_entries'] ?? [])->keyBy('cycle');
        $this->assertSame('3.00', $entries['monthly']['setup_fee'] ?? null);
        $this->assertSame('0.00', $entries['annually']['setup_fee'] ?? null);

        // ProductV2QueryService::findSiteProduct
        $siteLoaded = app(ProductV2QueryService::class)->findSiteProduct((int) $product->id);
        $this->assertSame(1, (int) $siteLoaded->allow_qty);
        $this->assertSame(3.0, $siteLoaded->getSetupFeeByBillingCycle('monthly'));
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'v2-gov-'.$suffix,
            'label' => 'V2 Gov',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'v2-gov-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'V2 Gov',
            'email' => 'v2-gov-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function createProductGroupHierarchy(): ThirdProductGroup
    {
        $suffix = bin2hex(random_bytes(4));
        $firstGroup = FirstProductGroup::query()->firstOrCreate(
            ['code' => 'vps'],
            [
                'name' => 'VPS Gov '.$suffix,
                'slug' => 'vps-gov-'.$suffix,
                'description' => 'VPS Gov',
                'sort_order' => 1,
                'is_visible' => 1,
                'is_system' => 0,
                'product_type' => 'vps',
            ],
        );
        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => 'Gov Second '.$suffix,
            'slug' => 'gov-second-'.$suffix,
            'description' => 'Gov Second',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);

        return ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => 'Gov Third '.$suffix,
            'slug' => 'gov-third-'.$suffix,
            'description' => 'Gov Third',
            'sort_order' => 1,
            'is_visible' => 1,
        ])->load('secondProductGroup.firstProductGroup');
    }
}
