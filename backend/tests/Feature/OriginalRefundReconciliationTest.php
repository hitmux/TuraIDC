<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CouponService;
use App\Services\Finance\FinanceDocumentService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use App\Services\User\UserService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\TestPaymentGateway;
use Tests\TestCase;

class OriginalRefundReconciliationTest extends TestCase
{
    public function test_gateway_exception_is_persisted_unknown_and_both_refund_channels_are_blocked(): void
    {
        [$user, $order, $invoice, $payment] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway(['refund' => new \RuntimeException('uncertain transport')]);
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $this->assertSame('unknown', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '未核对');
        $this->assertBusinessFailure(fn () => $service->refundInvoiceToBalance($user, $invoice), '未核对');
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame('retained', data_get($payment->fresh()->callback_raw, 'ordinary_callback'));
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame('0.00', $user->fresh()->balance);
    }

    public function test_gateway_success_then_landing_failure_is_reconciled_once_without_another_gateway_call(): void
    {
        [, $order, $invoice, $payment] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway();
        $service = $this->payments($gateway);
        $active = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$active): void {
            if ($active && str_starts_with(strtolower($sql), 'update `payments`') && str_contains($sql, '`status`')) {
                $active = false;
                throw new \RuntimeException('synthetic landing failure');
            }
        });
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $this->assertSame('unknown', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertSame('landing_exception', data_get($payment->fresh()->callback_raw, 'original_refund.unknown_reason'));
        $this->assertSame('25.00', data_get($payment->fresh()->callback_raw, 'original_refund.gateway_result.refund_fee'));
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertBusinessFailure(fn () => $service->reconcileOriginalRefund($payment->id, 'failed', 'contradicts known gateway result'), '不能登记为未退款');
        app()->instance(PaymentService::class, $service);
        $this->artisan('finance:reconcile-original-refund', ['payment_id' => $payment->id, '--outcome' => 'success', '--evidence' => 'isolated fixture: refund verified'])
            ->assertExitCode(0);
        $this->artisan('finance:reconcile-original-refund', ['payment_id' => $payment->id, '--outcome' => 'success', '--evidence' => 'second verification'])
            ->assertExitCode(0);
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame('completed', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertSame('isolated fixture: refund verified', data_get($payment->fresh()->callback_raw, 'original_refund.resolution.evidence'));
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);
        $this->assertBusinessFailure(fn () => $service->reconcileOriginalRefund($payment->id, 'failed', 'cannot reverse completed'), '不能改为失败');
    }

    public function test_manual_failure_requires_evidence_and_preserves_history_when_explicitly_resubmitted(): void
    {
        [, $order, , $payment] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway(['refund' => new \RuntimeException('uncertain transport')]);
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $claim = data_get($payment->fresh()->callback_raw, 'original_refund.claim_id');
        $this->assertBusinessFailure(fn () => $service->reconcileOriginalRefund($payment->id, 'failed', "\n\0"), '证据');
        $service->reconcileOriginalRefund($payment->id, 'failed', "<b>checked no refund</b>\nprovider ledger");
        $successGateway = $this->makeFakePaymentGateway();
        $this->payments($successGateway)->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order);
        $raw = $payment->fresh()->callback_raw;
        $this->assertSame('completed', data_get($raw, 'original_refund.state'));
        $this->assertNotSame($claim, data_get($raw, 'original_refund.claim_id'));
        $this->assertSame($claim, data_get($raw, 'original_refund.history.0.claim_id'));
        $this->assertSame('failed', data_get($raw, 'original_refund.history.0.state'));
        $this->assertSame('checked no refund provider ledger', data_get($raw, 'original_refund.history.0.resolution.evidence'));
        $this->assertSame('retained', data_get($raw, 'ordinary_callback'));
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(1, $successGateway->countCalls('refund'));
    }

    public function test_claim_is_committed_before_external_call_and_cache_expiry_cannot_duplicate_it(): void
    {
        [$user, $order, $invoice, $payment] = $this->paidFixture();
        $service = null;
        $gateway = $this->makeFakePaymentGateway(['refund' => function () use (&$service, $user, $order, $invoice, $payment): array {
            $this->assertSame(0, DB::transactionLevel());
            config(['database.connections.refund_claim_probe' => config('database.connections.mysql')]);
            try {
                $raw = DB::connection('refund_claim_probe')->table('payments')->where('id', $payment->id)->value('callback_raw');
                $this->assertSame('processing', data_get(json_decode($raw, true), 'original_refund.state'));
            } finally {
                DB::purge('refund_claim_probe');
            }
            Cache::lock('lock:refund:invoice:'.$invoice->id)->forceRelease();
            $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '未核对');
            $this->assertBusinessFailure(fn () => $service->refundInvoiceToBalance($user, $invoice), '未核对');
            $this->assertBusinessFailure(fn () => $service->reconcileOriginalRefund($payment->id, 'failed', 'still in flight'), '租约');

            return ['refund_fee' => '25.00'];
        }]);
        $service = $this->payments($gateway);
        $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order);
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame('completed', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertTrue($service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order)['already_refunded']);
        $this->assertSame(1, $gateway->countCalls('refund'));
    }

    public function test_failed_unknown_write_keeps_processing_blocked_until_explicit_reconciliation(): void
    {
        [, $order, , $payment] = $this->paidFixture();
        $remainingFailures = 0;
        $gateway = $this->makeFakePaymentGateway(['refund' => function () use (&$remainingFailures): array {
            $remainingFailures = 2;

            return ['refund_fee' => '25.00'];
        }]);
        $service = $this->payments($gateway);
        DB::connection()->beforeExecuting(function (string $sql) use (&$remainingFailures): void {
            if ($remainingFailures > 0 && str_starts_with(strtolower($sql), 'update `payments`')) {
                $remainingFailures--;
                throw new \RuntimeException('synthetic database outage');
            }
        });
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $this->assertSame('processing', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '未核对');
        $this->expireLease($payment);
        $rows = $service->inspectOriginalRefunds($payment->id);
        $this->assertSame('unknown', $rows[0]['state']);
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '未核对');
        $this->assertSame(1, $gateway->countCalls('refund'));
        $service->reconcileOriginalRefund($payment->id, 'failed', 'verified original request made no refund');
        $this->assertSame('failed', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
    }

    public function test_slow_response_cannot_overwrite_manual_failure(): void
    {
        [, $order, , $payment] = $this->paidFixture();
        $service = null;
        $gateway = $this->makeFakePaymentGateway(['refund' => function () use (&$service, $payment): array {
            $this->expireLease($payment);
            $service->reconcileOriginalRefund($payment->id, 'failed', 'operator has verified no completed refund');

            return ['refund_fee' => '25.00'];
        }]);
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $this->assertSame('failed', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->fresh()->status);
        $this->assertSame(1, $gateway->countCalls('refund'));
    }

    public function test_slow_response_cannot_overwrite_a_new_claim_after_manual_resolution(): void
    {
        [, $order, $invoice, $payment] = $this->paidFixture();
        $service = null;
        $newGateway = $this->makeFakePaymentGateway();
        $oldClaim = null;
        $gateway = $this->makeFakePaymentGateway(['refund' => function () use (&$service, &$oldClaim, $newGateway, $payment, $invoice, $order): array {
            $oldClaim = data_get($payment->fresh()->callback_raw, 'original_refund.claim_id');
            $this->expireLease($payment);
            $service->reconcileOriginalRefund($payment->id, 'failed', 'operator verified original attempt has no refund');
            Cache::lock('lock:refund:invoice:'.$invoice->id)->forceRelease();
            $this->payments($newGateway)->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order);

            return ['refund_fee' => '25.00'];
        }]);
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $raw = $payment->fresh()->callback_raw;
        $this->assertSame('completed', data_get($raw, 'original_refund.state'));
        $this->assertNotSame($oldClaim, data_get($raw, 'original_refund.claim_id'));
        $this->assertSame($oldClaim, data_get($raw, 'original_refund.history.0.claim_id'));
        $this->assertSame('failed', data_get($raw, 'original_refund.history.0.state'));
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(1, $newGateway->countCalls('refund'));
    }

    public function test_changed_invoice_binding_after_external_call_stays_unknown(): void
    {
        [$user, $order, $invoice, $payment] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway(['refund' => function () use ($invoice): array {
            $invoice->forceFill(['order_id' => null])->save();

            return ['refund_fee' => '25.00'];
        }]);
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order), '待核对');
        $this->assertSame('unknown', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertSame(OrderStatus::PAID, (int) $order->fresh()->status);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertBusinessFailure(fn () => $service->refundInvoiceToBalance($user, $invoice), '未核对');
        $this->assertSame(1, $gateway->countCalls('refund'));
    }

    public function test_balance_refund_sees_new_claim_even_when_an_outer_transaction_has_an_old_snapshot(): void
    {
        [$user, , $invoice, $payment] = $this->paidFixture();
        $service = $this->payments($this->makeFakePaymentGateway());
        config(['database.connections.refund_snapshot_probe' => config('database.connections.mysql')]);
        try {
            DB::transaction(function () use ($service, $user, $invoice, $payment): void {
                DB::table('payments')->where('id', $payment->id)->value('callback_raw');
                $raw = $payment->callback_raw;
                $raw['original_refund'] = ['state' => 'processing'];
                $probe = DB::connection('refund_snapshot_probe');
                $probe->table('payments')->where('id', $payment->id)->update(['callback_raw' => json_encode($raw)]);
                $probe->table('payment_callbacks')->where('payment_id', $payment->id)->where('callback_type', 'payment')->update(['payload_json' => json_encode($raw)]);
                $this->assertBusinessFailure(fn () => $service->refundInvoiceToBalance($user, $invoice), '未核对');
            });
        } finally {
            DB::purge('refund_snapshot_probe');
        }
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
    }

    public function test_legacy_completed_refund_without_claim_remains_idempotent(): void
    {
        [, $order, $invoice, $payment] = $this->paidFixture();
        $order->forceFill(['status' => OrderStatus::REFUNDED])->save();
        $invoice->forceFill(['status' => InvoiceStatus::REFUNDED])->save();
        $payment->forceFill(['status' => PaymentStatus::REFUNDED, 'callback_raw' => ['refund' => ['refund_amount' => '25.00']]])->save();
        $gateway = $this->makeFakePaymentGateway();
        $service = $this->payments($gateway);
        $service->syncProjection($payment);
        $this->assertTrue($service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order)['already_refunded']);
        $this->assertSame(0, $gateway->countCalls('refund'));
    }

    public function test_outer_transaction_cannot_issue_an_uncommitted_refund_claim(): void
    {
        [, $order] = $this->paidFixture();
        $gateway = $this->makeFakePaymentGateway();
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => DB::transaction(fn () => $service->refundOrderByGateway(PaymentGatewayCode::ALIPAY, $order)), '独立事务');
        $this->assertSame(0, $gateway->countCalls('refund'));
    }

    public function test_late_recharge_refund_reserves_cash_and_releases_it_only_after_confirmed_failure(): void
    {
        [$user, $invoice, $payment] = $this->rechargeFixture();
        $gateway = $this->makeFakePaymentGateway(['refund' => new \RuntimeException('uncertain transport')]);
        $service = $this->payments($gateway);
        $this->assertBusinessFailure(fn () => $service->refundRechargeByGateway($invoice), '待核对');
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame('unknown', data_get($payment->fresh()->callback_raw, 'original_refund.state'));
        $this->assertBusinessFailure(fn () => $service->refundRechargeByGateway($invoice), '未核对');
        $this->assertBusinessFailure(fn () => $service->refundInvoiceToBalance($user, $invoice), '充值款');
        $this->assertSame(1, $gateway->countCalls('refund'));

        $service->reconcileOriginalRefund($payment->id, 'failed', 'fixture confirms no refund');
        $service->reconcileOriginalRefund($payment->id, 'failed', 'replay');
        $this->assertSame('25.00', $user->fresh()->balance);

        $request = data_get($payment->fresh()->callback_raw, 'original_refund.request_no');
        $success = $this->payments($this->makeFakePaymentGateway(['refund' => ['refund_fee' => '25.00']]));
        $result = $success->refundRechargeByGateway($invoice);
        $this->assertSame($request, $result['refund']['out_request_no']);
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertTrue($success->refundRechargeByGateway($invoice)['already_refunded']);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(1, Refund::query()->where('invoice_id', $invoice->id)->count());
        $this->assertDatabaseHas('recharge_records', [
            'refund_id' => $result['refund_id'],
            'amount' => '-25.00',
            'entry_type' => 'refund_offset',
        ]);
    }

    public function test_admin_user_refund_entry_resolves_the_late_credited_payment(): void
    {
        [$user, $invoice, $payment] = $this->rechargeFixture();
        $gateway = $this->makeFakePaymentGateway(['refund' => ['refund_fee' => '25.00']]);
        app()->instance(PaymentService::class, $this->payments($gateway));
        $result = app(UserService::class)->refundInvoice($user, $invoice->id, ['refund_method' => 'original']);
        $this->assertSame(1, $gateway->countCalls('refund'));
        $this->assertSame(PaymentStatus::REFUNDED, (int) $payment->fresh()->status);
        foreach (['refund_id', 'refund_invoice_id', 'recharge_record_id'] as $document) {
            $this->assertGreaterThan(0, (int) data_get($result, 'document_links.'.$document));
        }
    }

    public function test_recharge_with_spent_cash_requires_manual_verification_without_gateway_call(): void
    {
        [$user, $invoice, $payment] = $this->rechargeFixture();
        $user->forceFill(['balance' => '24.99'])->save();
        $gateway = $this->makeFakePaymentGateway();
        $this->assertBusinessFailure(fn () => $this->payments($gateway)->refundRechargeByGateway($invoice), '余额不足');
        $this->assertSame(0, $gateway->countCalls('refund'));
        $this->assertNull(data_get($payment->fresh()->callback_raw, 'original_refund'));
    }

    private function rechargeFixture(): array
    {
        $suffix = bin2hex(random_bytes(6));
        $user = User::query()->create(['email' => 'recharge-'.$suffix.'@example.test', 'password' => 'fixture', 'status' => 1]);
        $user->forceFill(['balance' => '25.00'])->save();
        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(), 'user_id' => $user->id, 'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '25.00', 'status' => PaymentStatus::SUCCESS, 'trade_no' => 'TRADE-'.$suffix,
            'callback_raw' => ['credited_to_balance' => true, 'late_recharge_credit' => true],
        ]);
        $invoice = app(InvoiceService::class)->createForRecharge($user, 25, $payment);
        $transaction = AccountTransaction::query()->create([
            'user_id' => $user->id, 'account_type' => 'cash', 'event_type' => FinanceLedgerEventType::RECHARGE,
            'change_amount' => '25.00', 'balance_after' => '25.00', 'source_type' => 'payment', 'source_id' => $payment->id,
        ]);
        app(FinanceDocumentService::class)->recordRecharge($invoice, $payment, $transaction, 'cancelled_recharge_late_credit');

        return [$user, $invoice, $payment];
    }

    private function expireLease(Payment $payment): void
    {
        $raw = (array) $payment->fresh()->callback_raw;
        $raw['original_refund']['lease_expires_at'] = now()->subMinute()->toIso8601String();
        $payment->forceFill(['callback_raw' => $raw])->save();
        app(PaymentService::class)->syncProjection($payment);
    }

    private function assertBusinessFailure(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('Expected BusinessException');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function paidFixture(): array
    {
        $suffix = bin2hex(random_bytes(6));
        $user = User::query()->create(['email' => 'refund-'.$suffix.'@example.test', 'password' => 'Fixture@123456', 'status' => 1]);
        $user->forceFill(['balance' => '0.00'])->save();
        $order = Order::query()->create(['order_no' => 'RFDO'.$suffix, 'user_id' => $user->id, 'type' => 'new', 'amount' => '25.00', 'paid_amount' => '25.00', 'discount' => '0.00', 'billing_cycle' => 'monthly', 'status' => OrderStatus::PAID]);
        $invoice = Invoice::query()->create(['invoice_no' => 'RFDI'.$suffix, 'user_id' => $user->id, 'order_id' => $order->id, 'type' => 'normal', 'amount' => '25.00', 'paid_amount' => '25.00', 'status' => InvoiceStatus::PAID, 'paid_at' => now()]);
        $payment = Payment::query()->create(['payment_no' => Payment::generatePaymentNo(), 'user_id' => $user->id, 'order_id' => $order->id, 'invoice_id' => $invoice->id, 'gateway' => PaymentGatewayCode::ALIPAY, 'amount' => '25.00', 'status' => PaymentStatus::SUCCESS, 'trade_no' => 'TRADE-'.$suffix, 'callback_raw' => ['ordinary_callback' => 'retained']]);

        // 正常支付已有结构化回执，模型会优先读取该投影，不能只覆盖旧JSON列。
        app(PaymentService::class)->syncProjection($payment);

        return [$user, $order, $invoice, $payment];
    }

    private function payments(TestPaymentGateway $gateway): PaymentService
    {
        return new PaymentService(
            $this->createMock(ProvisionService::class),
            $this->makePaymentGatewayManagerForTest($gateway),
            $this->createMock(ServiceRenewService::class),
            $this->createMock(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            $this->createMock(CouponService::class),
            new InvoiceService,
        );
    }
}
