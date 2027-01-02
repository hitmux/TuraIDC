<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\ServiceStatus;
use App\Enums\ServiceStatusEnum;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceNatService;
use App\Services\ClientServiceConsole\ServiceResolverService;
use App\Services\ClientServiceConsole\ServiceSecurityGroupService;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Services\ClientServiceConsole\ServiceTrafficPackageService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Finance\Actions\SettleZeroAmountInvoiceAction;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceService;
use App\Services\Integrations\Payments\PaymentChannelService;
use App\Services\Integrations\Plugins\Adapters\PluginPaymentGateway;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Provisioning\Actions\CalculateServiceRenewPricingAction;
use App\Services\Site\SiteProductQuoteService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\UpgradeService;
use App\Support\StockReservation;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 财务、生命周期与上游边界安全修复纯单元测试（不依赖 MySQL）。
 * 覆盖 SEC-003 / SEC-004 / SEC-005 / SEC-008 / SEC-009 / SEC-010 / SEC-011 / SEC-024 / SEC-025 / SEC-026 / SEC-027 / SEC-047。
 */
final class FinanceLifecycleRemediationUnitTest extends TestCase
{
    // ── SEC-003: 流量包正金额、状态/试用校验与 0 元账单来源核验 ─────────────

    #[Test]
    public function sec003_zero_amount_settlement_rejects_traffic_package_and_unproven_upgrade_or_renew(): void
    {
        $action = new SettleZeroAmountInvoiceAction;

        $trafficInvoice = $this->makeModel(Invoice::class, [
            'type' => InvoiceType::UPGRADE,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '20.00',
            'coupon_id' => 1,
            'billing_cycle' => 'one_time',
            'config_pricing_snapshot' => ['meta' => ['kind' => 'traffic_package']],
            'config_snapshot' => ['original_amount' => '20.00'],
        ]);
        $this->assertFalse($action->needsZeroAmountSettlement($trafficInvoice));

        $unprovenRenew = $this->makeModel(Invoice::class, [
            'type' => InvoiceType::RENEW,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '0.00',
            'billing_cycle' => BillingCycle::MONTHLY,
            'config_snapshot' => ['local_renew_amount' => '20.00'],
        ]);
        $this->assertFalse($action->needsZeroAmountSettlement($unprovenRenew));

        $unprovenUpgrade = $this->makeModel(Invoice::class, [
            'type' => InvoiceType::UPGRADE,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '0.00',
            'billing_cycle' => BillingCycle::MONTHLY,
            'config_pricing_snapshot' => ['meta' => ['kind' => 'host_upgrade']],
        ]);
        $this->assertFalse($action->needsZeroAmountSettlement($unprovenUpgrade));

        $partialCouponRenew = $this->makeModel(Invoice::class, [
            'type' => InvoiceType::RENEW,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '10.00',
            'coupon_id' => 5,
            'billing_cycle' => BillingCycle::MONTHLY,
            'config_snapshot' => ['local_renew_amount' => '20.00'],
        ]);
        $this->assertFalse($action->needsZeroAmountSettlement($partialCouponRenew));
    }

    #[Test]
    public function sec003_zero_amount_settlement_allows_legitimate_full_coupon_and_zero_delta_config_upgrade(): void
    {
        $action = new SettleZeroAmountInvoiceAction;

        $fullCouponRenew = $this->makeModel(Invoice::class, [
            'type' => InvoiceType::RENEW,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '20.00',
            'coupon_id' => 8,
            'billing_cycle' => BillingCycle::MONTHLY,
            'config_snapshot' => ['local_renew_amount' => '20.00'],
        ]);
        $this->assertTrue($action->needsZeroAmountSettlement($fullCouponRenew));

        $zeroDeltaUpgrade = $this->makeModel(Invoice::class, [
            'type' => InvoiceType::UPGRADE,
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '0.00',
            'billing_cycle' => BillingCycle::MONTHLY,
            'config_pricing_snapshot' => [
                'base_amount' => '0.00',
                'config_amount' => '0.00',
                'meta' => [
                    'kind' => 'config_upgrade',
                    'diff' => '0.00',
                    'zero_delta_verified' => true,
                ],
            ],
        ]);
        $this->assertTrue($action->needsZeroAmountSettlement($zeroDeltaUpgrade));

        $freeNewPurchase = $this->makeModel(Invoice::class, [
            'type' => 'normal',
            'status' => InvoiceStatus::UNPAID,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'discount' => '0.00',
            'billing_cycle' => BillingCycle::MONTHLY,
        ]);
        $this->assertTrue($action->needsZeroAmountSettlement($freeNewPurchase));
    }

