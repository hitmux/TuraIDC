<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Payments\PaymentGatewayRegistry;
use App\Services\User\UserService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 余额支付账单的退款可用性。
 *
 * 生产账单 INV202612171944043199：用户先充值 13 元（支付宝）再用余额付 20 元。
 * 余额扣款走 account_transactions，不产生 payments 记录，于是
 * resolveInvoiceRefundActions() 判「未找到可退款的支付记录」，把「退回余额」
 * 和「原路退款」一起禁掉——而 PaymentService::refundInvoiceToBalance() 根本不依赖
 * payment 记录，这类账单本来完全可以退回余额。
 */
class BalancePaidInvoiceRefundTest extends TestCase
{
    /** @var list<int> */
    private array $createdInvoiceIds = [];

    /** @var list<int> */
    private array $createdPaymentIds = [];

    /** @var list<int> */
    private array $createdTransactionIds = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdServiceIds = [];

    /** @var list<int> */
    private array $createdProductIds = [];

    protected function tearDown(): void
    {
        // 按外键依赖逆序清理：account_transactions / payments / invoices → services → users
        if ($this->createdTransactionIds !== []) {
            DB::table('account_transactions')->whereIn('id', $this->createdTransactionIds)->delete();
        }
        if ($this->createdPaymentIds !== []) {
            DB::table('payments')->whereIn('id', $this->createdPaymentIds)->delete();
        }
        if ($this->createdInvoiceIds !== []) {
            DB::table('invoices')->whereIn('id', $this->createdInvoiceIds)->delete();
        }
        if ($this->createdServiceIds !== []) {
            DB::table('services')->whereIn('id', $this->createdServiceIds)->delete();
        }
        if ($this->createdProductIds !== []) {
            DB::table('products')->whereIn('id', $this->createdProductIds)->delete();
        }
        if ($this->createdUserIds !== []) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }

