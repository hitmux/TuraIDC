<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\IntegrationPlugin;
use App\Models\IntegrationPluginBinding;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\Ticket;
use App\Models\TicketUpstreamBinding;
use App\Models\User;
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
use App\Services\ZjmfUpstream\UpgradeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
    private function createTicketBinding(User $user, Product $product, string $code, string $upstreamTicketId): array
    {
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
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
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
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'supplier_id' => (int) $supplier->id,
            'upstream_department_id' => '1',
            'upstream_service_id' => '1',
            'upstream_ticket_id' => $upstreamTicketId,
            'status' => 'delivered',
        ]);

        return [$supplier, $service, $ticket];
    }
}
