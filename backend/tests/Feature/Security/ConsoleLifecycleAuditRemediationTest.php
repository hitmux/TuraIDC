<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Console\Commands\SyncUpstreamsCommand;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\AutomationLog;
use App\Models\ContentArticle;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Automation\AutoRenewService;
use App\Services\Automation\ServiceLifecycleAutomationService;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceIsoService;
use App\Services\ClientServiceConsole\ServiceNatService;
use App\Services\ClientServiceConsole\ServiceSecurityGroupService;
use App\Services\ClientServiceConsole\ServiceSnapshotService;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Services\ClientServiceConsole\ServiceTrafficPackageService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\ClientServiceConsole\ServiceUpgradeService;
use App\Services\Content\ContentArticleService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Notification\UserNotificationService;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Site\SeoRenderService;
use App\Services\Site\SiteHomeService;
use App\Services\Site\SiteProductReadService;
use App\Services\System\LogArchiveService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiClient;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiException;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\CloudApiMode;
use TuraIDC\Plugins\Servers\MofangCloud\Lib\LegacyCloudOperations;

/**
 * 服务控制台、生命周期自动化、自动开通、日志归档、SEO 与上游同步审计修复回归测试。
 */
class ConsoleLifecycleAuditRemediationTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_bug_c1_send_suspend_notifications_returns_zero_when_empty_and_runs_cancel_step(): void
    {
        $settingService = Mockery::mock(SettingService::class);
        $settingService->shouldReceive('getAutomationConfig')->once()->andReturn([
            'expire_suspend_enabled' => true,
            'expire_suspend_after_days' => 0,
            'expire_suspend_notify_enabled' => true,
            'expire_terminate_enabled' => true,
            'expire_terminate_after_days' => 7,
        ]);

        $notificationService = Mockery::mock(NotificationService::class);
        $userNotificationService = Mockery::mock(UserNotificationService::class);
        $suspensionService = Mockery::mock(ServiceSuspensionService::class);

        $service = new ServiceLifecycleAutomationService(
            $settingService,
            $notificationService,
            $userNotificationService,
            $suspensionService,
        );

        DB::beginTransaction();
        try {
            // 在事务内将所有到期暂停/可暂停候选移出窗口，确定性覆盖 0 命中时 $count=0 且继续执行 cancelExpiredServices
            DB::table('services')
                ->whereIn('status', [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED])
                ->update(['status' => ServiceStatus::CANCELLED]);

            $result = $service->handle();
            $this->assertSame(0, $result['suspended']);
            $this->assertSame(0, $result['suspend_notified']);
            $this->assertSame(0, $result['cancelled']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_sec_c4_snapshot_ownership_and_disk_ownership_are_strictly_enforced(): void
    {
        $service = new Service;
        $service->id = 501;
        $supplier = new Supplier;
        $supplier->id = 21;

        $runtime = new class
        {
            public int $deleteCalls = 0;

            public int $restoreCalls = 0;

            public int $createCalls = 0;

            public function getSnapshots(Supplier $supplier, int $hostId, ?string $jwt = null): array
            {
                return ['status' => 200, 'data' => ['list' => [
                    ['id' => 101, 'name' => 'owned-snap', 'type' => 'snap', 'disk_id' => 7],
                ]]];
            }

            public function getHostDetail(Supplier $supplier, int $hostId, ?string $jwt = null): array
            {
                return ['status' => 200, 'data' => [
                    'disk' => [
                        ['id' => 7, 'type' => 'system', 'size' => 40],
                    ],
                ]];
            }

            public function createSnapshot(Supplier $supplier, int $hostId, array $params, ?string $jwt = null): array
            {
                $this->createCalls++;

                return ['status' => 200, 'msg' => 'ok'];
            }

            public function deleteSnapshot(Supplier $supplier, int $hostId, int $snapshotId, ?string $jwt = null): array
            {
                $this->deleteCalls++;

                return ['status' => 200, 'msg' => 'ok'];
            }

            public function restoreSnapshot(Supplier $supplier, int $hostId, int $snapshotId, ?string $jwt = null): array
            {
                $this->restoreCalls++;

                return ['status' => 200, 'msg' => 'ok'];
            }
        };

        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->andReturn($service);
        $detailService->shouldReceive('resolveUpstreamContext')->andReturn([$runtime, $supplier, 88, 'jwt']);
        $detailService->shouldReceive('assertSuccess');
        $detailService->shouldReceive('extractPayload')->andReturnUsing(static fn (array $r): array => $r['data'] ?? $r);

        $transformService = Mockery::mock(ServiceTransformService::class);
        $transformService->shouldReceive('canExecuteConsoleActions')->andReturn(true);

        $logs = Mockery::mock(OperationLogService::class);
        $logs->shouldReceive('writeServiceConsoleLog');

        $snapshotService = new ServiceSnapshotService($logs, $detailService, $transformService);

        // 1) 删除非本实例快照：必须拒绝且不调用上游 deleteSnapshot
        try {
            $snapshotService->deleteSnapshotForUser(new User, 501, 999);
            $this->fail('Expected unowned snapshot delete to throw BusinessException.');
        } catch (BusinessException $e) {
            $this->assertSame(40400, $e->getErrorCode());
        }
        $this->assertSame(0, $runtime->deleteCalls);

        // 2) 回滚非本实例快照：必须拒绝且不调用上游 restoreSnapshot
        try {
            $snapshotService->restoreSnapshotForUser(new User, 501, 999);
            $this->fail('Expected unowned snapshot restore to throw BusinessException.');
        } catch (BusinessException $e) {
            $this->assertSame(40400, $e->getErrorCode());
        }
        $this->assertSame(0, $runtime->restoreCalls);

        // 3) 创建快照指定非本实例磁盘 ID：必须拒绝且不调用上游 createSnapshot
        try {
            $snapshotService->createSnapshotForUser(new User, 501, ['name' => 'test', 'type' => 'snap', 'disk_id' => 999]);
            $this->fail('Expected unowned disk_id snapshot creation to throw BusinessException.');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }
        $this->assertSame(0, $runtime->createCalls);

        // 4) 合法归属的快照与磁盘允许放行
        $snapshotService->createSnapshotForUser(new User, 501, ['name' => 'valid', 'type' => 'snap', 'disk_id' => 7]);
        $snapshotService->restoreSnapshotForUser(new User, 501, 101);
        $snapshotService->deleteSnapshotForUser(new User, 501, 101);
        $this->assertSame(1, $runtime->createCalls);
        $this->assertSame(1, $runtime->restoreCalls);
        $this->assertSame(1, $runtime->deleteCalls);

        // 5) LegacyCloudOperations::createSnapshot 同样拦截不属于当前主机的 disk_id
        $libDir = base_path('plugins/servers/mofang_cloud/lib');
        foreach ([
            'CloudApiMode.php',
            'CloudApiException.php',
            'CloudCredentials.php',
            'CloudApiClient.php',
            'CloudOperations.php',
            'LegacyCloudOperations.php',
        ] as $file) {
            require_once $libDir.'/'.$file;
        }

        $client = Mockery::mock(CloudApiClient::class);
        $client->shouldReceive('mode')->andReturn(CloudApiMode::Legacy);
        $client->shouldReceive('request')
            ->once()
            ->with('GET', '/clouds/88')
            ->andReturn(['id' => 88, 'disk' => [['id' => 7, 'type' => 'system', 'size' => 40]]]);
        $client->shouldNotReceive('request')->with('POST', '/disks/999/snapshots', Mockery::any());

        $legacyOps = new LegacyCloudOperations($client);
        $this->expectException(CloudApiException::class);
        $this->expectExceptionMessage('指定磁盘不属于当前实例');
        $legacyOps->createSnapshot(88, ['name' => 'bad-disk', 'type' => 'snap', 'disk_id' => 999]);
    }

    public function test_sec_h2_security_group_mutations_reject_shared_default_groups(): void
    {
        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->id = 601;

        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->andReturn($service);
        $detailService->shouldReceive('resolveManagedSupplierAndHost')->andThrow(new BusinessException('no-host'));

        $transformService = Mockery::mock(ServiceTransformService::class);
        $transformService->shouldReceive('canExecuteConsoleActions')->andReturn(true);

        $sgService = new class(Mockery::mock(OperationLogService::class), $detailService, $transformService, Mockery::mock(ServiceNatService::class)) extends ServiceSecurityGroupService
        {
            public function resolveSecurityGroupContext(Service $service, bool $fresh = false): array
            {
                // 组 50 是共享默认安全组（visible / is_applied），但未绑定为本服务自有创建
                return [
                    'mode' => 'native',
                    'host_id' => 88,
                    'groups' => [
                        ['id' => 50, 'name' => 'default-shared', 'is_applied' => true],
                    ],
                    'raw_groups' => [
                        ['id' => 50, 'name' => 'default-shared', 'is_applied' => true],
                    ],
                    'directions' => [['value' => 'in', 'label' => '入方向']],
                    'protocols' => [['value' => 'tcp', 'label' => 'TCP']],
                ];
            }
        };

        foreach ([
            fn () => $sgService->deleteSecurityGroupForUser(new User, 601, 50),
            fn () => $sgService->createSecurityRuleForUser(new User, 601, 50, [
                'direction' => 'in',
                'protocol' => 'tcp',
                'port' => '80',
                'ip' => '0.0.0.0/0',
            ]),
            fn () => $sgService->deleteSecurityRuleForUser(new User, 601, 50, 9),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected shared default security group mutation to be rejected.');
            } catch (BusinessException $e) {
                $this->assertStringContainsString('安全组不存在或未绑定到当前主机', $e->getMessage());
            }
        }
    }

    public function test_sec_h3_sync_service_from_remote_preserves_local_suspended_state_with_reason(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = null;
        $product = null;
        $service = null;

        try {
            $user = User::query()->create([
                'email' => 'sec-h3-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
            ]);
            $product = Product::query()->create([
                'name' => 'SEC-H3 Product '.$suffix,
                'product_type' => 'vps',
                'pricing' => ['monthly' => '10.00'],
                'setup_fee' => '0.00',
                'config_options' => [],
                'purchase_requires' => [],
                'stock' => -1,
                'status' => 1,
                'auto_setup' => 0,
            ]);
            $service = Service::query()->create([
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'name' => 'Suspended Service '.$suffix,
                'domain' => 'sec-h3-'.$suffix.'.example.test',
                'billing_cycle' => 'monthly',
                'amount' => '10.00',
                'status' => ServiceStatus::SUSPENDED,
                'suspended_reason' => Service::SUSPENDED_REASON_EXPIRED,
                'provision_data' => [],
                'expires_at' => now()->subDay(),
                'auto_renew' => 0,
            ]);

            $detailService = app(ServiceDetailService::class);
            $detailService->syncServiceFromRemote($service, [
                'domainstatus' => 'Active',
                'domain' => 'sec-h3-'.$suffix.'.example.test',
            ]);

            $fresh = $service->fresh();
            $this->assertSame(ServiceStatus::SUSPENDED, (int) $fresh->status);
            $this->assertSame(Service::SUSPENDED_REASON_EXPIRED, (string) $fresh->suspended_reason);
        } finally {
            if ($service instanceof Service) {
                DB::table('service_runtime_snapshots')->where('service_id', (int) $service->id)->delete();
                DB::table('service_connection_snapshots')->where('service_id', (int) $service->id)->delete();
                DB::table('services')->where('id', (int) $service->id)->delete();
            }
            if ($product instanceof Product) {
                DB::table('products')->where('id', (int) $product->id)->delete();
            }
            if ($user instanceof User) {
                DB::table('users')->where('id', (int) $user->id)->delete();
            }
        }
    }

    public function test_sec_h4_and_sec_m7_console_action_guards_and_nat_delete_ownership(): void
    {
        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->id = 701;
        $supplier = new Supplier;
        $supplier->id = 31;

        $detailService = Mockery::mock(ServiceDetailService::class);
        $detailService->shouldReceive('findUserService')->andReturn($service);
        $detailService->shouldReceive('canManageService')->andReturn(true);
        $detailService->shouldReceive('canExecuteConsoleActions')->andReturn(false);

        $blockedTransform = Mockery::mock(ServiceTransformService::class);
        $blockedTransform->shouldReceive('canExecuteConsoleActions')->andReturn(false);

        $logs = Mockery::mock(OperationLogService::class);

        $snapshotService = new ServiceSnapshotService($logs, $detailService, $blockedTransform);
        $isoService = new ServiceIsoService($logs, $detailService, $blockedTransform);
        $natService = new ServiceNatService($logs, $detailService, $blockedTransform);
        $sgService = new ServiceSecurityGroupService($logs, $detailService, $blockedTransform, $natService);
        $areaService = new ServiceConsoleAreaService($detailService, app(ServiceConsoleAssetService::class));

        $calls = [
            fn () => $snapshotService->createSnapshotForUser(new User, 701, ['name' => 's']),
            fn () => $snapshotService->deleteSnapshotForUser(new User, 701, 1),
            fn () => $snapshotService->restoreSnapshotForUser(new User, 701, 1),
            fn () => $isoService->mountIsoForUser(new User, 701, ['iso_id' => 'iso-1']),
            fn () => $isoService->unmountIsoForUser(new User, 701),
            fn () => $isoService->setBootOrderForUser(new User, 701, ['bootorder' => 'disk']),
            fn () => $natService->createNatForwardingForUser(new User, 701, ['protocol' => 'tcp']),
            fn () => $natService->deleteNatForwardingForUser(new User, 701, 12),
            fn () => $sgService->createSecurityGroupForUser(new User, 701, ['name' => 'g']),
            fn () => $sgService->applySecurityGroupForUser(new User, 701, 1),
            fn () => $sgService->deleteSecurityGroupForUser(new User, 701, 1),
            fn () => $sgService->createSecurityRuleForUser(new User, 701, 1, ['direction' => 'in']),
            fn () => $sgService->deleteSecurityRuleForUser(new User, 701, 1, 2),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected suspended/non-executable service action to be blocked.');
            } catch (BusinessException $e) {
                $this->assertSame(42200, $e->getErrorCode());
                $this->assertSame('当前实例状态不支持该操作', $e->getMessage());
            }
        }

        // proxyModuleAction 对不可执行实例返回 null
        $this->assertNull($areaService->proxyModuleAction($service, ['func' => 'reboot']));

        // submitAreaActionForTicket 校验 canExecuteConsoleActions
        $suffix = bin2hex(random_bytes(4));
        $user = null;
        $product = null;
        $dbService = null;
        $ticket = 'test-ticket-'.$suffix;
        try {
            $user = User::query()->create([
                'email' => 'sec-h4-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
            ]);
            $product = Product::query()->create([
                'name' => 'SEC-H4 Product '.$suffix,
                'product_type' => 'vps',
                'pricing' => ['monthly' => '10.00'],
                'setup_fee' => '0.00',
                'config_options' => [],
                'purchase_requires' => [],
                'stock' => -1,
                'status' => 1,
                'auto_setup' => 0,
            ]);
            $dbService = Service::query()->create([
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'name' => 'Suspended Area Service '.$suffix,
                'domain' => 'area-'.$suffix.'.example.test',
                'billing_cycle' => 'monthly',
                'amount' => '10.00',
                'status' => ServiceStatus::SUSPENDED,
                'suspended_reason' => '欠费暂停',
                'provision_data' => [],
                'expires_at' => now()->subDay(),
                'auto_renew' => 0,
            ]);
            Cache::put('service_console:area_ticket:'.$ticket, [
                'user_id' => (int) $user->id,
                'service_id' => (int) $dbService->id,
            ], now()->addMinute());

            try {
                $areaService->submitAreaActionForTicket($ticket, (int) $dbService->id, ['func' => 'reboot']);
                $this->fail('Expected submitAreaActionForTicket to reject suspended service.');
            } catch (BusinessException $e) {
                $this->assertSame('当前实例状态不支持该操作', $e->getMessage());
            }
        } finally {
            Cache::forget('service_console:area_ticket:'.$ticket);
            if ($dbService instanceof Service) {
                DB::table('services')->where('id', (int) $dbService->id)->delete();
            }
            if ($product instanceof Product) {
                DB::table('products')->where('id', (int) $product->id)->delete();
            }
            if ($user instanceof User) {
                DB::table('users')->where('id', (int) $user->id)->delete();
            }
        }

        // SEC-M7: ServiceNatService::deleteNatForwardingForUser 校验 forwardingId 属于当前实例列表
        $natRuntime = new class
        {
            public int $deleteCalls = 0;

            public function deleteNatRule(Supplier $supplier, int $hostId, int $ruleId, ?string $jwt = null): array
            {
                $this->deleteCalls++;

                return ['status' => 200, 'msg' => 'ok'];
            }
        };

        $allowTransform = Mockery::mock(ServiceTransformService::class);
        $allowTransform->shouldReceive('canExecuteConsoleActions')->andReturn(true);

        $natServiceWithContext = new class($logs, $detailService, $allowTransform, $natRuntime, $supplier) extends ServiceNatService
        {
            public function __construct(
                OperationLogService $operationLogService,
                ServiceDetailService $detailService,
                ServiceTransformService $transformService,
                private readonly object $fakeRuntime,
                private readonly Supplier $fakeSupplier,
            ) {
                parent::__construct($operationLogService, $detailService, $transformService);
            }

            public function resolveNatAclContext(Service $service, bool $fresh = false): array
            {
                return [
                    $this->fakeRuntime,
                    $this->fakeSupplier,
                    88,
                    'jwt',
                    [
                        'mode' => 'native',
                        'list' => [
                            ['id' => 11, 'name' => 'owned-rule'],
                        ],
                    ],
                ];
            }
        };

        try {
            $natServiceWithContext->deleteNatForwardingForUser(new User, 701, 999);
            $this->fail('Expected unowned NAT forwarding deletion to be rejected.');
        } catch (BusinessException $e) {
            $this->assertSame(40400, $e->getErrorCode());
        }
        $this->assertSame(0, $natRuntime->deleteCalls);
    }

    public function test_sec_h5_provision_service_rejects_unpaid_invoices_and_orders(): void
    {
        $provisionService = app(ProvisionService::class);

        foreach ([
            InvoiceStatus::UNPAID,
            InvoiceStatus::OVERDUE,
            InvoiceStatus::CANCELLED,
            InvoiceStatus::REFUNDED,
        ] as $status) {
            $invoice = new Invoice;
            $invoice->id = 100 + $status;
            $invoice->invoice_no = 'INV-TEST-'.$status;
            $invoice->status = $status;

            try {
                $provisionService->processPaidInvoice($invoice);
                $this->fail("Expected invoice status {$status} to be rejected.");
            } catch (BusinessException $e) {
                $this->assertSame(42200, $e->getErrorCode());
            }
        }

        $product = new Product;
        $product->id = 1;

        foreach ([
            OrderStatus::PENDING,
            OrderStatus::CANCELLED,
            OrderStatus::REFUNDED,
        ] as $status) {
            $order = new Order;
            $order->exists = true;
            $order->id = 200 + $status;
            $order->order_no = 'ORD-TEST-'.$status;
            $order->type = 'new';
            $order->status = $status;
            $order->setRelation('product', $product);

            try {
                $provisionService->processPaidOrder($order);
                $this->fail("Expected order status {$status} to be rejected.");
            } catch (BusinessException $e) {
                $this->assertSame(42200, $e->getErrorCode());
            }
        }
    }

    public function test_bug_h3_provision_rest_cart_branch_refreshes_and_reuses_host_inside_lock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = null;
        $supplier = null;
        $product = null;
        $service = null;
        $order = null;

        try {
            $user = User::query()->create([
                'email' => 'bug-h3-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
            ]);
            $supplier = Supplier::query()->create([
                'name' => 'Cart Lock Supplier '.$suffix,
                'code' => 'cart-lock-'.$suffix,
                'interface_type' => 'hosting_panel_api',
                'api_url' => 'https://cart-lock-'.$suffix.'.example.test',
                'api_username' => 'demo',
                'api_key' => 'secret',
                'status' => 1,
            ]);
            $product = Product::query()->create([
                'name' => 'Cart Lock Product '.$suffix,
                'product_type' => 'vps',
                'pricing' => ['monthly' => '10.00'],
                'setup_fee' => '0.00',
                'config_options' => [],
                'purchase_requires' => [],
                'stock' => -1,
                'status' => 1,
                'auto_setup' => 1,
                'supplier_id' => (int) $supplier->id,
                'supplier_product_id' => 999,
            ]);
            $service = Service::query()->create([
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'name' => 'Cart Lock Service '.$suffix,
                'domain' => 'lock-'.$suffix.'.example.test',
                'billing_cycle' => 'monthly',
                'amount' => '10.00',
                'status' => ServiceStatus::PENDING,
                'provision_data' => [],
                'auto_renew' => 0,
            ]);
            $order = Order::query()->create([
                'order_no' => 'LOCK'.strtoupper($suffix),
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'product_spec_snapshot' => '锁测试',
                'product_type_snapshot' => 'vps',
                'service_id' => (int) $service->id,
                'type' => 'new',
                'amount' => '10.00',
                'discount' => '0.00',
                'paid_amount' => '10.00',
                'billing_cycle' => 'monthly',
                'config_snapshot' => [],
                'config_pricing_snapshot' => [],
                'coupon_snapshot' => [],
                'status' => OrderStatus::PAID,
                'paid_at' => now(),
            ]);

            // 模拟并发：内存中的 $service / $order 仍是旧快照（无 upstream_host_id），
            // 而 DB 中已被另一并发进程写入 upstream_host_id=7777 并置为 COMPLETED。
            $staleService = Service::query()->find((int) $service->id);
            $staleOrder = Order::query()->with(['product.supplier', 'user'])->find((int) $order->id);
            $staleOrder->setRelation('service', $staleService);

            DB::table('services')->where('id', (int) $service->id)->update([
                'status' => ServiceStatus::ACTIVE,
                'provision_data' => json_encode(['upstream_host_id' => 7777, 'requested_host' => 'lock-host']),
            ]);
            DB::table('orders')->where('id', (int) $order->id)->update([
                'status' => OrderStatus::COMPLETED,
            ]);

            $fakeProvisioning = new class implements ProvidesProvisioning
            {
                public int $cartClearCalls = 0;

                public int $checkoutCalls = 0;

                public int $hostGetCalls = 0;

                public function login(Supplier $supplier): string
                {
                    return 'jwt-lock';
                }

                public function request(Supplier $supplier, string $method, string $path, array $payload = [], ?string $jwt = null, array $headers = []): array
                {
                    if ($path === '/v1/cart/clear') {
                        $this->cartClearCalls++;
                    }

                    return ['status' => 200];
                }

                public function get(Supplier $supplier, string $path, ?string $jwt = null, array $query = [], array $headers = []): array
                {
                    if ($path === '/v1/hosts/7777') {
                        $this->hostGetCalls++;

                        return ['status' => 200, 'data' => ['host' => ['domainstatus' => 'Active', 'domain' => 'lock-host']]];
                    }

                    return ['status' => 404];
                }

                public function post(Supplier $supplier, string $path, array $payload = [], ?string $jwt = null, array $headers = []): array
                {
                    if ($path === '/v1/cart/checkout') {
                        $this->checkoutCalls++;
                    }

                    return ['status' => 200];
                }
            };

            $fakeDriver = new class($fakeProvisioning) implements UpstreamDriver
            {
                public function __construct(private readonly ProvidesProvisioning $prov) {}

                public function key(): string
                {
                    return 'hosting_panel_api';
                }

                public function label(): string
                {
                    return 'Fake Hosting Panel';
                }

                public function capabilities(): array
                {
                    return [ProvidesProvisioning::class];
                }

                public function supports(string $capability): bool
                {
                    return $capability === ProvidesProvisioning::class;
                }

                public function resolve(string $capability): ?object
                {
                    return $capability === ProvidesProvisioning::class ? $this->prov : null;
                }
            };

            $bindingResolver = Mockery::mock(PluginBindingResolver::class);
            $bindingResolver->shouldReceive('supplierForProduct')->andReturn($supplier);
            $bindingResolver->shouldReceive('supplierWithRuntimeCredentials')->andReturnUsing(static fn (Supplier $s): Supplier => $s);
            $bindingResolver->shouldReceive('providerKeyForProduct')->andReturn('hosting_panel_api');
            $bindingResolver->shouldReceive('providerKeyForSupplier')->andReturn('hosting_panel_api');
            $bindingResolver->shouldReceive('upstreamServiceIdForService')->andReturn(null);
            $bindingResolver->shouldReceive('serviceProvisionProjection')->andReturn([]);
            $bindingResolver->shouldReceive('sanitizeServiceProvisionData')->andReturnUsing(static fn (array $data): array => $data);

            $resolver = new ProviderResolver(new ProviderRegistry([$fakeDriver]), $bindingResolver);

            $realProvisionService = new ProvisionService($resolver, new SettingService, $bindingResolver);
            $realMethod = new ReflectionMethod($realProvisionService, 'provisionViaUpstream');
            $realMethod->setAccessible(true);

            $result = $realMethod->invoke($realProvisionService, $staleOrder, $staleService);

            $this->assertSame(7777, $result['upstream_host_id']);
            $this->assertSame(1, $fakeProvisioning->hostGetCalls);
            $this->assertSame(0, $fakeProvisioning->cartClearCalls);
            $this->assertSame(0, $fakeProvisioning->checkoutCalls);
        } finally {
            if ($order instanceof Order) {
                DB::table('orders')->where('id', (int) $order->id)->delete();
            }
            if ($service instanceof Service) {
                DB::table('services')->where('id', (int) $service->id)->delete();
            }
            if ($product instanceof Product) {
                DB::table('products')->where('id', (int) $product->id)->delete();
            }
            if ($supplier instanceof Supplier) {
                DB::table('suppliers')->where('id', (int) $supplier->id)->delete();
            }
            if ($user instanceof User) {
                DB::table('users')->where('id', (int) $user->id)->delete();
            }
        }
    }

    public function test_upgrade_and_traffic_package_quote_validation_lock_refresh_and_error_rethrow(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = null;
        $supplier = null;
        $product = null;
        $service = null;
        $upgradeOrder = null;
        $trafficOrder = null;
        $trafficServiceFixture = null;

        try {
            $user = User::query()->create([
                'email' => 'upg-audit-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
            ]);
            $supplier = Supplier::query()->create([
                'name' => 'Upg Audit Supplier '.$suffix,
                'code' => 'upg-audit-'.$suffix,
                'interface_type' => 'zjmf_finance_api',
                'api_url' => 'https://upg-audit-'.$suffix.'.example.test',
                'api_username' => 'demo',
                'api_key' => 'secret',
                'status' => 1,
            ]);
            $product = Product::query()->create([
                'name' => 'Upg Audit Product '.$suffix,
                'product_type' => 'vps',
                'pricing' => ['monthly' => '10.00'],
                'setup_fee' => '0.00',
                'config_options' => [],
                'purchase_requires' => [],
                'stock' => -1,
                'status' => 1,
                'auto_setup' => 0,
                'supplier_id' => (int) $supplier->id,
            ]);
            $service = Service::query()->create([
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'name' => 'Upg Audit Service '.$suffix,
                'domain' => 'upg-'.$suffix.'.example.test',
                'billing_cycle' => 'monthly',
                'amount' => '10.00',
                'status' => ServiceStatus::ACTIVE,
                'provision_data' => [],
                'expires_at' => now()->addMonth(),
                'auto_renew' => 0,
            ]);

            // 1) SEC-M5: quote 缺少或非数值 amount_total 时必须抛 BusinessException，禁止 0 元下单
            $badQuoteCatalog = new class
            {
                public function previewHostUpgrade(Supplier $supplier, int $hostId, int $productId, string $cycle, ?string $jwt = null): array
                {
                    return ['status' => 200, 'data' => ['name' => 'Higher Plan']];
                }
            };
            $quoteDetailService = Mockery::mock(ServiceDetailService::class);
            $quoteDetailService->shouldReceive('findUserService')->andReturn($service->load('product.supplier'));
            $quoteDetailService->shouldReceive('resolveUpstreamContext')->andReturn([$badQuoteCatalog, $supplier, 88, 'jwt']);
            $quoteDetailService->shouldReceive('assertSuccess');
            $quoteDetailService->shouldReceive('extractPayload')->andReturn(['name' => 'Higher Plan']);

            $upgradeService = new ServiceUpgradeService(
                $quoteDetailService,
                app(InvoiceService::class),
                Mockery::mock(OperationLogService::class),
            );

            try {
                $upgradeService->createInvoiceForUser($user, (int) $service->id, [
                    'product_id' => 200,
                    'billing_cycle' => 'monthly',
                ]);
                $this->fail('Expected missing amount_total to throw BusinessException.');
            } catch (BusinessException $e) {
                $this->assertSame(42200, $e->getErrorCode());
            }

            // 2) BUG-H3: ServiceUpgradeService 锁内 refresh 看到 DB 已 COMPLETED 时跳过上游执行
            $upgradeOrder = Order::query()->create([
                'order_no' => 'UPGA'.strtoupper($suffix),
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'product_spec_snapshot' => '升级测试',
                'product_type_snapshot' => 'vps',
                'service_id' => (int) $service->id,
                'type' => OrderType::UPGRADE,
                'amount' => '20.00',
                'discount' => '0.00',
                'paid_amount' => '20.00',
                'billing_cycle' => 'monthly',
                'config_snapshot' => [],
                'config_pricing_snapshot' => ['meta' => ['kind' => 'host_upgrade', 'product_id' => 200, 'billing_cycle' => 'monthly']],
                'coupon_snapshot' => [],
                'status' => OrderStatus::PAID,
                'paid_at' => now(),
            ]);
            $staleUpgradeOrder = Order::query()->find((int) $upgradeOrder->id);
            DB::table('orders')->where('id', (int) $upgradeOrder->id)->update(['status' => OrderStatus::COMPLETED]);

            $neverCalledDetail = Mockery::mock(ServiceDetailService::class);
            $neverCalledDetail->shouldNotReceive('resolveUpstreamContext');
            $idempotentUpgradeService = new ServiceUpgradeService(
                $neverCalledDetail,
                app(InvoiceService::class),
                Mockery::mock(OperationLogService::class),
            );
            $res = $idempotentUpgradeService->processPaidUpgradeOrder($staleUpgradeOrder);
            $this->assertInstanceOf(Service::class, $res);

            // 3) BUG-H6: ServiceUpgradeService 上游失败时记录 PROCESSING + upgrade_error 并重新抛异常
            DB::table('orders')->where('id', (int) $upgradeOrder->id)->update(['status' => OrderStatus::PAID]);
            $failingUpgradeDetail = Mockery::mock(ServiceDetailService::class);
            $failingUpgradeDetail->shouldReceive('resolveUpstreamContext')->andReturn([
                new class
                {
                    public function purchaseHostUpgrade(Supplier $s, int $h, int $p, string $c, string $promo, ?string $jwt = null): array
                    {
                        throw new BusinessException('上游升级失败模拟');
                    }
                },
                $supplier,
                88,
                'jwt',
            ]);
            $failingUpgradeService = new ServiceUpgradeService(
                $failingUpgradeDetail,
                app(InvoiceService::class),
                Mockery::mock(OperationLogService::class),
            );

            try {
                $failingUpgradeService->processPaidUpgradeOrder($upgradeOrder->fresh());
                $this->fail('Expected ServiceUpgradeService to rethrow on upstream failure.');
            } catch (BusinessException $e) {
                $this->assertSame('上游升级失败模拟', $e->getMessage());
            }
            $this->assertSame(OrderStatus::PROCESSING, (int) $upgradeOrder->fresh()->status);
            $this->assertSame('上游升级失败模拟', (string) data_get($service->fresh()->provision_data ?? [], 'upgrade_error', ''));

            // 4) BUG-H3 + BUG-H6: ServiceTrafficPackageService 锁内 refresh 幂等 + 上游失败重抛异常
            $trafficServiceFixture = $service->replicate()->forceFill([
                'domain' => 'traffic-audit-'.$suffix.'.example.test',
                'provision_data' => [],
            ]);
            $trafficServiceFixture->save();
            $trafficOrder = Order::query()->create([
                'order_no' => 'TRFA'.strtoupper($suffix),
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'product_spec_snapshot' => '流量包测试',
                'product_type_snapshot' => 'vps',
                'service_id' => (int) $trafficServiceFixture->id,
                'type' => OrderType::UPGRADE,
                'amount' => '15.00',
                'discount' => '0.00',
                'paid_amount' => '15.00',
                'billing_cycle' => 'one_time',
                'config_snapshot' => [],
                'config_pricing_snapshot' => [
                    'meta' => [
                        'kind' => 'traffic_package',
                        'mode' => 'upgradeconfig',
                        'configoption' => ['100' => 200],
                    ],
                ],
                'coupon_snapshot' => [],
                'status' => OrderStatus::PAID,
                'paid_at' => now(),
            ]);

            $staleTrafficOrder = Order::query()->find((int) $trafficOrder->id);
            DB::table('orders')->where('id', (int) $trafficOrder->id)->update(['status' => OrderStatus::COMPLETED]);

            $neverTrafficDetail = Mockery::mock(ServiceDetailService::class);
            $neverTrafficDetail->shouldNotReceive('resolveUpstreamContext');
            $trafficService = new ServiceTrafficPackageService(
                $neverTrafficDetail,
                app(InvoiceService::class),
                Mockery::mock(OperationLogService::class),
                new SettingService,
                new ProviderResolver(new ProviderRegistry([])),
            );
            $this->assertInstanceOf(Service::class, $trafficService->processPaidTrafficPackageOrder($staleTrafficOrder));

            DB::table('orders')->where('id', (int) $trafficOrder->id)->update(['status' => OrderStatus::PAID]);
            $failingTrafficDetail = Mockery::mock(ServiceDetailService::class);
            $failingTrafficDetail->shouldReceive('resolveUpstreamContext')->andReturn([
                new class
                {
                    public function purchaseTrafficPackage(Supplier $s, int $h, string $m, array $opt, int $fid, string $root, ?string $jwt = null): array
                    {
                        throw new BusinessException('上游流量包失败模拟');
                    }
                },
                $supplier,
                88,
                'jwt',
            ]);
            $failingTrafficDetail->shouldReceive('resolveSupplierRootUrl')->andReturn('https://upg-audit.example.test');
            $failingTrafficService = new ServiceTrafficPackageService(
                $failingTrafficDetail,
                app(InvoiceService::class),
                Mockery::mock(OperationLogService::class),
                new SettingService,
                new ProviderResolver(new ProviderRegistry([])),
            );

            try {
                $failingTrafficService->processPaidTrafficPackageOrder($trafficOrder->fresh());
                $this->fail('Expected ServiceTrafficPackageService to rethrow on upstream failure.');
            } catch (BusinessException $e) {
                $this->assertSame('上游流量包失败模拟', $e->getMessage());
            }
            $this->assertSame(OrderStatus::PROCESSING, (int) $trafficOrder->fresh()->status);
            $this->assertSame('上游流量包失败模拟', (string) data_get($trafficServiceFixture->fresh()->provision_data ?? [], 'upgrade_error', ''));
        } finally {
            if ($upgradeOrder instanceof Order) {
                DB::table('orders')->where('id', (int) $upgradeOrder->id)->delete();
            }
            if ($trafficOrder instanceof Order) {
                DB::table('orders')->where('id', (int) $trafficOrder->id)->delete();
            }
            foreach ([$service, $trafficServiceFixture] as $fixture) {
                if ($fixture instanceof Service) {
                    DB::table('service_provision_attempts')->where('service_id', (int) $fixture->id)->delete();
                    DB::table('service_runtime_snapshots')->where('service_id', (int) $fixture->id)->delete();
                    DB::table('services')->where('id', (int) $fixture->id)->delete();
                }
            }
            if ($product instanceof Product) {
                DB::table('products')->where('id', (int) $product->id)->delete();
            }
            if ($supplier instanceof Supplier) {
                DB::table('suppliers')->where('id', (int) $supplier->id)->delete();
            }
            if ($user instanceof User) {
                DB::table('users')->where('id', (int) $user->id)->delete();
            }
        }
    }

    public function test_sec_h6_log_archive_paths_cannot_be_overridden_via_web_or_db(): void
    {
        $originalRows = DB::table('settings')->where('group_key', 'log_archive')->pluck('item_value', 'item_key')->all();
        $originalBinary = config('log_archive.pt_archiver_binary');
        $originalDefaults = config('log_archive.pt_archiver_defaults_file');

        try {
            $settingService = app(SettingService::class);

            // 1) 后台保存禁止覆盖 pt_archiver_binary / pt_archiver_defaults_file
            foreach ([
                ['pt_archiver_binary' => '/bin/sh'],
                ['pt_archiver_defaults_file' => '/etc/passwd'],
            ] as $payload) {
                try {
                    $settingService->saveGroupSettings('log_archive', $payload);
                    $this->fail('Expected server-only log_archive path setting to be rejected.');
                } catch (BusinessException $e) {
                    $this->assertSame(42200, $e->getErrorCode());
                }
            }

            // 2) 即使 DB 被直接篡改，SettingService 与 LogArchiveService 仍只读服务端 config
            Setting::setValues('log_archive', [
                'pt_archiver_binary' => '/bin/sh',
                'pt_archiver_defaults_file' => '/etc/passwd',
            ]);
            config()->set([
                'log_archive.pt_archiver_binary' => '/usr/bin/pt-archiver',
                'log_archive.pt_archiver_defaults_file' => '/etc/turaidc/pt-archiver.cnf',
            ]);

            $cfg = $settingService->getLogArchiveConfig();
            $this->assertSame('/usr/bin/pt-archiver', $cfg['pt_archiver_binary']);
            $this->assertSame('/etc/turaidc/pt-archiver.cnf', $cfg['pt_archiver_defaults_file']);

            $logArchiveService = app(LogArchiveService::class);
            $resolveMethod = new ReflectionMethod($logArchiveService, 'resolveSettings');
            $resolveMethod->setAccessible(true);

            $resolved = $resolveMethod->invoke($logArchiveService, [
                'pt_archiver_binary' => '/bin/sh',
                'pt_archiver_defaults_file' => '/etc/passwd',
            ]);
            $this->assertSame('/usr/bin/pt-archiver', $resolved['binary']);
            $this->assertSame('/etc/turaidc/pt-archiver.cnf', $resolved['defaults_file']);

            // 3) 非白名单路径在服务端 config 里也被拒绝
            config()->set('log_archive.pt_archiver_binary', '/bin/sh');
            try {
                $resolveMethod->invoke($logArchiveService, []);
                $this->fail('Expected non-allowlisted binary to throw InvalidArgumentException.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('allowlist', $e->getMessage());
            }

            config()->set([
                'log_archive.pt_archiver_binary' => '/usr/bin/pt-archiver',
                'log_archive.pt_archiver_defaults_file' => '/etc/passwd',
            ]);
            try {
                $resolveMethod->invoke($logArchiveService, []);
                $this->fail('Expected disallowed defaults_file path to throw InvalidArgumentException.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('path policy', $e->getMessage());
            }
        } finally {
            config()->set([
                'log_archive.pt_archiver_binary' => $originalBinary,
                'log_archive.pt_archiver_defaults_file' => $originalDefaults,
            ]);
            DB::table('settings')->where('group_key', 'log_archive')->delete();
            if ($originalRows !== []) {
                DB::table('settings')->insert(array_map(
                    static fn (mixed $v, string $k): array => ['group_key' => 'log_archive', 'item_key' => $k, 'item_value' => $v],
                    $originalRows,
                    array_keys($originalRows),
                ));
            }
            Setting::forgetCachedGroup('log_archive');
        }
    }

    public function test_bug_m1_auto_renew_does_not_leak_automation_log_when_lock_is_held(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = null;
        $product = null;
        $service = null;
        $lock = null;

        try {
            $user = User::query()->create([
                'email' => 'bug-m1-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
                'balance' => '100.00',
            ]);
            $product = Product::query()->create([
                'name' => 'Bug-M1 Product '.$suffix,
                'product_type' => 'vps',
                'pricing' => ['monthly' => '10.00'],
                'setup_fee' => '0.00',
                'config_options' => [],
                'purchase_requires' => [],
                'stock' => -1,
                'status' => 1,
                'auto_setup' => 0,
            ]);
            $expiresAt = now()->addDay();
            $service = Service::query()->create([
                'user_id' => (int) $user->id,
                'product_id' => (int) $product->id,
                'name' => 'Bug-M1 Service '.$suffix,
                'domain' => 'bug-m1-'.$suffix.'.example.test',
                'billing_cycle' => 'monthly',
                'amount' => '10.00',
                'status' => ServiceStatus::ACTIVE,
                'provision_data' => [],
                'expires_at' => $expiresAt,
                'auto_renew' => 1,
            ]);

            $aheadDays = (int) config('idc.auto_renew_days_before', 3);
            $ruleKey = 'expiry:'.$expiresAt->format('Y-m-d').':auto_renew:'.$aheadDays;

            // 先占住锁模拟并发抢锁失败
            $lock = Cache::lock("lock:auto-renew:service:{$service->id}", 30);
            $this->assertTrue($lock->get());

            $renewService = Mockery::mock(ServiceRenewService::class);
            $paymentService = Mockery::mock(PaymentService::class);
            $autoRenewService = new AutoRenewService($renewService, $paymentService);

            $summary = $autoRenewService->handle();
            $this->assertGreaterThanOrEqual(1, $summary['skipped']);

            // 抢锁失败绝不能留下未执行的 AutomationLog 占位记录
            $this->assertDatabaseMissing('automation_logs', [
                'task_key' => 'auto_renew',
                'action' => 'charge',
                'object_type' => 'service',
                'object_id' => (int) $service->id,
                'rule_key' => $ruleKey,
            ]);
        } finally {
            $lock?->release();
            if ($service instanceof Service) {
                AutomationLog::query()
                    ->where('task_key', 'auto_renew')
                    ->where('object_id', (int) $service->id)
                    ->delete();
                DB::table('services')->where('id', (int) $service->id)->delete();
            }
            if ($product instanceof Product) {
                DB::table('products')->where('id', (int) $product->id)->delete();
            }
            if ($user instanceof User) {
                DB::table('users')->where('id', (int) $user->id)->delete();
            }
        }
    }

    public function test_bug_m2_recover_stuck_fulfillments_excludes_json_false_in_sql(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = null;
        $falseInvoice = null;
        $trueInvoice = null;

        try {
            $user = User::query()->create([
                'email' => 'bug-m2-'.$suffix.'@example.com',
                'password' => 'Temp@123456',
                'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
                'status' => 1,
            ]);
            $falseInvoice = Invoice::query()->create([
                'invoice_no' => 'INVF'.strtoupper($suffix),
                'user_id' => (int) $user->id,
                'type' => OrderType::RENEW,
                'amount' => '10.00',
                'paid_amount' => '10.00',
                'status' => InvoiceStatus::PAID,
                'paid_at' => now()->subMinutes(2),
                'config_snapshot' => ['fulfillment_pending' => false],
            ]);
            $trueInvoice = Invoice::query()->create([
                'invoice_no' => 'INVT'.strtoupper($suffix),
                'user_id' => (int) $user->id,
                'type' => OrderType::RENEW,
                'amount' => '10.00',
                'paid_amount' => '10.00',
                'status' => InvoiceStatus::PAID,
                'paid_at' => now()->subMinutes(2),
                'config_snapshot' => ['fulfillment_pending' => true],
            ]);

            $processedIds = [];
            $renewService = Mockery::mock(ServiceRenewService::class);
            $renewService->shouldReceive('processPaidRenewInvoice')
                ->andReturnUsing(function (Invoice $inv) use (&$processedIds) {
                    $processedIds[] = (int) $inv->id;

                    return null;
                });
            $renewService->shouldReceive('isRenewInvoiceFulfilled')->andReturn(false);

            $this->app->instance(ServiceRenewService::class, $renewService);
            $this->app->forgetInstance(PaymentService::class);

            app(PaymentService::class)->recoverPaidInvoiceFulfillments();

            $this->assertContains((int) $trueInvoice->id, $processedIds);
            $this->assertNotContains((int) $falseInvoice->id, $processedIds);
        } finally {
            if ($falseInvoice instanceof Invoice) {
                DB::table('invoices')->where('id', (int) $falseInvoice->id)->delete();
            }
            if ($trueInvoice instanceof Invoice) {
                DB::table('invoices')->where('id', (int) $trueInvoice->id)->delete();
            }
            if ($user instanceof User) {
                DB::table('users')->where('id', (int) $user->id)->delete();
            }
        }
    }

    public function test_sec_m8_seo_render_escapes_head_urls_fixes_notice_type_and_keeps_website_json_ld(): void
    {
        $noticeArticle = new ContentArticle;
        $noticeArticle->id = 42;
        $noticeArticle->title = '平台维护公告';
        $noticeArticle->summary = '维护摘要';
        $noticeArticle->content = '正文内容';

        $articleService = Mockery::mock(ContentArticleService::class);
        $articleService->shouldReceive('publishedDetail')
            ->once()
            ->with(ContentArticle::TYPE_NOTICE, 42)
            ->andReturn($noticeArticle);

        $seoService = new SeoRenderService(
            Mockery::mock(SiteHomeService::class),
            $articleService,
            Mockery::mock(SiteProductReadService::class),
        );

        // 1) articleDetailPage 对 notices 必须返回 notice_detail
        $detailMethod = new ReflectionMethod($seoService, 'articleDetailPage');
        $detailMethod->setAccessible(true);
        $noticePage = $detailMethod->invoke($seoService, 'notices', ContentArticle::TYPE_NOTICE, 42);
        $this->assertSame('notice_detail', $noticePage['type']);

        // 2) structuredData 必须同时包含 Organization 和 WebSite（无论是否有 logoUrl）
        $structuredMethod = new ReflectionMethod($seoService, 'structuredData');
        $structuredMethod->setAccessible(true);
        $blocks = $structuredMethod->invoke($seoService, $noticePage, [], 'TuraIDC', 'https://example.com', 'https://example.com/notices/42', '');
        $types = array_column($blocks, '@type');
        $this->assertContains('Organization', $types);
        $this->assertContains('WebSite', $types);
        $this->assertContains('Article', $types);

        // 3) absoluteAssetUrl 拒绝危险 scheme（javascript:/data://）
        $assetMethod = new ReflectionMethod($seoService, 'absoluteAssetUrl');
        $assetMethod->setAccessible(true);
        $this->assertSame('', $assetMethod->invoke($seoService, 'https://example.com', 'javascript:alert(1)'));
        $this->assertSame('', $assetMethod->invoke($seoService, 'https://example.com', 'data:text/html,<script>'));
        $this->assertSame('', $assetMethod->invoke($seoService, 'https://example.com', '//evil.example/a.png'));
        $this->assertSame('https://example.com/logo.png', $assetMethod->invoke($seoService, 'https://example.com', '/logo.png'));

        // 4) renderHead 对 canonical 与 logoUrl 进行 HTML 属性转义，阻断属性逃逸
        $originalLogo = DB::table('settings')->where('group_key', 'basic')->where('item_key', 'site_logo')->value('item_value');
        $originalSiteUrl = config('idc.seo.site_url');
        try {
            config()->set('idc.seo.site_url', 'https://example.com');
            Setting::setValue('basic', 'site_logo', 'https://cdn.example.com/a.png" onmouseover="alert(1)');

            $headMethod = new ReflectionMethod($seoService, 'renderHead');
            $headMethod->setAccessible(true);
            $headHtml = $headMethod->invoke($seoService, [
                'type' => 'about',
                'title' => '关于我们',
                'description' => 'desc',
                'keywords' => 'kw',
                'canonical' => '/about" onclick="x()',
                'robots' => '',
            ]);

            $this->assertStringNotContainsString('" onmouseover="alert(1)', $headHtml);
            $this->assertStringNotContainsString('" onclick="x()', $headHtml);
            $this->assertStringContainsString('&quot; onmouseover=&quot;alert(1)', $headHtml);
            $this->assertStringContainsString('&quot; onclick=&quot;x()', $headHtml);
        } finally {
            config()->set('idc.seo.site_url', $originalSiteUrl);
            if ($originalLogo === null) {
                DB::table('settings')->where('group_key', 'basic')->where('item_key', 'site_logo')->delete();
            } else {
                Setting::setValue('basic', 'site_logo', (string) $originalLogo);
            }
            Setting::forgetCachedGroup('basic');
        }
    }

    public function test_bug_m5_sync_upstreams_decrypt_des_key_roundtrips_binary_des_cbc(): void
    {
        $key = substr(md5('shundai'), 0, 8);
        $hexKey = bin2hex($key);
        $plainKey = 'zjmf_api_secret_key_2026!@#';

        $encResult = Process::input($plainKey)->run([
            'openssl',
            'enc',
            '-e',
            '-des-cbc',
            '-provider',
            'legacy',
            '-provider',
            'default',
            '-K',
            $hexKey,
            '-iv',
            $hexKey,
        ]);
        $this->assertTrue($encResult->successful(), 'openssl DES-CBC encryption failed: '.$encResult->errorOutput());

        $encryptedBase64 = base64_encode($encResult->output());

        $command = new SyncUpstreamsCommand;
        $method = new ReflectionMethod($command, 'decryptDesKey');
        $method->setAccessible(true);

        $this->assertSame($plainKey, $method->invoke($command, $encryptedBase64));
        $this->assertNull($method->invoke($command, 'not-valid-base64!!!'));
        $this->assertNull($method->invoke($command, base64_encode('short')));
    }
}
