<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Constants\BillingCycle;
use App\Constants\ServiceStatus;
use App\Enums\OrderStatusEnum;
use App\Enums\ServiceStatusEnum;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\AgentGroup;
use App\Models\AgentGroupDiscount;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CouponService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\ProductCatalog\Actions\NormalizeSyncedProductPayloadAction;
use App\Services\ProductCatalog\Actions\SyncSupplierProductPricingAction;
use App\Services\Provisioning\Actions\BindUpstreamServiceAction;
use App\Services\Provisioning\Actions\CalculateServiceRenewPricingAction;
use App\Services\Provisioning\Actions\PreviewServiceRenewAction;
use App\Services\Provisioning\Actions\ResolveProvisionHostnameAction;
use App\Services\System\SettingService;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\ValueObjects\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProvisioningAndCatalogActionsTest extends TestCase
{
    #[Test]
    public function resolve_provision_hostname_action_extracts_upstream_rule_and_generates_deterministic_hostname(): void
    {
        $action = new ResolveProvisionHostnameAction(
            new ProviderResolver(new ProviderRegistry([])),
            new SettingService,
        );

        $rule = $action->extractUpstreamHostnameRule([
            'data' => [
                'products' => [
                    [
                        'id' => 88,
                        'host' => [
                            'show' => 1,
                            'prefix' => 'chengdu',
                            'len_num' => 12,
                            'num' => 1,
                            'lower' => 1,
                        ],
                    ],
                ],
            ],
        ], 88);

        $this->assertSame('chengdu', $rule['prefix']);
        $this->assertSame(12, $rule['length']);
        $this->assertSame('0123456789abcdefghijklmnopqrstuvwxyz', $rule['pool']);

        $order = (new Order)->forceFill([
            'id' => 101,
            'order_no' => 'ORD202612260001',
            'user_id' => 42,
        ]);

        $hostA = $action->generateHostname($order, [
            'prefix' => 'chengdu',
            'length' => 12,
            'max_length' => 16,
            'pool' => '0123456789',
        ]);
        $hostB = $action->generateHostname($order, [
            'prefix' => 'chengdu',
            'length' => 12,
            'max_length' => 16,
            'pool' => '0123456789',
        ]);

        $this->assertSame($hostA, $hostB);
        $this->assertStringStartsWith('chengdu', $hostA);
        $this->assertSame(12, strlen($hostA));
        $this->assertMatchesRegularExpression('/\Achengdu[0-9]{5}\z/', $hostA);
    }

    #[Test]
    public function bind_upstream_service_action_maps_enums_encrypts_cache_and_guards_uncertain_attempts(): void
    {
        $resolver = $this->createStub(PluginBindingResolver::class);
        $resolver->method('upstreamServiceIdForService')->willReturn(null);
        $resolver->method('serviceProvisionProjection')->willReturn([]);
        $resolver->method('sanitizeServiceProvisionData')->willReturnCallback(
            static fn (array $data): array => $data
        );

        $action = new BindUpstreamServiceAction(
            $resolver,
            $this->createStub(ServiceUpstreamBindingWriter::class),
        );

        $this->assertSame(ServiceStatusEnum::Active, $action->resolveServiceStatusFromUpstream(['domainstatus' => 'Active']));
        $this->assertSame(ServiceStatusEnum::Suspended, $action->resolveServiceStatusFromUpstream(['domainstatus' => 'suspended']));
        $this->assertSame(ServiceStatusEnum::Cancelled, $action->resolveServiceStatusFromUpstream(['domainstatus' => 'Deleted']));
        $this->assertSame(ServiceStatusEnum::Pending, $action->resolveServiceStatusFromUpstream(['domainstatus' => 'unknown']));

        $this->assertSame(OrderStatusEnum::Completed, $action->resolveOrderStatusForServiceStatus(ServiceStatusEnum::Active));
        $this->assertSame(OrderStatusEnum::Processing, $action->resolveOrderStatusForServiceStatus(ServiceStatusEnum::Pending));

        $timestamp = Carbon::create(2027, 6, 1, 12, 0, 0, (string) config('app.timezone', 'UTC'))->getTimestamp();
        $order = (new Order)->forceFill(['billing_cycle' => BillingCycle::MONTHLY]);
        $expiry = $action->resolveServiceExpiry(['nextduedate' => $timestamp], $order);
        $this->assertInstanceOf(Carbon::class, $expiry);
        $this->assertSame($timestamp, $expiry->getTimestamp());

        $encrypted = $action->encryptConnectionCache([
            'hostname' => 'srv01',
            'username' => 'root',
            'password' => 'Pass!123',
            'port' => 22,
            'internal_ip' => '10.0.0.2',
        ]);
        $decoded = json_decode(Crypt::decryptString($encrypted), true);
        $this->assertIsArray($decoded);
        $this->assertSame('srv01', $decoded['hostname']);
        $this->assertSame(22, $decoded['port']);

        // 魔方财务驱动允许对账而不直接阻断
        $zjmfService = (new Service)->forceFill([
            'provision_data' => [
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'upstream_invoice_id' => 999,
                'upstream_provision_uncertain_at' => '2026-12-26 10:00:00',
            ],
        ]);
        $this->assertTrue($action->canReconcileUpstreamProvision($zjmfService));
        $action->assertNoUnresolvedUpstreamInvoice($zjmfService);

        // 非魔方财务驱动存在未确认标记时必须 fail-closed 拦截
        $genericService = (new Service)->forceFill([
            'provision_data' => [
                'provider_key' => 'hosting_panel',
                'upstream_provision_uncertain_at' => '2026-12-26 10:00:00',
            ],
        ]);
        $this->assertFalse($action->canReconcileUpstreamProvision($genericService));
        $this->expectException(ProvisionRetryNotAllowedException::class);
        $action->assertNoUnresolvedUpstreamInvoice($genericService);
    }

    #[Test]
    public function calculate_service_renew_pricing_action_enforces_money_floors_and_status_transitions(): void
    {
        $action = new CalculateServiceRenewPricingAction(
            new ProviderResolver(new ProviderRegistry([])),
            new PluginBindingResolver,
            new AgentDiscountService,
        );

        // 整数分 50% 底线边界校验
        $this->assertTrue($action->paysAtLeastHalf(Money::fromYuan('100.00'), Money::fromYuan('50.00')));
        $this->assertFalse($action->paysAtLeastHalf(Money::fromYuan('100.00'), Money::fromYuan('49.99')));
        $this->assertTrue($action->paysAtLeastHalf(Money::fromYuan('99.99'), Money::fromYuan('50.00')));
        $this->assertFalse($action->paysAtLeastHalf(Money::fromYuan('99.99'), Money::fromYuan('49.99')));

        // 成本底线与 50% 迁移底线联合校验
        $this->assertTrue($action->isCouponPayableAllowed(
            Money::fromYuan('100.00'),
            Money::fromYuan('60.00'),
            Money::fromYuan('55.00'),
            true
        ));
        $this->assertFalse($action->isCouponPayableAllowed(
            Money::fromYuan('100.00'),
            Money::fromYuan('54.99'),
            Money::fromYuan('55.00'),
            false
        ));

        // 续费后状态枚举流转
        $this->assertSame(ServiceStatusEnum::Active, $action->resolveRenewedStatus(ServiceStatus::EXPIRED));
        $this->assertSame(ServiceStatusEnum::Active, $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, Service::SUSPENDED_REASON_EXPIRED));
        $this->assertSame(ServiceStatusEnum::Suspended, $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, '违规暂停', 'admin'));
        $this->assertSame(ServiceStatusEnum::Pending, $action->resolveRenewedStatus(ServiceStatus::PENDING));
        $this->assertSame(ServiceStatusEnum::Cancelled, $action->resolveRenewedStatus(ServiceStatus::CANCELLED));

        // 锁价快照校验
        $this->assertFalse($action->hasValidLockedPricingCycle(['monthly' => ['base_amount' => '0.00', 'manual_amount' => null]]));
        $this->assertTrue($action->hasValidLockedPricingCycle(['monthly' => ['base_amount' => '19.90', 'manual_amount' => null]]));

        // 上游到期时间支持时间戳与日期字符串
        $parsedDate = $action->resolveUpstreamDueDate('2027-01-15 08:30:00');
        $this->assertInstanceOf(Carbon::class, $parsedDate);
        $this->assertSame('2027-01-15 08:30:00', $parsedDate->format('Y-m-d H:i:s'));

        // 代理折扣续费配置与当前周期预估金额
        $discountGroup = (new ProductDiscountGroup)->forceFill([
            'id' => 9,
            'min_discount_rate' => '70.00',
            'cost_rate' => '60.00',
            'status' => 1,
        ]);
        $agentGroup = (new AgentGroup)->forceFill(['id' => 7, 'name' => '核心渠道', 'status' => 1]);
        $agentGroup->setRelation('discounts', collect([
            (new AgentGroupDiscount)->forceFill([
                'product_discount_group_id' => 9,
                'discount_rate' => '80.00',
            ]),
        ]));
        $product = (new Product)->forceFill([
            'id' => 11,
            'product_discount_group_id' => 9,
            'pricing' => ['monthly' => '100.00', 'annually' => '1000.00'],
        ]);
        $product->setRelation('productDiscountGroup', $discountGroup);
        $user = (new User)->forceFill(['id' => 3, 'agent_group_id' => 7]);
        $user->setRelation('agentGroup', $agentGroup);
        $service = (new Service)->forceFill([
            'id' => 21,
            'billing_cycle' => BillingCycle::MONTHLY,
        ]);
        $service->setRelation('product', $product);

        $config = $action->buildRenewConfig($user, $service, $product, 0, false);
        $this->assertSame('80.00', $action->estimateCurrentCyclePrice($config, BillingCycle::MONTHLY)->toYuanString());

        $this->expectException(BusinessException::class);
        $action->assertLegacyPromoPayable(['legacy_payment_floor' => true], '100.00', '49.99');
    }

    #[Test]
    public function preview_service_renew_action_filters_coupons_against_cost_and_legacy_floors(): void
    {
        $couponService = $this->createStub(CouponService::class);
        $couponService->method('availableCouponsForCheckout')->willReturn([
            ['user_coupon_id' => 1, 'discount_amount' => '15.00', 'final_amount' => '65.00'],
            ['user_coupon_id' => 2, 'discount_amount' => '30.00', 'final_amount' => '50.00'], // 低于成本 60.00
        ]);
        $couponService->method('previewOwnedCoupon')->willReturn([
            'user_coupon_id' => 1,
            'discount_amount' => '15.00',
            'final_amount' => '65.00',
        ]);

        $pricingAction = new CalculateServiceRenewPricingAction(
            new ProviderResolver(new ProviderRegistry([])),
        );
        $previewAction = new PreviewServiceRenewAction($couponService, $pricingAction);

        $user = (new User)->forceFill(['id' => 12]);
        $product = (new Product)->forceFill([
            'id' => 33,
            'pricing' => ['monthly' => '100.00'],
        ]);
        $service = (new Service)->forceFill([
            'id' => 44,
            'name' => 'HK-ECS-01',
            'billing_cycle' => BillingCycle::MONTHLY,
            'auto_renew' => 1,
        ]);

        $renewConfig = [
            'cycles' => [[
                'billing_cycle' => BillingCycle::MONTHLY,
                'billing_cycle_label' => '月付',
                'original_amount' => '100.00',
                'amount' => '80.00',
                'cost_amount' => '60.00',
            ]],
            'default_cycle' => BillingCycle::MONTHLY,
            'supports_upstream' => false,
            'upstream_cycles_unavailable' => false,
            'legacy_payment_floor' => true,
            'host_id' => 0,
        ];

        $preview = $previewAction->execute($user, $service, $product, $renewConfig, BillingCycle::MONTHLY, 1);

        $this->assertCount(1, $preview['available_coupons']);
        $this->assertSame(1, $preview['selected_user_coupon_id']);
        $this->assertSame('80.00', $preview['renew_price']);
        $this->assertSame('15.00', $preview['cycles'][0]['discount_amount']);
        $this->assertSame('65.00', $preview['cycles'][0]['amount']);
    }

    #[Test]
    public function sync_supplier_product_pricing_action_computes_exact_multi_cycle_and_sub_pricing(): void
    {
        $action = new SyncSupplierProductPricingAction;

        // 19.99 * 12 = 239.88，整数分计算零浮点漂移
        $pricing = $action->buildImportedPricing([
            'monthly_price' => '19.99',
        ]);
        $this->assertSame('19.99', $pricing['monthly']);
        $this->assertSame('59.97', $pricing['quarterly']);
        $this->assertSame('119.94', $pricing['semiannually']);
        $this->assertSame('239.88', $pricing['annually']);

        // 由季付反推月价再组装全周期
        $derived = $action->buildImportedPricing([
            'product_price' => '90.00',
            'billingcycle' => 'quarterly',
        ]);
        $this->assertSame('30.00', $derived['monthly']);
        $this->assertSame('360.00', $derived['annually']);

        // 零价矩阵
        $zero = $action->buildZeroPricing();
        $this->assertSame('0.00', $zero['monthly']);
        $this->assertSame('0.00', $zero['annually']);

        // 子选项显式免费周期保持 0.00，正价周期按标准规范回填
        $subPricing = $action->normalizeImportedSubPricing([
            'monthly' => '10.00',
            'annually' => '0',
            'onetime' => '5.5',
        ]);
        $this->assertSame('10.00', $subPricing['monthly']);
        $this->assertSame('30.00', $subPricing['quarterly']);
        $this->assertSame('0.00', $subPricing['annually']);
        $this->assertSame('5.50', $subPricing['one_time']);
    }

    #[Test]
    public function normalize_synced_product_payload_action_normalizes_groups_trials_and_merges_config_options(): void
    {
        $action = new NormalizeSyncedProductPayloadAction;

        // 批量对接分组归一：去重、剔除无效名称或空商品列表
        $groups = $action->normalizeBulkConnectGroups([
            ['group_name' => ' 香港轻量 ', 'product_ids' => ['10', 10, 20, 0, -1]],
            ['group_name' => '  ', 'product_ids' => [30]],
            ['group_name' => '无商品组', 'product_ids' => [0]],
        ]);
        $this->assertSame([
            ['group_name' => '香港轻量', 'product_ids' => [10, 20]],
        ], $groups);

        // 试用台数归一：防溢出极大值 -> -1，非法负数 -> 1
        $this->assertSame(-1, $action->normalizeImportedTrialMaxPerUser('9999999999'));
        $this->assertSame(-1, $action->normalizeImportedTrialMaxPerUser(-1));
        $this->assertSame(0, $action->normalizeImportedTrialMaxPerUser(0));
        $this->assertSame(3, $action->normalizeImportedTrialMaxPerUser(3));
        $this->assertSame(1, $action->normalizeImportedTrialMaxPerUser(-5));

        // 试用载荷保留未知条件且规范排序已知条件
        $trial = $action->buildImportedTrialPayload([
            'ontrial' => 1,
            'ontrial_cycle' => 24,
            'ontrial_cycle_type' => 'hour',
            'ontrial_price' => '1.5',
            'ontrial_max_per_user' => 9999999999,
            'ontrial_num_rule' => 0,
            'ontrial_conditions' => ['REALNAME', 'custom_kyc', 'email', 'email'],
        ]);
        $this->assertSame(1, $trial['trial_enabled']);
        $this->assertSame(24, $trial['trial_days']);
        $this->assertSame('hour', $trial['trial_cycle_type']);
        $this->assertSame('1.50', $trial['trial_price']);
        $this->assertSame(-1, $trial['trial_max_per_user']);
        $this->assertSame(0, $trial['trial_once_per_user']);
        $this->assertSame(['email', 'realname', 'custom_kyc'], $trial['trial_conditions']);

        // 从名称提取默认 CPU/内存
        $this->assertSame(['4', '8'], $action->extractCpuMemoryDefaultsFromName('香港BGP 4核8G 云服务器'));
        $this->assertSame(['2', '512'], $action->extractCpuMemoryDefaultsFromName('入门型 2vCPU-512MB'));

        // 配置项合并：保留本地定价、加价与单向下架，结构取远端
        $merged = $action->mergeConfigOptionsPreservingPricing(
            [[
                'field' => 'datadisk',
                'hidden' => 1,
                'default_value' => 50,
                'pricing' => ['monthly' => '2.00'],
                'markup' => ['enabled' => true, 'mode' => 'fixed', 'fixed' => 5],
                'sub' => [
                    ['id' => 101, 'pricing' => ['monthly' => '2.00']],
                ],
            ]],
            [[
                'field' => 'datadisk',
                'hidden' => 0,
                'qty_maximum' => 1000,
                'sub' => [
                    ['id' => 101, 'qty_maximum' => 1000, 'pricing' => ['monthly' => '0.50']],
                ],
            ]]
        );
        $this->assertSame(1, $merged[0]['hidden']);
        $this->assertSame(1000, $merged[0]['qty_maximum']);
        $this->assertSame(50, $merged[0]['default_value']);
        $this->assertSame(['monthly' => '2.00'], $merged[0]['pricing']);
        $this->assertSame('fixed', $merged[0]['markup']['mode']);
        $this->assertSame(['monthly' => '2.00'], $merged[0]['sub'][0]['pricing']);
    }

    #[Test]
    public function normalize_synced_product_payload_action_handles_dirty_non_array_and_string_keyed_config_options(): void
    {
        $action = new NormalizeSyncedProductPayloadAction;

        $localDirty = [
            'broken_scalar' => 'invalid-entry',
            'opt_a' => [
                'markup' => ['enabled' => true, 'mode' => 'fixed', 'fixed' => 8],
                'pricing' => ['monthly' => '18.00'],
                'default_value' => 100,
                'hidden' => 1,
                'sub' => [
                    'bad_sub' => 'not-an-array',
                    'sub_a' => ['pricing' => ['monthly' => '9.00']],
                ],
            ],
            'null_entry' => null,
        ];

        $remoteDirty = [
            'ignored_int' => 123,
            'remote_a' => [
                'hidden' => 0,
                'qty_maximum' => 500,
                'sub' => [
                    'bad_remote_sub' => null,
                    'remote_sub_a' => ['pricing' => ['monthly' => '3.00'], 'qty_maximum' => 500],
                ],
            ],
        ];

        $carried = $action->carryOverLocalMarkup($localDirty, $remoteDirty);
        $this->assertCount(1, $carried);
        $this->assertSame(['enabled' => true, 'mode' => 'fixed', 'fixed' => 8], $carried[0]['markup']);

        $merged = $action->mergeConfigOptionsPreservingPricing($localDirty, $remoteDirty);
        $this->assertCount(1, $merged);
        $this->assertSame(1, $merged[0]['hidden']);
        $this->assertSame(100, $merged[0]['default_value']);
        $this->assertSame(['monthly' => '18.00'], $merged[0]['pricing']);
        $this->assertSame(['enabled' => true, 'mode' => 'fixed', 'fixed' => 8], $merged[0]['markup']);
        $this->assertCount(1, $merged[0]['sub']);
        $this->assertSame(['monthly' => '9.00'], $merged[0]['sub'][0]['pricing']);
    }

    public function test_calculate_service_renew_pricing_rejects_unknown_status_fail_closed(): void
    {
        $action = app(CalculateServiceRenewPricingAction::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('未知的服务状态值');

        $action->resolveRenewedStatus(99);
    }
}
