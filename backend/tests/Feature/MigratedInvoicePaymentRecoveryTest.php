<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Exceptions\BusinessException;
use App\Jobs\ProcessPaidOrderFulfillmentJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Automation\InvoiceCleanupAutomationService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Order\OrderService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Support\StockReservation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MigratedInvoicePaymentRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_original_order_without_invoice_does_not_cancel_reserve_or_collect(): void
    {
        [, , $user] = $this->makeInvoice('10.00', 'verified');
        Setting::setValue('automation', 'pending_order_cleanup_enabled', true);
        $order = Order::query()->forceCreate([
            'order_no' => Order::generateOrderNo(),
            'user_id' => $user->id,
            'type' => 'new',
            'amount' => '25.00',
            'status' => OrderStatus::PENDING,
            'created_at' => now()->subDays(14),
            'config_snapshot' => [
                'legacy' => ['source_status' => 'Active', 'payment_review_pending' => true],
                'stock_reserved' => 0,
            ],
        ]);

        $orders = app(OrderService::class);
        $this->assertFalse(StockReservation::countsAsOpen($order, 0));
        $this->assertSame(OrderStatus::PENDING, (int) $orders->cancelExpiredPendingOrder($order)->status);
        try {
            $orders->cancel($order);
            $this->fail('缺原票订单必须维持待核');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('历史订单仍在对账', $exception->getMessage());
        }
        try {
            app(PaymentService::class)->payOrderByBalance($order, $user);
            $this->fail('缺原票订单不能再次扣款');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('历史订单仍在对账', $exception->getMessage());
        }
        $this->assertSame(OrderStatus::PENDING, (int) $order->refresh()->status);
        $this->assertSame('100.00', number_format((float) $user->fresh()->balance, 2, '.', ''));
    }

    public function test_verified_legacy_invoice_gets_a_new_session_without_changing_its_age(): void
    {
        [$invoice, $order, $user] = $this->makeInvoice('10.00', 'verified');
        $invoice->update(['paid_amount' => '2.00']);
        $createdAt = $invoice->created_at->toDateTimeString();
        $checkout = app(CheckoutService::class);
        $security = app(CheckoutSecurityService::class);

        $this->assertSame(0, $checkout->cancelExpiredUnpaidInvoicesForUser((int) $user->id));
        $first = $security->issueInvoicePaymentSession($invoice, (int) $user->id);
        $this->assertNotEmpty($first['session_token']);
        $this->assertSame('8.00', $security->assertInvoicePaymentSessionToken(
            $first['session_token'], $invoice, (int) $user->id
        )['payable_amount']);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(6));
        try {
            $renewed = $security->issueInvoicePaymentSession($invoice, (int) $user->id);
            $this->assertNotSame($first['session_token'], $renewed['session_token']);
            $this->assertGreaterThan($first['expires_at'], $renewed['expires_at']);
            $this->expectException(BusinessException::class);
            $security->assertInvoicePaymentSessionToken($first['session_token'], $invoice, (int) $user->id);
        } finally {
            CarbonImmutable::setTestNow();
            $this->assertSame($createdAt, $invoice->fresh()->created_at->toDateTimeString());
            $this->assertSame(OrderStatus::PENDING, (int) $order->fresh()->status);
        }
    }

    public function test_original_pending_attempt_blocks_another_payment_until_reconciled(): void
    {
        [$invoice, , $user] = $this->makeInvoice('10.00', 'verified');
        $this->app->instance(PaymentGatewayManager::class, $this->makePaymentGatewayManagerForTest());
        $payments = app(PaymentService::class);
        $payment = $payments->payByAlipay($invoice, $user);
        $tender = Payment::query()->where('payment_no', $payment['payment_no'])->firstOrFail();
        $tender->forceFill(['created_at' => now()->subMinutes(10)])->save();

        try {
            $payments->payByAlipay($invoice, $user);
            $this->fail('历史账单有未确认的支付时不得创建新尝试');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('原支付正在对账', $exception->getMessage());
        }
        $this->assertSame(1, Payment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(PaymentStatus::PENDING, (int) $tender->refresh()->status);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
    }

    public function test_verified_gateway_confirmation_of_no_capture_releases_old_payment_attempt(): void
    {
        [$invoice, , $user] = $this->makeInvoice('10.00', 'verified');
        $gateway = $this->makeFakePaymentGateway([
            'query' => static fn (string $number): array => [
                'out_trade_no' => $number,
                'trade_no' => 'closed-'.$number,
                'trade_status' => 'TRADE_CLOSED',
                'total_amount' => '7.00',
                'buyer_pay_amount' => '0.00',
            ],
        ]);
        $this->app->instance(PaymentGatewayManager::class, $this->makePaymentGatewayManagerForTest($gateway));
        $payments = app(PaymentService::class);
        $payment = $payments->payByBalanceAndAlipay($invoice, $user, 3);
        $tender = Payment::query()->where('payment_no', $payment['payment_no'])->firstOrFail();
        $tender->forceFill(['created_at' => now()->subMinutes(10)])->save();

        try {
            $payments->payByAlipay($invoice->fresh(), $user);
            $this->fail('预扣余额退回后必须刷新待付金额');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('待付金额已更新', $exception->getMessage());
        }

        $fresh = $payments->payByAlipay($invoice->fresh(), $user);
        $this->assertNotSame($payment['payment_no'], $fresh['payment_no']);
        $this->assertSame('10.00', $fresh['amount']);
        $this->assertSame('0.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame('100.00', number_format((float) $user->fresh()->balance, 2, '.', ''));
        $this->assertSame(PaymentStatus::CANCELLED, (int) $tender->refresh()->status);
    }

    public function test_historical_recharge_cannot_be_settled_as_an_ordinary_invoice(): void
    {
        [$invoice, , $user] = $this->makeInvoice('10.00', 'verified', 'recharge');

        $this->assertTrue($invoice->requiresPaymentReconciliation());
        $this->assertEmpty(app(CheckoutSecurityService::class)
            ->issueInvoicePaymentSession($invoice, (int) $user->id)['session_token']);

        $this->expectExceptionMessage('历史交易仍在对账');
        app(PaymentService::class)->payByBalance($invoice, $user);
    }

    public function test_disabling_cleanup_still_settles_zero_and_keeps_unreconciled_receivables_frozen(): void
    {
        Setting::setValue('automation', 'pending_order_cleanup_enabled', '0');
        [$ordinary] = $this->makeInvoice('10.00');
        [$zero] = $this->makeInvoice('0.00');
        [$unreconciled, , $user] = $this->makeInvoice('0.00', 'needs_reconciliation');

        $summary = app(InvoiceCleanupAutomationService::class)->handle();

        $this->assertSame(0, $summary['invoices_cancelled']);
        $this->assertSame(0, $summary['orders_cancelled']);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $ordinary->fresh()->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $zero->fresh()->status);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $unreconciled->fresh()->status);
        $this->assertEmpty(app(CheckoutSecurityService::class)
            ->issueInvoicePaymentSession($unreconciled, (int) $user->id)['session_token']);

        $this->expectExceptionMessage('历史交易仍在对账');
        app(PaymentService::class)->payByBalance($unreconciled, $user);
    }

    public static function paymentEntrances(): array
    {
        return [
            '余额' => ['balance', 'new'],
            '订单余额' => ['order_balance', 'renew'],
            '零元' => ['zero', 'new'],
            '第三方回调' => ['callback', 'new'],
            '主动查单' => ['query', 'renew'],
            '混合后回调' => ['mixed', 'new'],
        ];
    }

    #[DataProvider('paymentEntrances')]
    public function test_paid_invoice_retains_unique_work_if_initial_dispatch_is_interrupted(string $entrance, string $type): void
    {
        $amount = $entrance === 'zero' ? '0.00' : '10.00';
        [$invoice, $order, $user] = $this->makeInvoice($amount, 'verified', $type);
        $fake = $this->makeFakePaymentGateway([
            'query' => static fn (string $number): array => [
                'out_trade_no' => $number,
                'trade_no' => 'remote-'.$number,
                'trade_status' => 'TRADE_SUCCESS',
                'total_amount' => '10.00',
            ],
        ]);
        $this->app->instance(PaymentGatewayManager::class, $this->makePaymentGatewayManagerForTest($fake));
        $this->mock(PaidOrderBusinessFlowDispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatchPaidInvoice')->once()
                ->andThrow(new RuntimeException('模拟支付提交后、派发前中断'));
        });
        $service = app(PaymentService::class);
        $payment = match ($entrance) {
            'mixed' => $service->payByBalanceAndAlipay($invoice, $user, 3)['payment_no'],
            'query', 'callback' => $service->payByAlipay($invoice, $user)['payment_no'],
            default => null,
        };
        $notification = [
            'app_id' => 'test-app-id',
            'out_trade_no' => $payment,
            'trade_no' => 'remote-'.$payment,
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => $entrance === 'mixed' ? '7.00' : $amount,
        ];

        try {
            match ($entrance) {
                'balance' => $service->payByBalance($invoice, $user),
                'order_balance' => $service->payOrderByBalance($order, $user),
                'zero' => $service->settleZeroAmountInvoice($invoice, $user),
                'query' => $service->queryAlipayStatus(Payment::query()->where('payment_no', $payment)->firstOrFail()),
                'mixed' => $service->handleAlipayNotify($notification),
                'callback' => $service->handleGatewayNotify(PaymentGatewayCode::ALIPAY, $notification),
            };
            $this->fail('应模拟首次履约派发失败');
        } catch (RuntimeException $exception) {
            $this->assertSame('模拟支付提交后、派发前中断', $exception->getMessage());
        }

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->refresh()->status);
        $this->assertSame($amount, (string) $invoice->paid_amount);
        $this->assertTrue(data_get($invoice->config_snapshot, 'fulfillment_pending'));
        $this->assertSame($type, data_get($invoice->config_snapshot, 'fulfillment_type'));
        if ($payment) {
            $this->assertTrue($service->handleAlipayNotify($notification));
            $this->assertSame(1, Payment::query()->where('invoice_id', $invoice->id)
                ->where('status', PaymentStatus::SUCCESS)->count());
        }
        $this->assertSame(match ($entrance) {
            'balance', 'order_balance' => '90.00',
            'mixed' => '97.00',
            default => '100.00',
        }, number_format((float) $user->fresh()->balance, 2, '.', ''));

        $invoice->update(['paid_at' => now()->subMinute()]);
        Queue::fake();
        $summary = $service->recoverPaidInvoiceFulfillments();
        $this->assertGreaterThanOrEqual(1, $summary['fulfillment_dispatch_requested']);
        $this->assertCount(1, Queue::pushed(
            ProcessPaidOrderFulfillmentJob::class,
            fn ($job) => $job->orderId === (int) $order->id
        ));
    }

    /** @return array{Invoice, Order, User} */
    private function makeInvoice(string $amount, ?string $migrationState = null, string $type = 'new'): array
    {
        $suffix = bin2hex(random_bytes(5));
        $user = User::query()->create([
            'email' => 'migration-payment-'.$suffix.'@example.test',
            'nickname' => '合成支付用户',
            'password' => 'test-only-'.$suffix,
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $user->forceFill(['balance' => '100.00'])->save();
        $order = Order::query()->create([
            'order_no' => 'MPORD'.$suffix,
            'user_id' => $user->id,
            'type' => $type,
            'amount' => $amount,
            'paid_amount' => '0.00',
            'status' => OrderStatus::PENDING,
            'billing_cycle' => 'monthly',
        ]);
        $order->forceFill(['created_at' => now()->subDays(14)])->save();
        $invoice = Invoice::query()->create([
            'invoice_no' => 'MPINV'.$suffix,
            'user_id' => $user->id,
            'order_id' => $order->id,
            'type' => $type,
            'amount' => $amount,
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
            'billing_cycle' => 'monthly',
            'due_date' => now()->addDay(),
            'config_snapshot' => $migrationState ? [
                'legacy' => ['source_status' => 'Unpaid'],
                'migration_payment_state' => $migrationState,
            ] : [],
        ]);

        $invoice->forceFill(['created_at' => now()->subDays(14)])->save();

        return [$invoice, $order, $user];
    }
}
