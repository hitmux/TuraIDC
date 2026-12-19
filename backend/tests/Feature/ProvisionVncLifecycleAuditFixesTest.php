<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Jobs\SendServiceDeliveryEmailJob;
use App\Models\AdminUser;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\User;
use App\Services\Automation\Heartbeat\QueueDrainService;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceDeliveryNotification;
use App\Services\System\NotificationService;
use App\Services\System\NotificationTemplateService;
use App\Services\System\OperationLogService;
use App\Services\Ticket\TicketDeliveryService;
use App\Services\Upstream\Contracts\ProvidesTicketDelivery;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use ReflectionMethod;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProvisionVncLifecycleAuditFixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_clear_uncertainty_archives_submit_marker_when_host_id_missing_and_blocks_when_bound(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'uncertain-unlock-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'Unlock Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '10.00'],
            'status' => 1,
        ]);
        $serviceWithoutHost = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Unlock Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::PENDING,
            'provision_data' => [
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'upstream_invoice_id' => 98765,
                'upstream_provision_uncertain_at' => '2026-12-01 10:00:00',
                'upstream_provision_submit' => ['id' => 'sub-1', 'order_id' => 111],
                'provision_error' => '超时',
            ],
        ]);

        $cleared = app(ProvisionService::class)->clearUpstreamProvisionUncertainty($serviceWithoutHost, '人工核对无单');
        $clearedData = (array) $cleared->provision_data;
        $this->assertArrayNotHasKey('upstream_provision_submit', $clearedData);
        $this->assertArrayNotHasKey('upstream_provision_uncertain_at', $clearedData);
        $this->assertArrayNotHasKey('upstream_invoice_id', $clearedData);
        $this->assertArrayNotHasKey('provision_error', $clearedData);
        $this->assertNotEmpty($clearedData['upstream_provision_submit_history'] ?? []);

        $serviceWithHost = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Locked Host Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::PENDING,
            'provision_data' => [
                'upstream_host_id' => 889900,
                'upstream_provision_submit' => ['id' => 'sub-2'],
            ],
        ]);

        $this->expectException(ProvisionRetryNotAllowedException::class);
        app(ProvisionService::class)->clearUpstreamProvisionUncertainty($serviceWithHost, '不可强清');
    }

    public function test_delivery_email_job_fails_into_failed_jobs_instead_of_washing_white_on_retry(): void
    {
        config(['queue.default' => 'database']);
        $probeQueue = 'notification-delivery-fix-'.bin2hex(random_bytes(3));
        DB::table('jobs')->where('queue', $probeQueue)->delete();
        DB::table('failed_jobs')->where('queue', $probeQueue)->delete();

        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'nickname' => '交付防洗白',
            'email' => "delivery-whitewash-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => '交付商品 '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'status' => 1,
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '交付服务 '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
        ]);
        $invoice = Invoice::query()->create([
            'invoice_no' => 'DLVFIX'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'service_id' => (int) $service->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'amount' => '10.00',
            'paid_amount' => '10.00',
            'status' => InvoiceStatus::PAID,
            'config_snapshot' => [
                ServiceDeliveryNotification::SNAPSHOT_KEY => [
                    'event' => 'activation',
                    'service_id' => (int) $service->id,
                    'expires_at' => '2027-01-01 00:00:00',
                    'status' => 'pending',
                ],
            ],
        ]);

        $mailer = Mockery::mock(NotificationService::class);
        $mailer->shouldReceive('isEmailEnabled')->once()->andReturnTrue();
        $mailer->shouldReceive('sendTemplateEmail')->once()->andThrow(
            MailDeliveryException::transient('SMTP 断连', MailDeliveryClassifier::REASON_TRANSPORT_ERROR)
        );
        app()->instance(ServiceDeliveryNotification::class, new ServiceDeliveryNotification($mailer));

        $tpl = Mockery::mock(NotificationTemplateService::class);
        $tpl->shouldReceive('isEnabled')->andReturnTrue();
        app()->instance(NotificationTemplateService::class, $tpl);

        SendServiceDeliveryEmailJob::dispatch((int) $invoice->id)->onQueue($probeQueue);

        // 第 1 次：标为 uncertain 并重投进 jobs
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
            '--sleep' => 0,
            '--queue' => $probeQueue,
        ])->run();

        // 跳过重试退避窗口，让第 2 次 worker 立即消费同一任务
        DB::table('jobs')
            ->where('queue', $probeQueue)
            ->update(['available_at' => now()->subSecond()->timestamp]);

        // 第 2 次：不能因幂等跳过而洗白成功，必须调 fail() 落入 failed_jobs
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 3,
            '--sleep' => 0,
            '--queue' => $probeQueue,
        ])->run();

        $this->assertSame(0, DB::table('jobs')->where('queue', $probeQueue)->count());
        $this->assertSame(1, DB::table('failed_jobs')->where('queue', $probeQueue)->count());
    }

    public function test_refund_ticket_delivers_via_provides_ticket_delivery_contract_without_delivery_rule(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'refund-ticket-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $supplier = Supplier::query()->create([
            'name' => 'Ticket Supplier '.$suffix,
            'code' => 'tksup-'.$suffix,
            'status' => 1,
        ]);
        $pluginId = (int) DB::table('integration_plugins')->insertGetId([
            'domain' => 'upstream',
            'slug' => 'zjmf_test_'.$suffix,
            'plugin_key' => 'zjmf_test_'.$suffix,
            'name' => 'Test ZJMF '.$suffix,
            'version' => '1.0.0',
            'entry_class' => 'TuraIDC\\Plugins\\Upstream\\ZjmfTest\\Provider',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $supplierBindingId = (int) DB::table('supplier_plugin_bindings')->insertGetId([
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'environment' => 'production',
            'status' => 1,
            'priority' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $product = Product::query()->create([
            'name' => 'Ticket Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '10.00'],
            'status' => 1,
        ]);
        $productBindingId = (int) DB::table('product_upstream_bindings')->insertGetId([
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'upstream_product_id' => '998',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Ticket Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '10.00',
            'status' => ServiceStatus::ACTIVE,
        ]);
        DB::table('service_upstream_bindings')->insert([
            'service_id' => (int) $service->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'product_upstream_binding_id' => $productBindingId,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'upstream_service_id' => '7788',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ticket = Ticket::query()->create([
            'user_id' => (int) $user->id,
            'service_id' => (int) $service->id,
            'ticket_no' => 'TKREF'.strtoupper($suffix),
            'subject' => '退款工单',
            'department' => 'billing',
            'priority' => 2,
            'status' => 1,
        ]);
        TicketReply::query()->create([
            'ticket_id' => (int) $ticket->id,
            'user_id' => (int) $user->id,
            'sender_type' => 'user',
            'content' => '申请退款',
        ]);

        $fakeDeliveryDriver = new class implements ProvidesTicketDelivery, UpstreamDriver
        {
            public int $createdCount = 0;

            public function key(): string
            {
                return ProviderKey::ZJMF_FINANCE_API;
            }

            public function label(): string
            {
                return 'Fake ZJMF';
            }

            public function capabilities(): array
            {
                return [ProvidesTicketDelivery::class];
            }

            public function supports(string $capability): bool
            {
                return $capability === ProvidesTicketDelivery::class;
            }

            public function resolve(string $capability): ?object
            {
                return $this->supports($capability) ? $this : null;
            }

            public function getTicketDepartments(Supplier $supplier, ?string $jwt = null): array
            {
                return [];
            }

            public function postTicketEndpoint(Supplier $supplier, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
            {
                if ($uri === '/ticket/create') {
                    $this->createdCount++;

                    return ['status' => 200, 'data' => ['tid' => 'UPTK-9911']];
                }

                return ['status' => 200];
            }

            public function registerTicketDownstreamCallback(Supplier $supplier, int $upstreamHostId, int $upstreamProductId, int $downstreamId, string $downstreamUrl, string $downstreamToken, ?string $jwt = null): array
            {
                return ['status' => 200];
            }

            public function uploadTicketAttachment(Supplier $supplier, string $path): string
            {
                return '';
            }
        };

        app()->instance(ProviderResolver::class, new ProviderResolver(new ProviderRegistry([$fakeDeliveryDriver])));
        $deliveryService = app(TicketDeliveryService::class);
        $deliveryService->queueRefundTicket($ticket, (int) $supplier->id, '5', '7788');
        $deliveryService->deliverTicket((int) $ticket->id);

        $this->assertSame(1, $fakeDeliveryDriver->createdCount);
        $this->assertSame('UPTK-9911', (string) $ticket->fresh()->upstreamBinding?->upstream_ticket_id);
    }

    public function test_openapi_security_and_coupon_tree_validation_and_404_contracts(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'audit-admin-'.$suffix,
            'label' => 'Audit Admin',
            'permissions' => [AdminPermissions::ALL],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'audit_admin_'.$suffix,
            'password' => 'Temp@123456',
            'nickname' => 'Audit Admin',
            'email' => 'audit-'.$suffix.'@example.test',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);

        // OpenApi findKey 找不到资源返回 40400 / HTTP 404（非 42200）
        $this->patchJson('/api/v2/admin/open-api/keys/99999999/status', ['status' => 'disabled'])
            ->assertStatus(404)
            ->assertJsonPath('code', 40400);

        $this->deleteJson('/api/v2/admin/open-api/keys/99999999')
            ->assertStatus(404)
            ->assertJsonPath('code', 40400);

        // 旧分页参数 per_page 禁止
        $this->getJson('/api/v2/admin/open-api/keys?per_page=10')
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['per_page']]]);

        $this->getJson('/api/v2/admin/security/email-blocks?per_page=10')
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['per_page']]]);

        $this->getJson('/api/v2/admin/security/ip-blocks?per_page=10')
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['per_page']]]);

        $this->postJson('/api/v2/admin/coupon-product-groups/batch-products', ['per_page' => 10])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['per_page']]]);

        // 安全列表投影不泄露 pattern_hash / target_hash
        $emailBlocksResp = $this->getJson('/api/v2/admin/security/email-blocks')->assertOk();
        $ipBlocksResp = $this->getJson('/api/v2/admin/security/ip-blocks')->assertOk();
        foreach ((array) $emailBlocksResp->json('data.list', []) as $row) {
            $this->assertArrayNotHasKey('pattern_hash', $row);
        }
        foreach ((array) $ipBlocksResp->json('data.list', []) as $row) {
            $this->assertArrayNotHasKey('target_hash', $row);
        }
    }

    public function test_simulate_product_refuses_non_local_non_testing_environment(): void
    {
        $originalEnv = app()->environment();
        app()->instance('env', 'production');

        try {
            $this->artisan('simulate:product')->assertFailed();
        } finally {
            app()->instance('env', $originalEnv);
        }
    }

    public function test_hosting_panel_transport_dns_timeout_fails_closed_and_production_rejects_ssl_verify_false(): void
    {
        $transport = new class extends HostingPanelApiTransport
        {
            protected function isProcOpenAvailable(): bool
            {
                return true;
            }

            protected function runDnsLookupProcess(string $host, int $timeoutSeconds): array
            {
                throw new ProcessTimedOutException(new Process(['php', '-v']), ProcessTimedOutException::TYPE_GENERAL);
            }
        };

        try {
            $method = new ReflectionMethod(HostingPanelApiTransport::class, 'lookupHostAddresses');
            $method->setAccessible(true);
            $method->invoke($transport, 'slow-dns.invalid');
            $this->fail('Expected DNS timeout to fail closed.');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('域名解析超时', $exception->getMessage());
        }

        $originalEnv = app()->environment();
        config()->set('idc.hosting_panel_api.ssl_verify', false);
        app()->instance('env', 'production');

        try {
            $this->expectException(BusinessException::class);
            new HostingPanelApiTransport;
        } finally {
            app()->instance('env', $originalEnv);
            config()->set('idc.hosting_panel_api.ssl_verify', true);
        }
    }

    public function test_queue_drain_timeout_only_stops_timed_out_worker_and_preserves_healthy_sibling(): void
    {
        config()->set('queue.turaidc_worker_max_timeout', 1);
        config()->set('queue.turaidc_worker_timeout', 1);

        $service = new class extends QueueDrainService
        {
            public function runWorkers(array $definitions, array &$locks): array
            {
                return $this->runWorkersInParallel($definitions, $locks);
            }

            protected function workerProcessTimeout(): int
            {
                return 1;
            }

            protected function buildWorkerProcess(string $queues): Process
            {
                return $queues === 'slow'
                    ? new Process([PHP_BINARY, '-r', 'sleep(5);'], base_path())
                    : new Process([PHP_BINARY, '-r', 'usleep(200000); echo "healthy-ok";'], base_path());
            }
        };

        $slowLock = new class
        {
            public int $releases = 0;

            public function release(): bool
            {
                $this->releases++;

                return true;
            }

            public function owner(): string
            {
                return 'slow-owner';
            }
        };
        $fastLock = new class
        {
            public int $releases = 0;

            public function release(): bool
            {
                $this->releases++;

                return true;
            }

            public function owner(): string
            {
                return 'fast-owner';
            }
        };

        $locks = ['slow' => $slowLock, 'fast' => $fastLock];

        try {
            $service->runWorkers(['slow' => 'slow', 'fast' => 'fast'], $locks);
            $this->fail('Expected slow worker timeout exception.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('slow Worker 执行超时', $exception->getMessage());
            $this->assertStringNotContainsString('fast Worker', $exception->getMessage());
        }

        $this->assertSame(1, $slowLock->releases);
        $this->assertSame(1, $fastLock->releases);
        $this->assertSame([], $locks);
    }

    public function test_renewal_active_protection_expires_after_24h_window(): void
    {
        $sync = (new \ReflectionClass(ServiceStatusSyncService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ServiceStatusSyncService::class, 'shouldPreserveLocalActiveState');
        $method->setAccessible(true);

        $recentService = new Service;
        $recentService->forceFill([
            'status' => ServiceStatus::ACTIVE,
            'suspended_reason' => '',
            'expires_at' => now()->addDays(20),
            'provision_data' => ['last_renewed_at' => now()->subHours(2)->format('Y-m-d H:i:s')],
        ]);
        $this->assertTrue($method->invoke($sync, $recentService, ServiceStatus::SUSPENDED));

        $staleService = new Service;
        $staleService->forceFill([
            'status' => ServiceStatus::ACTIVE,
            'suspended_reason' => '',
            'expires_at' => now()->addDays(20),
            'provision_data' => ['last_renewed_at' => now()->subHours(30)->format('Y-m-d H:i:s')],
        ]);
        $this->assertFalse($method->invoke($sync, $staleService, ServiceStatus::SUSPENDED));
    }

    public function test_service_power_cancel_task_requires_executable_console_actions_and_locks_actions(): void
    {
        $user = new User;
        $user->forceFill(['id' => 11]);
        $service = new Service;
        $service->forceFill(['id' => 22, 'user_id' => 11, 'status' => ServiceStatus::SUSPENDED]);

        $detailService = $this->createMock(ServiceDetailService::class);
        $detailService->method('findUserService')->willReturn($service);

        $transformService = $this->createMock(ServiceTransformService::class);
        $transformService->method('canExecuteConsoleActions')->willReturn(false);

        $power = new ServicePowerService(
            $this->createMock(OperationLogService::class),
            $detailService,
            $transformService,
        );

        try {
            $power->cancelTaskForUser($user, 22);
            $this->fail('Expected suspended service to be rejected on cancelTaskForUser.');
        } catch (BusinessException $exception) {
            $this->assertSame('当前实例状态不支持该操作', $exception->getMessage());
        }

        // 测试 resetPasswordForUser 受控制台互斥锁保护
        $activeTransform = $this->createMock(ServiceTransformService::class);
        $activeTransform->method('canResetPassword')->willReturn(true);
        $activeTransform->method('canExecuteConsoleActions')->willReturn(true);
        $powerLocked = new ServicePowerService(
            $this->createMock(OperationLogService::class),
            $detailService,
            $activeTransform,
        );

        $lock = Cache::lock('lock:service:console-action:22', 15);
        $this->assertTrue($lock->get());
        try {
            $this->expectException(BusinessException::class);
            $this->expectExceptionMessage('上一个控制台操作还在处理中');
            $powerLocked->resetPasswordForUser($user, 22, ['password' => 'StrongPass@123']);
        } finally {
            $lock->release();
        }
    }
}
