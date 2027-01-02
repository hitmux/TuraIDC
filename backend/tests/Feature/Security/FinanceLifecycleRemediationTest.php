<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\IntegrationPlugin;
use App\Models\IntegrationPluginBinding;
use App\Models\Invoice;
use App\Models\OperationLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\Ticket;
use App\Models\TicketUpstreamBinding;
use App\Models\User;
use App\Services\ClientServiceConsole\SecurityGroupOwnershipBackfillService;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\PaymentChannelService;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Ticket\TicketUpstreamCallbackService;
use App\Services\Upstream\ProviderKey;
use App\Services\User\UserService;
use App\Services\ZjmfUpstream\UpgradeService;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 财务、生命周期与上游边界安全修复数据库集成回归测试（CI MySQL 环境运行）。
 */
final class FinanceLifecycleRemediationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function sec004_renew_rejects_pending_and_admin_suspended_services_and_preserves_state(): void
    {
        $user = $this->createUser('sec004', verified: true);
        $product = $this->createProduct('sec004');

        $pendingService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Pending Service',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '20.00',
            'status' => ServiceStatus::PENDING,
            'expires_at' => now()->addMonth(),
        ]);

        try {
            app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $pendingService->id, BillingCycle::MONTHLY);
            $this->fail('PENDING 服务不应允许续费');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('尚未开通', $exception->getMessage());
        }

        $adminSuspended = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Admin Suspended Service',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '20.00',
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => Service::SUSPENDED_REASON_EXPIRED,
            'provision_data' => ['suspended_origin' => 'admin'],
            'expires_at' => now()->subDay(),
        ]);

        try {
            app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $adminSuspended->id, BillingCycle::MONTHLY);
            $this->fail('管理员暂停服务不应允许续费');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('管理员暂停', $exception->getMessage());
        }

        // 正向：到期欠费暂停（非管理员暂停）允许续费
        $expiredSuspended = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Expired Suspended Service',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '20.00',
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => Service::SUSPENDED_REASON_EXPIRED,
            'provision_data' => [],
            'expires_at' => now()->subDay(),
        ]);

        $invoice = app(ServiceRenewService::class)->createRenewInvoiceForUser($user, (int) $expiredSuspended->id, BillingCycle::MONTHLY);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);
    }

    #[Test]
    public function sec009_ticket_callback_isolates_same_upstream_ticket_id_across_suppliers(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser('sec009');
        $product = $this->createProduct('sec009');
        $tidA = 'tid-a-'.$suffix;
        $tidB = 'tid-b-'.$suffix;

        [$supplierA, $serviceA, $ticketA] = $this->createTicketBinding($user, $product, 'sup-a-'.$suffix, $tidA);
        [$supplierB, $serviceB, $ticketB] = $this->createTicketBinding($user, $product, 'sup-b-'.$suffix, $tidB);

        $secret = bin2hex(random_bytes(32));
        config([
            'ticket_upstream.callback_secret' => $secret,
            'ticket_upstream.callback_require_freshness' => true,
        ]);

        $sign = static function (array $payload) use ($secret): array {
            ksort($payload);
            $payload['signature'] = hash_hmac('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);

            return $payload;
        };

        $callbackService = app(TicketUpstreamCallbackService::class);

        // 跨供应商伪造回调（使用 tidA 但声明 supplierB）必须被 40300 拒绝，不得污染工单 A
        try {
            $callbackService->receiveReply($sign([
                'tid' => $tidA,
                'supplier_id' => (int) $supplierB->id,
                'event_id' => 'evt-wrong-supplier-'.$suffix,
                'content' => '跨供应商越权回复',
            ]), false, false);
            $this->fail('supplier_id 与工单绑定不匹配时应返回 40300 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        // 跨服务伪造回调（使用 tidA 但声明 serviceB）必须被 40300 拒绝
        try {
            $callbackService->receiveReply($sign([
                'tid' => $tidA,
                'service_id' => (int) $serviceB->id,
                'event_id' => 'evt-wrong-service-'.$suffix,
                'content' => '跨服务越权回复',
            ]), false, false);
            $this->fail('service_id 与工单绑定不匹配时应返回 40300 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        // 携带匹配的 supplier_id 与 service_id 精确投递至工单 B，不污染工单 A
        $result = $callbackService->receiveReply($sign([
            'tid' => $tidB,
            'supplier_id' => (int) $supplierB->id,
            'service_id' => (int) $serviceB->id,
            'event_id' => 'evt-b-'.$suffix,
            'content' => '供应商 B 专属回复',
        ]), false, false);

        $this->assertTrue($result['accepted']);
        $this->assertSame(0, $ticketA->replies()->count());
        $this->assertSame(1, $ticketB->replies()->count());
        $this->assertNotSame((int) $supplierA->id, (int) $supplierB->id);
        $this->assertNotSame((int) $serviceA->id, (int) $serviceB->id);

        // 非 zjmf_finance_api provider_key 的绑定不得被 ZJMF 回调入口命中（40400 fail-closed）
        $otherProviderTid = 'other-provider-tid-'.$suffix;
        $this->createTicketBinding($user, $product, 'sup-c-'.$suffix, $otherProviderTid, 'provider_other_'.$suffix);

        try {
            $callbackService->receiveReply($sign([
                'tid' => $otherProviderTid,
                'event_id' => 'evt-other-provider-'.$suffix,
                'content' => '非 ZJMF 供应商回复',
            ]), false, false);
            $this->fail('非 zjmf_finance_api 绑定不应被回调命中');
        } catch (BusinessException $exception) {
            $this->assertSame(40400, $exception->getErrorCode());
        }
    }

    #[Test]
    public function sec005_backfill_owned_security_group_ids_replays_create_delete_and_ignores_apply(): void
    {
        $user = $this->createUser('sec005-bf', verified: true);
        $product = $this->createProduct('sec005-bf');
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Backfill SG Service',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => ['owned_security_group_ids' => [901]],
            'expires_at' => now()->addMonth(),
        ]);

        // create(101), create(102), delete(101), apply(777 必须忽略), create(101 再次创建)
        foreach ([
            [SecurityGroupOwnershipBackfillService::ACTION_CREATE, ['group_id' => 101, 'group_name' => 'sg-101']],
            [SecurityGroupOwnershipBackfillService::ACTION_CREATE, ['group_id' => 102, 'group_name' => 'sg-102']],
            [SecurityGroupOwnershipBackfillService::ACTION_DELETE, ['group_id' => 101, 'group_name' => 'sg-101']],
            ['service.console.security_group.apply', ['group_id' => 777, 'group_name' => 'shared-default']],
            [SecurityGroupOwnershipBackfillService::ACTION_CREATE, ['group_id' => 103, 'group_name' => 'sg-103']],
        ] as [$action, $ctx]) {
            OperationLog::query()->create([
                'user_id' => (int) $user->id,
                'user_type' => 'client',
                'action' => $action,
                'module' => 'service',
                'subject_id' => (int) $service->id,
                'context' => $ctx,
            ]);
        }

        $backfill = app(SecurityGroupOwnershipBackfillService::class);
        $drySummary = $backfill->backfill((int) $service->id, dryRun: true);
        $this->assertSame(1, $drySummary['updated_services']);
        $this->assertSame(2, $drySummary['backfilled_group_links']);
        $this->assertSame([901], $service->fresh()->provision_data['owned_security_group_ids']);

        $applySummary = $backfill->backfill((int) $service->id, dryRun: false);
        $this->assertSame(1, $applySummary['updated_services']);
        $this->assertSame(2, $applySummary['backfilled_group_links']);
        $this->assertSame([102, 103, 901], $service->fresh()->provision_data['owned_security_group_ids']);

        // 幂等重跑不再产生新写入
        $repeatSummary = $backfill->backfill((int) $service->id, dryRun: false);
        $this->assertSame(0, $repeatSummary['updated_services']);
        $this->assertSame(0, $repeatSummary['backfilled_group_links']);
    }

    #[Test]
    public function sec008_admin_refund_service_cancels_service_terminates_upstream_and_dispatches_downstream(): void
    {
        Queue::fake();

        $user = $this->createUser('sec008-admin', verified: true);
        $product = $this->createProduct('sec008-admin');

        $order = Order::query()->create([
            'order_no' => 'ORD-SEC008-'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'order_id' => (int) $order->id,
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);

        Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'amount' => '30.00',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now(),
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'name' => 'Admin Refund Service',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'expires_at' => now()->addMonth(),
        ]);

        $order->forceFill(['service_id' => (int) $service->id])->save();

        $suspensionMock = Mockery::mock(ServiceSuspensionService::class);
        $suspensionMock->shouldReceive('tryTerminateUpstream')
            ->once()
            ->withArgs(static fn (Service $svc, string $reason): bool => (int) $svc->id === (int) $service->id && $reason !== '')
            ->andReturnTrue();
        $this->app->instance(ServiceSuspensionService::class, $suspensionMock);

        $result = app(UserService::class)->refundService($user->fresh(), (int) $service->id, [
            'refund_method' => 'balance',
            'amount' => '30.00',
            'remark' => 'SEC-008 全额退款退订',
        ], ['operator_id' => 1, 'operator_name' => 'tester', 'ip_address' => '127.0.0.1'], enforceResourceGuard: false);

        $this->assertSame(ServiceStatus::CANCELLED, (int) $result['service_status']);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->fresh()->status);

        Queue::assertPushed(PushServiceToZjmfDownstreamJob::class, static function (PushServiceToZjmfDownstreamJob $job) use ($service): bool {
            return (int) $job->serviceId === (int) $service->id
                && $job->type === ZjmfDownstreamPushService::TYPE_TERMINATE;
        });
    }

    #[Test]
    public function sec010_config_upgrade_fulfillment_preserves_main_invoice_control_keys(): void
    {
        $user = $this->createUser('sec010', verified: true);
        $product = $this->createProduct('sec010');

        $mainInvoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '20.00',
            'paid_amount' => '20.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
            'config_snapshot' => [
                'cpu' => '2',
                'stock_reserved' => 1,
                'stock_unlimited_at_reserve' => false,
                'fulfillment_pending' => false,
                'admin_manual' => true,
            ],
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'invoice_id' => (int) $mainInvoice->id,
            'name' => 'Upgrade Snapshot Service',
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'expires_at' => now()->addMonth(),
        ]);

        $upgradeInvoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'service_id' => (int) $service->id,
            'type' => InvoiceType::UPGRADE,
            'amount' => '15.00',
            'paid_amount' => '15.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
            'config_pricing_snapshot' => [
                'meta' => [
                    'kind' => 'config_upgrade',
                    'config' => ['cpu' => '4', 'stock_reserved' => 0],
                ],
            ],
        ]);

        $this->assertTrue(app(UpgradeService::class)->fulfillPaidConfigUpgradeInvoice($upgradeInvoice));

        $snapshot = (array) $mainInvoice->fresh()->config_snapshot;
        $this->assertSame('4', $snapshot['cpu']);
        $this->assertSame(1, $snapshot['stock_reserved']);
        $this->assertFalse($snapshot['stock_unlimited_at_reserve']);
        $this->assertTrue($snapshot['admin_manual']);
    }

    #[Test]
    public function sec025_unverified_user_cancelled_invoice_callback_does_not_credit_balance(): void
    {
        Setting::setValue('finance', 'recharge_requires_verification', '1');

        $unverifiedUser = $this->createUser('sec025-unv', verified: false);
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $unverifiedUser->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '50.00',
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::CANCELLED,
            'due_date' => now()->addDay(),
        ]);
        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $unverifiedUser->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'amount' => '50.00',
            'status' => PaymentStatus::PENDING,
        ]);

        $method = new ReflectionMethod(PaymentService::class, 'creditCapturedPaymentToBalance');
        $method->invoke(
            app(PaymentService::class),
            $payment,
            $invoice,
            'TRADE-SEC025-UNV',
            ['trace_id' => 'sec025-unv'],
            'cancelled_invoice'
        );

        $this->assertSame('0.00', number_format((float) $unverifiedUser->refresh()->balance, 2, '.', ''));
        $freshPayment = $payment->fresh();
        $this->assertFalse((bool) data_get($freshPayment->callback_raw, 'credited_to_balance', true));
        $this->assertTrue((bool) data_get($freshPayment->callback_raw, 'requires_manual_review', false));
        $this->assertSame('unverified_user_recharge_blocked', (string) data_get($freshPayment->callback_raw, 'credit_blocked_reason', ''));
        $this->assertTrue((bool) data_get($invoice->fresh()->config_snapshot, 'requires_manual_review', false));
    }

    #[Test]
    public function sec026_payment_channel_fail_closes_for_missing_or_disabled_channels(): void
    {
        $scanner = app(PluginScanner::class);
        $installer = app(PluginInstaller::class);
        $configRepo = app(PluginConfigRepository::class);
        $manifest = $scanner->requireManifest('payment', 'epay');
        $plugin = $installer->install('payment', 'epay');
        $configRepo->save($plugin, $manifest, [
            'enabled' => true,
            'api_endpoint' => 'https://zpayz.cn',
            'merchant_id' => 'default-pid',
            'sign_type' => 'MD5',
            'merchant_key' => 'default-secret',
            'payment_types' => ['alipay'],
        ]);
        $plugin = $installer->enable($plugin->fresh('config') ?? $plugin);

        $channelService = app(PaymentChannelService::class);
        $channelService->save($plugin, 'disabled-chan', 'Disabled Channel', [
            'enabled' => true,
            'merchant_id' => 'disabled-pid',
            'api_endpoint' => 'https://disabled.example.test',
            'sign_type' => 'MD5',
            'payment_types' => ['alipay'],
        ], ['merchant_key' => 'disabled-key'], status: 0);

        $runtime = app(PluginRuntimeRegistry::class);

        try {
            $runtime->execute(PluginDomain::PAYMENT, 'epay', 'payment.is_enabled', [], ['channel_key' => 'disabled-chan']);
            $this->fail('停用的支付渠道必须 fail-closed 拒绝回退默认配置');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不存在或已停用', $exception->getMessage());
        }

        try {
            $runtime->execute(PluginDomain::PAYMENT, 'epay', 'payment.is_enabled', [], ['channel_key' => 'non-existent-chan']);
            $this->fail('不存在的支付渠道必须 fail-closed 拒绝回退默认配置');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不存在或已停用', $exception->getMessage());
        }

        // 停用渠道的 binding 行仍可被管理员通过 save 更新启用
        $binding = IntegrationPluginBinding::query()
            ->where('plugin_id', (int) $plugin->id)
            ->where('binding_key', 'disabled-chan')
            ->first();
        $this->assertNotNull($binding);
    }

    private function createUser(string $tag, bool $verified = true): User
    {
        $suffix = $tag.'-'.bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => $suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => $verified ? 1 : 0,
            'verification_status' => $verified ? 2 : 0,
        ]);
        $user->forceFill(['balance' => '0.00'])->save();

        return $user;
    }

    private function createProduct(string $tag): Product
    {
        return Product::query()->create([
            'name' => 'Sec Product '.$tag.' '.bin2hex(random_bytes(3)),
            'product_type' => ProductType::VPS,
            'pricing' => ['monthly' => '20.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
    }

    /**
     * @return array{0: Supplier, 1: Service, 2: Ticket}
     */
    private function createTicketBinding(
        User $user,
        Product $product,
        string $code,
        string $upstreamTicketId,
        string $providerKey = ProviderKey::ZJMF_FINANCE_API,
    ): array {
        $supplier = Supplier::query()->create([
            'name' => 'Supplier '.$code,
            'code' => $code,
            'status' => 1,
        ]);
        $plugin = IntegrationPlugin::query()->create([
            'domain' => 'upstream',
            'slug' => 'zjmf-'.$code,
            'plugin_key' => 'zjmf-'.$code,
            'name' => 'Plugin '.$code,
            'version' => '1.0.0',
            'entry_class' => 'Tests\\FakePlugin',
            'status' => 1,
            'installed_at' => now(),
        ]);
        SupplierPluginBinding::query()->create([
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => (int) $plugin->id,
            'provider_key' => $providerKey,
            'environment' => 'production',
            'status' => 1,
            'base_url' => 'https://'.$code.'.example.test/api',
            'account_name' => 'demo',
            'config_json' => [],
            'has_secret_json' => ['api_key' => true],
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Service '.$code,
            'billing_cycle' => BillingCycle::MONTHLY,
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'expires_at' => now()->addMonth(),
        ]);
        $ticket = Ticket::query()->create([
            'user_id' => (int) $user->id,
            'department' => 'support',
            'subject' => 'Ticket '.$code,
            'priority' => 2,
            'status' => 1,
            'service_id' => (int) $service->id,
        ]);
        TicketUpstreamBinding::query()->create([
            'ticket_id' => (int) $ticket->id,
            'provider_key' => $providerKey,
            'supplier_id' => (int) $supplier->id,
            'upstream_department_id' => '1',
            'upstream_service_id' => '1',
            'upstream_ticket_id' => $upstreamTicketId,
            'status' => 'delivered',
        ]);

        return [$supplier, $service, $ticket];
    }
}