    #[Test]
    public function sec003_flowpacket_html_parse_disables_unparseable_or_zero_price_rows(): void
    {
        $detailService = new ServiceDetailService(
            new ProviderResolver(new ProviderRegistry([])),
            $this->createStub(OperationLogService::class),
            new ServiceResolverService,
            new ServiceTransformService(new ServiceResolverService),
        );

        $html = <<<'HTML'
<table class="table">
  <tbody>
    <tr>
      <td>1TB 流量包</td>
      <td>1024G</td>
      <td>价格解析异常</td>
      <td><a class="buy_flowpacket" data-id="11">购买</a></td>
    </tr>
    <tr>
      <td>2TB 流量包</td>
      <td>2048G</td>
      <td>¥0.00</td>
      <td><a class="buy_flowpacket" data-id="12">购买</a></td>
    </tr>
    <tr>
      <td>3TB 流量包</td>
      <td>3072G</td>
      <td>¥29.90</td>
      <td><a class="buy_flowpacket" data-id="13">购买</a></td>
    </tr>
  </tbody>
</table>
HTML;

        $packages = $this->invokePrivate($detailService, 'parseFlowPacketPage', [$html]);
        $this->assertCount(3, $packages);

        $this->assertSame('0.00', $packages[0]['price']);
        $this->assertSame(0, $packages[0]['enabled']);

        $this->assertSame('0.00', $packages[1]['price']);
        $this->assertSame(0, $packages[1]['enabled']);

        $this->assertSame('29.90', $packages[2]['price']);
        $this->assertSame(1, $packages[2]['enabled']);
    }

    #[Test]
    public function sec003_traffic_package_filters_non_positive_prices_and_guards_status_and_fulfillment(): void
    {
        $trafficService = new ServiceTrafficPackageService(
            $this->createStub(ServiceDetailService::class),
            $this->createStub(InvoiceService::class),
            $this->createStub(OperationLogService::class),
            $this->createStub(SettingService::class),
            new ProviderResolver(new ProviderRegistry([])),
        );

        $option = [
            'id' => 100,
            'option_type' => 1,
            'sub' => [
                ['id' => 1, 'option_name_first' => '1024', 'pricing' => ['one_time' => '0.00']],
                ['id' => 2, 'option_name_first' => '2048', 'pricing' => ['one_time' => '19.90']],
            ],
        ];
        $pulled = $this->invokePrivate($trafficService, 'pullPackagesFromProductOption', [$option]);
        $this->assertSame(0, $pulled[0]['enabled']);
        $this->assertSame(1, $pulled[1]['enabled']);

        $available = $this->invokePrivate($trafficService, 'buildAvailableTrafficPackages', [
            [
                ['target_value' => 1024, 'label' => '1TB', 'price' => '0.00', 'enabled' => 1],
                ['target_value' => 2048, 'label' => '2TB', 'price' => '19.90', 'enabled' => 1],
            ],
            $option,
            ['bwlimit' => 500],
        ]);
        $this->assertCount(1, $available);
        $this->assertSame(2048, $available[0]['target_value']);
        $this->assertSame('19.90', $available[0]['price']);

        $activeService = $this->makeModel(Service::class, ['status' => ServiceStatus::ACTIVE, 'billing_cycle' => BillingCycle::MONTHLY]);
        $this->invokePrivate($trafficService, 'assertServiceAllowsTrafficPackage', [$activeService]);

        foreach ([
            ['status' => ServiceStatus::SUSPENDED, 'billing_cycle' => BillingCycle::MONTHLY],
            ['status' => ServiceStatus::PENDING, 'billing_cycle' => BillingCycle::MONTHLY],
            ['status' => ServiceStatus::ACTIVE, 'billing_cycle' => BillingCycle::ON_TRIAL],
        ] as $attrs) {
            try {
                $this->invokePrivate($trafficService, 'assertServiceAllowsTrafficPackage', [$this->makeModel(Service::class, $attrs)]);
                $this->fail('非 ACTIVE 或试用服务应被拦截');
            } catch (BusinessException) {
                $this->addToAssertionCount(1);
            }
        }

        $zeroInvoice = $this->makeModel(Invoice::class, ['amount' => '0.00', 'paid_amount' => '0.00']);
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('流量包账单金额异常，已拒绝履约');
        $trafficService->processPaidTrafficPackageInvoice($zeroInvoice);
    }

