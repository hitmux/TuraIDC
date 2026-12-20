<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceChangeRecovery;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceTrafficPackageService;
use App\Services\ClientServiceConsole\ServiceUpgradeService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UpgradeAndTrafficInflightCheckpointTest extends TestCase
{
    use DatabaseTransactions;

    public function test_create_upgrade_invoice_rejects_non_active_service_and_paid_unfulfilled_upgrade(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'upgrade-guard-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'Upgrade Guard Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '20.00'],
            'status' => 1,
        ]);
        $suspendedService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Suspended Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::SUSPENDED,
            'provision_data' => [],
        ]);

        $detailService = $this->createMock(ServiceDetailService::class);
        $detailService->method('findUserService')->willReturnCallback(function (User $u, int $id) {
            return Service::query()->with(['product.supplier', 'product'])->findOrFail($id);
        });
        $detailService->method('resolveUpstreamContext')->willReturn([
            new class
            {
                public function previewHostUpgrade($supplier, int $hostId, int $productId, string $cycle, ?string $jwt = null): array
                {
                    return ['status' => 200, 'data' => ['name' => '高配', 'amount_total' => '50.00']];
                }
            },
            new Supplier(['name' => 'S', 'code' => 's', 'status' => 1]),
            8899,
            'jwt',
        ]);
        $detailService->method('assertSuccess');
        $detailService->method('extractPayload')->willReturn(['name' => '高配', 'amount_total' => '50.00']);

        $upgradeService = new ServiceUpgradeService(
            $detailService,
            app(InvoiceService::class),
            $this->createMock(OperationLogService::class),
        );

        // 1. 非 ACTIVE 服务拒绝创建升降级账单
        try {
            $upgradeService->createInvoiceForUser($user, (int) $suspendedService->id, [
                'product_id' => 999,
                'billing_cycle' => 'monthly',
            ]);
            $this->fail('Expected suspended service to be rejected for upgrade invoice.');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('仅已开通状态的实例支持产品升降级', $exception->getMessage());
        }

        // 2. 已有已支付未履约的升级账单时拒绝新建升降级账单
        $activeService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Active Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
        ]);
        $paidOrder = Order::query()->create([
            'order_no' => 'UPGPAID'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '升级',
            'product_type_snapshot' => 'vps',
            'service_id' => (int) $activeService->id,
            'type' => OrderType::UPGRADE,
            'amount' => '50.00',
            'discount' => '0.00',
            'paid_amount' => '50.00',
            'billing_cycle' => 'monthly',
            'status' => OrderStatus::PROCESSING,
            'paid_at' => now(),
        ]);
        Invoice::query()->create([
            'invoice_no' => 'UPGPAIDINV'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'service_id' => (int) $activeService->id,
            'order_id' => (int) $paidOrder->id,
            'type' => OrderType::UPGRADE,
            'amount' => '50.00',
            'paid_amount' => '50.00',
            'billing_cycle' => 'monthly',
            'status' => InvoiceStatus::PAID,
            'config_pricing_snapshot' => ['meta' => ['kind' => 'host_upgrade', 'product_id' => 999, 'billing_cycle' => 'monthly']],
            'due_date' => now()->addDay(),
            'paid_at' => now(),
        ]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('已支付待履约的升降级账单');
        $upgradeService->createInvoiceForUser($user, (int) $activeService->id, [
            'product_id' => 1000,
            'billing_cycle' => 'monthly',
        ]);
    }

    public function test_upgrade_fund_failure_persists_checkpoint_and_blocks_retry_until_cleared(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'upgrade-ckpt-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $supplier = Supplier::query()->create([
            'name' => 'Upgrade Ckpt Supplier '.$suffix,
            'code' => 'upck-'.$suffix,
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'Upgrade Ckpt Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '20.00'],
            'status' => 1,
            'supplier_id' => (int) $supplier->id,
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Upgrade Ckpt Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
        ]);
        $order = Order::query()->create([
            'order_no' => 'UPGCK'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '升降级检查点',
            'product_type_snapshot' => 'vps',
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'amount' => '50.00',
            'paid_amount' => '50.00',
            'billing_cycle' => 'monthly',
            'config_pricing_snapshot' => [
                'meta' => [
                    'kind' => 'host_upgrade',
                    'product_id' => 7788,
                    'billing_cycle' => 'monthly',
                ],
            ],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'UPI'.strtoupper($suffix),
            'user_id' => $user->id,
            'order_id' => $order->id,
            'service_id' => $service->id,
            'type' => 'upgrade',
            'amount' => '50.00',
            'paid_amount' => '50.00',
            'status' => InvoiceStatus::PAID,
        ]);

        AccountTransaction::query()->create([
            'user_id' => $user->id,
            'account_type' => 'cash',
            'event_type' => 'invoice_payment',
            'source_type' => 'invoice',
            'source_id' => $invoice->id,
            'change_amount' => '-50.00',
            'balance_after' => '0.00',
        ]);

        $catalog = new class
        {
            public int $checkoutCalls = 0;

            public function previewHostUpgrade($supplier, int $hostId, int $productId, string $cycle, ?string $jwt = null): array
            {
                return ['status' => 200, 'data' => ['amount_total' => '50.00']];
            }

            public function checkoutHostUpgrade($supplier, int $hostId, ?string $jwt = null): array
            {
                $this->checkoutCalls++;

                return ['status' => 200, 'data' => ['invoiceid' => 456789]];
            }

            public function post($supplier, string $uri, array $payload = [], ?string $jwt = null): array
            {
                throw new BusinessException('扣款响应超时');
            }
        };

        $detailService = $this->createMock(ServiceDetailService::class);
        $detailService->method('resolveUpstreamContext')->willReturn([$catalog, $supplier, 9988, 'jwt']);
        $detailService->method('assertSuccess');
        $detailService->method('extractPayload')->willReturnCallback(static fn (array $resp): array => $resp['data'] ?? $resp);

        $upgradeService = new ServiceUpgradeService(
            $detailService,
            app(InvoiceService::class),
            $this->createMock(OperationLogService::class),
        );

        try {
            $upgradeService->processPaidUpgradeOrder($order);
            $this->fail('Expected first attempt to fail on /fund timeout.');
        } catch (BusinessException $exception) {
            $this->assertSame('扣款响应超时', $exception->getMessage());
        }

        $inflight = data_get($service->fresh()->provision_data ?? [], 'upgrade_inflight');
        $this->assertIsArray($inflight);
        $this->assertSame((int) $order->id, (int) ($inflight['order_id'] ?? 0));
        $this->assertSame(456789, (int) ($inflight['upstream_invoice_id'] ?? 0));
        $this->assertNotEmpty($inflight['started_at'] ?? null);
        $this->assertSame(1, $catalog->checkoutCalls);

        // 重试必须立即抛出 ProvisionRetryNotAllowedException，禁止再次调用上游 checkout/fund 重复扣费
        try {
            $upgradeService->processPaidUpgradeOrder($order->fresh());
            $this->fail('Expected ProvisionRetryNotAllowedException on retry.');
        } catch (ProvisionRetryNotAllowedException $exception) {
            $this->assertStringContainsString('456789', $exception->getMessage());
        }
        $this->assertSame(1, $catalog->checkoutCalls);

        try {
            app(PaymentService::class)->refundInvoiceToBalance($user, $invoice);
            $this->fail('上游结果待核对时必须禁止退款');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('尚未经核对', $exception->getMessage());
        }
        $this->artisan('services:reconcile-changes', ['order_id' => $order->id])->assertSuccessful();
        $this->assertIsArray(data_get($service->fresh()->provision_data, 'upgrade_inflight'));
        $this->artisan('services:reconcile-changes', [
            'order_id' => $order->id, '--outcome' => 'not_applied', '--evidence' => 'fixture confirms no fulfillment',
        ])->assertSuccessful();
        $this->assertNull(data_get($service->fresh()->provision_data, 'upgrade_inflight'));
        app(PaymentService::class)->refundInvoiceToBalance($user, $invoice);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->fresh()->status);
    }

    public function test_traffic_package_persists_checkpoint_and_can_reconcile_without_submitting_again(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'traffic-ckpt-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $supplier = Supplier::query()->create([
            'name' => 'Traffic Ckpt Supplier '.$suffix,
            'code' => 'trck-'.$suffix,
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'Traffic Ckpt Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '20.00'],
            'status' => 1,
            'supplier_id' => (int) $supplier->id,
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Traffic Ckpt Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
        ]);
        $order = Order::query()->create([
            'order_no' => 'TRFCK'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '流量包检查点',
            'product_type_snapshot' => 'vps',
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'billing_cycle' => 'one_time',
            'config_pricing_snapshot' => [
                'meta' => [
                    'kind' => 'traffic_package',
                    'mode' => 'upgradeconfig',
                    'configoption' => ['100' => 200],
                    'target_label' => '2TB',
                ],
            ],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'TRI'.strtoupper($suffix),
            'user_id' => $user->id,
            'order_id' => $order->id,
            'service_id' => $service->id,
            'type' => 'upgrade',
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'status' => InvoiceStatus::PAID,
        ]);

        $catalog = new class
        {
            public int $checkoutCalls = 0;

            public int $detailCalls = 0;

            public function previewHostConfigUpgrade($supplier, int $hostId, array $option, ?string $jwt = null): array
            {
                return ['status' => 200, 'data' => []];
            }

            public function checkoutHostConfigUpgrade($supplier, int $hostId, ?string $jwt = null): array
            {
                $this->checkoutCalls++;

                return ['status' => 200, 'data' => ['invoiceid' => 654321]];
            }

            public function post($supplier, string $uri, array $payload = [], ?string $jwt = null): array
            {
                throw new BusinessException('流量包扣款中断');
            }

            public function get($supplier, string $uri, ?string $jwt = null): array
            {
                $this->detailCalls++;

                return ['status' => 200, 'data' => ['host' => ['domainstatus' => 'Active']]];
            }
        };

        $detailService = $this->createMock(ServiceDetailService::class);
        $detailService->method('resolveUpstreamContext')->willReturn([$catalog, $supplier, 7766, 'jwt']);
        $detailService->method('assertSuccess');
        $detailService->method('extractPayload')->willReturnCallback(static fn (array $resp): array => $resp['data'] ?? $resp);
        $this->app->instance(ServiceDetailService::class, $detailService);

        $trafficService = new ServiceTrafficPackageService(
            $detailService,
            new InvoiceService,
            $this->createMock(OperationLogService::class),
            new SettingService,
            new ProviderResolver(new ProviderRegistry([]))
        );

        try {
            $trafficService->processPaidTrafficPackageOrder($order);
            $this->fail('Expected first traffic attempt to fail on /fund.');
        } catch (BusinessException $exception) {
            $this->assertSame('流量包扣款中断', $exception->getMessage());
        }

        $inflight = data_get($service->fresh()->provision_data ?? [], 'traffic_inflight');
        $this->assertIsArray($inflight);
        $this->assertSame((int) $order->id, (int) ($inflight['order_id'] ?? 0));
        $this->assertSame(654321, (int) ($inflight['upstream_invoice_id'] ?? 0));

        try {
            $trafficService->processPaidTrafficPackageOrder($order->fresh());
            $this->fail('Expected ProvisionRetryNotAllowedException when traffic_inflight exists.');
        } catch (ProvisionRetryNotAllowedException) {
            $this->assertSame(1, $catalog->checkoutCalls);
        }

        $this->artisan('services:reconcile-changes', [
            'order_id' => $order->id, '--outcome' => 'applied', '--evidence' => 'fixture confirms delivery',
        ])->assertSuccessful();
        $this->assertSame(1, $catalog->checkoutCalls);
        $this->assertSame(1, $catalog->detailCalls);
        $this->assertSame(OrderStatus::COMPLETED, (int) $order->fresh()->status);
        $this->assertSame('applied', data_get($invoice->fresh()->config_snapshot, 'service_change_recovery.outcome'));
        $this->assertArrayNotHasKey('traffic_inflight', (array) $service->fresh()->provision_data);
        $this->assertArrayNotHasKey('upgrade_error', (array) $service->fresh()->provision_data);
    }

    public function test_inspect_lists_paid_change_orders_even_before_checkpoint_is_written(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'inspect-nockpt-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'status' => 1,
        ]);
        $product = Product::query()->create([
            'name' => 'Inspect Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '20.00'],
            'status' => 1,
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Inspect Service '.$suffix,
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
        ]);
        $order = Order::query()->create([
            'order_no' => 'INSP'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '未写检查点变更单',
            'product_type_snapshot' => 'vps',
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'amount' => '40.00',
            'paid_amount' => '40.00',
            'billing_cycle' => 'monthly',
            'config_pricing_snapshot' => ['meta' => ['kind' => 'host_upgrade', 'product_id' => 999]],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);
        Invoice::query()->create([
            'invoice_no' => 'INSPI'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'amount' => '40.00',
            'paid_amount' => '40.00',
            'status' => InvoiceStatus::PAID,
        ]);

        $rows = app(ServiceChangeRecovery::class)->inspect(null);
        $matched = collect($rows)->first(fn (array $row): bool => $row[0] === (int) $order->id);
        $this->assertNotNull($matched);
        $this->assertSame((int) $service->id, $matched[1]);
        $this->assertSame('host_upgrade', $matched[2]);
        $this->assertSame(0, $matched[3]);
    }
}