        parent::tearDown();
    }

    public function test_balance_paid_invoice_can_refund_to_balance(): void
    {
        $user = $this->makeUser();
        // 余额支付：已支付、无 payments 记录、无关联服务（未开通）
        $invoice = $this->makeInvoice($user, ['service_id' => null]);

        $actions = $this->resolveRefundActions($invoice);

        $this->assertTrue($actions['can_balance'], '余额支付的账单必须允许退回余额');
        $this->assertFalse($actions['can_original'], '没有第三方交易，原路退款不适用');
        $this->assertSame('', $actions['blocked_reason']);
        $this->assertStringContainsString('退回余额', $actions['original_blocked_reason']);
    }

    public function test_unpaid_invoice_still_blocked(): void
    {
        $user = $this->makeUser();
        $invoice = $this->makeInvoice($user, ['status' => 0]);

        $actions = $this->resolveRefundActions($invoice);

        $this->assertFalse($actions['can_balance']);
        $this->assertStringContainsString('仅已支付账单', $actions['blocked_reason']);
    }

    public function test_invoice_with_open_service_still_blocked(): void
    {
        $user = $this->makeUser();
        $serviceId = $this->makeService($user);
        $invoice = $this->makeInvoice($user, ['service_id' => $serviceId]);

        $actions = $this->resolveRefundActions($invoice);

        $this->assertFalse($actions['can_balance']);
        $this->assertStringContainsString('服务控制台', $actions['blocked_reason']);
    }

    public function test_balance_ledger_invoice_only_allows_balance_refund(): void
    {
        $user = $this->makeUser();
        $invoice = $this->makeInvoice($user, ['service_id' => null]);

        $tx = AccountTransaction::query()->create([
            'user_id' => (int) $user->id,
            'account_type' => 'cash',
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
            'source_type' => 'invoice',
            'source_id' => (int) $invoice->id,
            'change_amount' => '-20.00',
            'balance_after' => '10.00',
            'remark' => '余额支付测试',
        ]);
        $this->createdTransactionIds[] = (int) $tx->id;

        $actions = $this->resolveRefundActions($invoice);

        $this->assertTrue($actions['can_balance']);
        $this->assertFalse($actions['can_original']);
        $this->assertStringContainsString('退回余额', $actions['original_blocked_reason']);
    }

    public function test_zero_amount_and_non_refundable_invoice_types_are_blocked(): void
    {
        $user = $this->makeUser();

        $zeroInvoice = $this->makeInvoice($user, [
            'amount' => '0.00',
            'paid_amount' => '0.00',
        ]);
        $zeroActions = $this->resolveRefundActions($zeroInvoice);
        $this->assertFalse($zeroActions['can_balance']);
        $this->assertFalse($zeroActions['can_original']);
        $this->assertStringContainsString('0 元账单', $zeroActions['blocked_reason']);

        foreach ([InvoiceType::REFUND, InvoiceType::DEDUCTION, InvoiceType::REFERRAL_CREDIT] as $type) {
            $invoice = $this->makeInvoice($user, ['type' => $type]);
            $actions = $this->resolveRefundActions($invoice);
            $this->assertFalse($actions['can_balance']);
            $this->assertFalse($actions['can_original']);
            $this->assertStringContainsString('不支持退款', $actions['blocked_reason']);
        }
    }

    public function test_epay_and_gorixpay_order_invoices_allow_original_refund(): void
    {
        $registry = new PaymentGatewayRegistry;
        foreach ([PaymentGatewayCode::EPAY, PaymentGatewayCode::GORIXPAY] as $gatewayKey) {
            $gateway = $this->createMock(PaymentGatewayInterface::class);
            $gateway->method('key')->willReturn($gatewayKey);
            $gateway->method('supportsRefund')->willReturn(true);
            $registry->register($gateway);
        }
        $this->app->instance(PaymentGatewayRegistry::class, $registry);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentService::class);
        $this->app->forgetInstance(UserService::class);

        $user = $this->makeUser();

        foreach ([PaymentGatewayCode::EPAY, PaymentGatewayCode::GORIXPAY] as $gateway) {
            $invoice = $this->makeInvoice($user, ['service_id' => null]);
            $payment = Payment::query()->create([
                'payment_no' => Payment::generatePaymentNo(),
                'user_id' => (int) $user->id,
                'invoice_id' => (int) $invoice->id,
                'gateway' => $gateway,
                'gateway_key' => $gateway,
                'trade_no' => 'TRD'.strtoupper(bin2hex(random_bytes(4))),
                'amount' => '20.00',
                'status' => PaymentStatus::SUCCESS,
                'paid_at' => now(),
                'callback_raw' => [],
            ]);
            $this->createdPaymentIds[] = (int) $payment->id;

            $actions = $this->resolveRefundActions($invoice->fresh(['service', 'order', 'payments']));
            $this->assertTrue($actions['can_balance']);
            $this->assertTrue($actions['can_original'], "{$gateway} 订单账单应允许原路退款");
            $this->assertSame('', $actions['blocked_reason']);
        }
    }

    private function resolveRefundActions(Invoice $invoice): array
    {
        $service = app(UserService::class);
        $reflection = new \ReflectionClass($service);

        $summaryMethod = $reflection->getMethod('buildInvoicePaymentSummary');
        $summaryMethod->setAccessible(true);
        $actionsMethod = $reflection->getMethod('resolveInvoiceRefundActions');
        $actionsMethod->setAccessible(true);

        return (array) $actionsMethod->invoke(
            $service,
            $invoice->loadMissing(['service', 'order', 'payments']),
            $summaryMethod->invoke($service, $invoice),
        );
    }

    private function makeUser(): User
    {
        $suffix = bin2hex(random_bytes(3));
        $user = User::query()->create([
            'email' => "balance-refund-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '139'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $this->createdUserIds[] = (int) $user->id;

        return $user;
    }

    private function makeInvoice(User $user, array $overrides = []): Invoice
    {
        $invoice = Invoice::query()->create(array_merge([
            'invoice_no' => 'INVTEST'.bin2hex(random_bytes(4)),
            'user_id' => (int) $user->id,
            'type' => 'new',
            'amount' => '20.00',
            'paid_amount' => '20.00',
            'status' => 1,
            'paid_at' => now(),
            'service_id' => null,
        ], $overrides));
        $this->createdInvoiceIds[] = (int) $invoice->id;

        return $invoice;
    }

    private function makeService(User $user): int
    {
        $product = Product::query()->create([
            'name' => 'refund-probe-'.bin2hex(random_bytes(3)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '20.00'],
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
            'name' => 'refund-svc-'.bin2hex(random_bytes(3)),
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => 1,
            'provision_data' => [],
        ]);

        $this->createdProductIds[] = (int) $product->id;
        $this->createdServiceIds[] = (int) $service->id;

        return (int) $service->id;
    }
}