    // ── SEC-004: 续费状态机守卫 ──────────────────────────────────────────────

    #[Test]
    public function sec004_renew_status_transition_never_activates_pending_admin_or_non_expired_suspended(): void
    {
        $action = new CalculateServiceRenewPricingAction(new ProviderResolver(new ProviderRegistry([])));

        // Negative: PENDING / CANCELLED / admin-suspended / non-expired suspended MUST NOT become Active
        $this->assertSame(ServiceStatusEnum::Pending, $action->resolveRenewedStatus(ServiceStatus::PENDING));
        $this->assertSame(ServiceStatusEnum::Cancelled, $action->resolveRenewedStatus(ServiceStatus::CANCELLED));
        $this->assertSame(
            ServiceStatusEnum::Suspended,
            $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, Service::SUSPENDED_REASON_EXPIRED, 'admin')
        );
        $this->assertSame(
            ServiceStatusEnum::Suspended,
            $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, '违规停机', 'system')
        );
        $this->assertSame(
            ServiceStatusEnum::Suspended,
            $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, null, null)
        );

        // Positive: EXPIRED, ACTIVE, and non-admin expired SUSPENDED restore to Active
        $this->assertSame(ServiceStatusEnum::Active, $action->resolveRenewedStatus(ServiceStatus::ACTIVE));
        $this->assertSame(ServiceStatusEnum::Active, $action->resolveRenewedStatus(ServiceStatus::EXPIRED));
        $this->assertSame(
            ServiceStatusEnum::Active,
            $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, Service::SUSPENDED_REASON_EXPIRED, 'system')
        );
        $this->assertSame(
            ServiceStatusEnum::Active,
            $action->resolveRenewedStatus(ServiceStatus::SUSPENDED, Service::SUSPENDED_REASON_EXPIRED, null)
        );
    }

    #[Test]
    public function sec004_try_unsuspend_upstream_blocks_admin_pending_and_non_expired_suspended(): void
    {
        $detailService = $this->createMock(ServiceDetailService::class);
        $detailService->expects($this->never())->method('resolveUpstreamContext');
        $suspension = new ServiceSuspensionService(
            $this->createStub(OperationLogService::class),
            $detailService,
            $this->createStub(ServiceTransformService::class),
        );

        $cases = [
            ['status' => ServiceStatus::SUSPENDED, 'suspended_reason' => Service::SUSPENDED_REASON_EXPIRED, 'provision_data' => ['suspended_origin' => 'admin']],
            ['status' => ServiceStatus::SUSPENDED, 'suspended_reason' => '滥用停机', 'provision_data' => []],
            ['status' => ServiceStatus::PENDING, 'suspended_reason' => null, 'provision_data' => []],
            ['status' => ServiceStatus::CANCELLED, 'suspended_reason' => null, 'provision_data' => []],
        ];

        foreach ($cases as $attrs) {
            $svc = $this->makeModel(Service::class, $attrs);
            $this->assertFalse($suspension->tryUnsuspendUpstream($svc, true));
        }
    }

    // ── SEC-005: 安全组持久化数字 ID 归属（彻底移除 OperationLog 与名称匹配）─

    #[Test]
    public function sec005_security_group_authorization_uses_only_persistent_numeric_ids_and_blocks_reapply(): void
    {
        $sgService = new ServiceSecurityGroupService(
            $this->createStub(OperationLogService::class),
            $this->createStub(ServiceDetailService::class),
            $this->createStub(ServiceTransformService::class),
            $this->createStub(ServiceNatService::class),
        );

        // Name-only collision must be rejected
        $this->assertFalse($this->invokePrivate($sgService, 'isSecurityGroupBoundToBindings', [
            ['ids' => [], 'names' => ['victim-sg']],
            1007,
            [['id' => 1007, 'name' => 'victim-sg']],
        ]));

        // Numeric ID match succeeds
        $this->assertTrue($this->invokePrivate($sgService, 'isSecurityGroupBoundToBindings', [
            ['ids' => [1007]],
            1007,
            [],
        ]));

        // Filter ignores names and only exposes applied + owned numeric IDs
        $filtered = $this->invokePrivate($sgService, 'filterSecurityGroupsByOwnedBindings', [
            [
                ['id' => 101, 'name' => 'shared-default', 'is_applied' => true],
                ['id' => 102, 'name' => 'colliding-name', 'is_applied' => false],
                ['id' => 103, 'name' => 'my-owned-group', 'is_applied' => false],
            ],
            ['ids' => [103], 'names' => ['colliding-name']],
        ]);
        $this->assertSame([101, 103], array_column($filtered, 'id'));

        // Re-applying an already-applied group is rejected
        $stubDetail = $this->createStub(ServiceDetailService::class);
        $stubDetail->method('findUserService')->willReturn($this->makeModel(Service::class, ['id' => 50, 'provision_data' => ['owned_security_group_ids' => [101]]]));
        $stubTransform = $this->createStub(ServiceTransformService::class);
        $stubTransform->method('canExecuteConsoleActions')->willReturn(true);

        $reapplyService = new class($this->createStub(OperationLogService::class), $stubDetail, $stubTransform, $this->createStub(ServiceNatService::class)) extends ServiceSecurityGroupService
        {
            public function resolveSecurityGroupContext(Service $service, bool $fresh = false): array
            {
                return [
                    'mode' => 'custom',
                    'groups' => [['id' => 101, 'name' => 'already-applied', 'is_applied' => true]],
                    'raw_groups' => [['id' => 101, 'name' => 'already-applied', 'is_applied' => true]],
                ];
            }
        };

        try {
            $reapplyService->applySecurityGroupForUser($this->makeModel(User::class, ['id' => 1]), 50, 101);
            $this->fail('已应用的安全组应拒绝重复应用');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('已应用', $exception->getMessage());
        }

        // Source code must no longer query OperationLog for security group ownership
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/ClientServiceConsole/ServiceSecurityGroupService.php');
        $this->assertStringNotContainsString('OperationLog::query', $source);
        $this->assertStringContainsString('owned_security_group_ids', $source);
    }

    // ── SEC-008 / SEC-024 / SEC-047: AutoRefund 加固 ─────────────────────────

    #[Test]
    public function sec008_sec024_sec047_auto_refund_provider_and_service_hardening(): void
    {
        $providerSource = (string) file_get_contents(dirname(__DIR__, 3).'/plugins/addons/auto_refund/src/Providers/AutoRefundServiceProvider.php');
        $this->assertStringContainsString("['api', 'admin.ip.allowlist', 'auth:sanctum', 'ensure.admin']", $providerSource);

        $serviceSource = (string) file_get_contents(dirname(__DIR__, 3).'/plugins/addons/auto_refund/src/Services/AutoRefundService.php');
        $this->assertStringContainsString('SqlLike::contains(', $serviceSource);
        $this->assertStringNotContainsString('"%{$keyword}%"', $serviceSource);
        $this->assertStringContainsString('自助退款结算取消', $serviceSource);
        $this->assertStringContainsString('自助退款恢复结算取消', $serviceSource);
        $this->assertStringContainsString('PushServiceToZjmfDownstreamJob::dispatch', $serviceSource);
    }

    // ── SEC-009: 工单回调新鲜度默认开启与跨供应商隔离 ────────────────────────

    #[Test]
    public function sec009_ticket_upstream_freshness_defaults_to_true_and_scoping_present(): void
    {
        $prev = getenv('TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS');
        $prevEnv = $_ENV['TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS'] ?? null;
        $prevServer = $_SERVER['TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS'] ?? null;
        putenv('TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS');
        unset($_ENV['TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS'], $_SERVER['TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS']);
        try {
            /** @var array<string, mixed> $config */
            $config = require dirname(__DIR__, 3).'/config/ticket_upstream.php';
            $this->assertTrue($config['callback_require_freshness']);
        } finally {
            if ($prev !== false) {
                putenv('TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS='.$prev);
            }
            if ($prevEnv !== null) {
                $_ENV['TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS'] = $prevEnv;
            }
            if ($prevServer !== null) {
                $_SERVER['TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS'] = $prevServer;
            }
        }

        $callbackSource = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/Ticket/TicketUpstreamCallbackService.php');
        $this->assertStringContainsString('resolveScopedBinding', $callbackSource);
        $this->assertStringContainsString("where('supplier_id', \$supplierId)", $callbackSource);
    }

    // ── SEC-010: ZjmfUpstream UpgradeService 校验、隐藏项过滤与快照增量合并 ──

    #[Test]
    public function sec010_upgrade_service_filters_hidden_options_and_preserves_protected_snapshot_keys(): void
    {
        $upgradeService = new UpgradeService(
            $this->createStub(SiteProductQuoteService::class),
            $this->createStub(ServiceDetailService::class),
            $this->createStub(InvoiceService::class),
            $this->createStub(CheckoutService::class),
        );

        $product = $this->makeModel(Product::class, [
            'config_options' => [
                [
                    'id' => 10,
                    'field' => 'cpu',
                    'option_type' => 6,
                    'hidden' => 0,
                    'sub' => [
                        ['id' => 101, 'option_name_first' => '2', 'hidden' => 0],
                        ['id' => 102, 'option_name_first' => '64', 'hidden' => 1],
                    ],
                ],
                [
                    'id' => 20,
                    'field' => 'internal_flag',
                    'option_type' => 6,
                    'hidden' => 1,
                    'sub' => [
                        ['id' => 201, 'option_name_first' => '1', 'hidden' => 0],
                    ],
                ],
            ],
        ]);

        // Negative: hidden option and hidden sub-option are rejected
        $this->assertNull($this->invokePrivate($upgradeService, 'buildConfigFromConfigOption', [$product, [20 => '201']]));
        $this->assertNull($this->invokePrivate($upgradeService, 'buildConfigFromConfigOption', [$product, [10 => '102']]));

        // Positive: visible option + visible sub-option succeeds
        $this->assertSame(['cpu' => '101'], $this->invokePrivate($upgradeService, 'buildConfigFromConfigOption', [$product, [10 => '101']]));

        // Snapshot incremental merge preserves all system keys and ignores forged protected keys
        $merged = UpgradeService::mergeConfigSnapshot(
            [
                'cpu' => '2',
                'stock_reserved' => 1,
                'stock_unlimited_at_reserve' => false,
                'fulfillment_pending' => true,
                'admin_manual' => true,
                'product_full_path' => '云服务器 / 香港',
            ],
            [
                'cpu' => '4',
                'stock_reserved' => 0,
                'admin_manual' => false,
            ]
        );
        $this->assertSame('4', $merged['cpu']);
        $this->assertSame(1, $merged['stock_reserved']);
        $this->assertFalse($merged['stock_unlimited_at_reserve']);
        $this->assertTrue($merged['fulfillment_pending']);
        $this->assertTrue($merged['admin_manual']);
        $this->assertSame('云服务器 / 香港', $merged['product_full_path']);

        // Reject inactive or trial services in resolveConfigUpgradeContext
        $detailService = $this->createStub(ServiceDetailService::class);
        $detailService->method('findUserService')->willReturnOnConsecutiveCalls(
            $this->makeModel(Service::class, ['status' => ServiceStatus::SUSPENDED, 'billing_cycle' => BillingCycle::MONTHLY, 'product' => $product]),
            $this->makeModel(Service::class, ['status' => ServiceStatus::ACTIVE, 'billing_cycle' => BillingCycle::ON_TRIAL, 'product' => $product]),
        );
        $guardedUpgrade = new UpgradeService(
            $this->createStub(SiteProductQuoteService::class),
            $detailService,
            $this->createStub(InvoiceService::class),
            $this->createStub(CheckoutService::class),
        );
        $user = $this->makeModel(User::class, ['id' => 1]);
        $suspendedResp = $guardedUpgrade->configUpgrade($user, ['hid' => 1, 'configoption' => [10 => '101']]);
        $trialResp = $guardedUpgrade->configUpgrade($user, ['hid' => 1, 'configoption' => [10 => '101']]);
        $this->assertSame(400, $suspendedResp['status']);
        $this->assertSame(400, $trialResp['status']);
    }

    // ── SEC-011 / SEC-025 / SEC-026 / SEC-027 ────────────────────────────────

    #[Test]
    public function sec026_plugin_payment_gateway_passes_channel_key_on_verify_notify_and_fail_closes_corrupt_secrets(): void
    {
        $runtime = $this->createMock(PluginRuntimeRegistry::class);
        $runtime->expects($this->once())
            ->method('execute')
            ->with(
                'payment',
                'epay',
                'payment.verify_notify',
                ['out_trade_no' => 'PAY123'],
                ['channel_key' => 'gorix'],
            )
            ->willReturn(['success' => true, 'data' => ['verified' => true]]);

        $manifest = new PluginManifest(
            domain: 'payment',
            slug: 'epay',
            key: 'epay',
            name: '易支付',
            version: '1.0.0',
            entryClass: 'FakeEntry',
            providerClass: null,
            capabilities: ['refund'],
            configSchema: [],
            basePath: '/tmp',
        );

        $gateway = new PluginPaymentGateway($runtime, $manifest, 'gorix');
        $this->assertTrue($gateway->verifyNotify(['out_trade_no' => 'PAY123']));

        // Corrupt secret payload in failClosed mode MUST throw BusinessException
        $channelService = new PaymentChannelService($this->createStub(PluginConfigRepository::class));
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('支付渠道密钥解密失败');
        $this->invokePrivate($channelService, 'decodeSecrets', ['corrupt-non-encrypted-payload', true]);
    }

    #[Test]
    public function sec011_sec025_sec027_guards_and_stock_reservation_math(): void
    {
        // SEC-027 StockReservation net math
        $this->assertSame(7, StockReservation::available(10, 3));
        $this->assertSame(0, StockReservation::available(2, 5));
        $this->assertSame(-1, StockReservation::available(-1, 5));

        $productSyncSource = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/ProductCatalog/ProductSyncService.php');
        $this->assertStringContainsString('persistBatchSyncedStock', $productSyncSource);

        // SEC-011 lock:renew:service: guard
        $hostSource = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/ZjmfUpstream/HostService.php');
        $provisionSource = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/ZjmfUpstream/UpstreamProvisionService.php');
        $this->assertStringContainsString('lock:renew:service:', $hostSource);
        $this->assertStringContainsString('lock:renew:service:', $provisionSource);

        // SEC-025 unverified user credit block & SEC-010 config_upgrade dispatch in PaymentService
        $paymentSource = (string) file_get_contents(dirname(__DIR__, 3).'/app/Services/Finance/PaymentService.php');
        $this->assertStringContainsString('unverified_user_recharge_blocked', $paymentSource);
        $this->assertStringContainsString('fulfillPaidConfigUpgradeInvoice', $paymentSource);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $attributes
     * @return T
     */
    private function makeModel(string $class, array $attributes): object
    {
        $model = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $relations = [];
        $raw = [];
        foreach ($attributes as $key => $value) {
            if (in_array($key, ['product', 'order', 'service', 'invoice'], true) && is_object($value)) {
                $relations[$key] = $value;
            } else {
                $raw[$key] = is_array($value) && in_array($key, ['config_snapshot', 'config_pricing_snapshot', 'coupon_snapshot', 'provision_data', 'config_options'], true)
                    ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : $value;
            }
        }
        $model->setRawAttributes($raw, true);
        foreach ($relations as $name => $relation) {
            $model->setRelation($name, $relation);
        }

        return $model;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function invokePrivate(object $target, string $method, array $args = []): mixed
    {
        $ref = new \ReflectionMethod($target, $method);

        return $ref->invokeArgs($target, $args);
    }
}
