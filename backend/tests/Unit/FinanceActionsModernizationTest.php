<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Constants\CouponStatus;
use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\UserCouponStatus;
use App\Enums\InvoiceStatusEnum;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RechargeRecord;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\Finance\Actions\AdjustUserBalanceAction;
use App\Services\Finance\Actions\CancelExpiredPendingRechargeAction;
use App\Services\Finance\Actions\ReconcileOriginalRefundAction;
use App\Services\Finance\Actions\SettleZeroAmountInvoiceAction;
use App\Services\Finance\Actions\ValidateCouponEligibilityAction;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Referral\ReferralService;
use App\Services\User\AccountService;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Finance 垂直拆解 Action 单元测试。
 *
 * 覆盖 5 个核心 Action 的强类型状态机守卫、Money 精确分值运算、
 * 幂等保护、非物理删除支付记录以及异常分支校验。
 */
class FinanceActionsModernizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_settle_zero_amount_invoice_action_settles_once_and_closes_pending_payments_without_deleting(): void
    {
        $user = $this->createTestUser('zero-action');

        $order = Order::query()->create([
            'order_no' => 'ORDZACT'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'type' => 'new',
            'amount' => '0.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'status' => OrderStatus::PENDING,
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVZACT'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '0.00',
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDay(),
        ]);

        $pendingPayment = Payment::query()->create([
            'payment_no' => 'PAYZACT'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'amount' => '0.00',
            'status' => PaymentStatus::PENDING,
        ]);

        $action = new SettleZeroAmountInvoiceAction;
        $this->assertTrue($action->needsZeroAmountSettlement($invoice));

        $paidCallbackInvocations = 0;
        $settled = $action->execute(
            $invoice,
            $user,
            ['trace_id' => 'unit-zero-trace'],
            onPaidInvoice: function (Invoice $paidInvoice, string $trace) use (&$paidCallbackInvocations): void {
                $paidCallbackInvocations++;
                $this->assertSame('free:unit-zero-trace', $trace);
                $this->assertSame(InvoiceStatusEnum::Paid->value, (int) $paidInvoice->status);
            },
        );

        $this->assertSame(InvoiceStatusEnum::Paid->value, (int) $settled->status);
        $this->assertSame(OrderStatusEnum::Paid->value, (int) $order->fresh()->status);
        $this->assertSame(1, $paidCallbackInvocations);

        // Payment 记录只改状态，不得物理删除
        $freshPayment = Payment::query()->find($pendingPayment->id);
        $this->assertInstanceOf(Payment::class, $freshPayment);
        $this->assertSame(PaymentStatusEnum::Failed->value, (int) $freshPayment->status);
        $this->assertSame('invoice_paid_zero_amount', data_get($freshPayment->callback_raw, 'closed_reason'));

        // 幂等二次调用不得再次触发履约回调
        $action->execute(
            $settled,
            $user,
            ['trace_id' => 'unit-zero-trace-2'],
            onPaidInvoice: function () use (&$paidCallbackInvocations): void {
                $paidCallbackInvocations++;
            },
        );
        $this->assertSame(1, $paidCallbackInvocations);
    }

    public function test_settle_zero_amount_invoice_action_rejects_positive_amount_invoice(): void
    {
        $user = $this->createTestUser('zero-reject');
        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVZREJ'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '12.50',
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDay(),
        ]);

        $action = new SettleZeroAmountInvoiceAction;
        $this->assertFalse($action->needsZeroAmountSettlement($invoice));

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('当前账单仍需支付，无法按 0 元收口');

        $action->execute($invoice, $user);
    }

    public function test_cancel_expired_pending_recharge_action_cancels_expired_and_keeps_active(): void
    {
        $user = $this->createTestUser('recharge-cancel');
        $ttl = CheckoutSecurityService::paymentSessionTtlSeconds();

        $expiredPayment = Payment::query()->create([
            'payment_no' => 'PAYEXP'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'amount' => '50.00',
            'status' => PaymentStatus::PENDING,
        ]);
        $expiredPayment->forceFill(['created_at' => now()->subSeconds($ttl + 120)])->save();

        $freshPayment = Payment::query()->create([
            'payment_no' => 'PAYACT'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'amount' => '30.00',
            'status' => PaymentStatus::PENDING,
        ]);

        $action = new CancelExpiredPendingRechargeAction;
        $this->assertTrue($action->isPaymentWindowExpired($expiredPayment));
        $this->assertFalse($action->isPaymentWindowExpired($freshPayment));

        $cancelledCount = $action->executeForUser((int) $user->id, [
            'reason' => 'unit_timeout',
            'actor_type' => 'system',
            'trace_id' => 'unit-cancel-trace',
        ]);

        $this->assertSame(1, $cancelledCount);
        $this->assertSame(PaymentStatusEnum::Cancelled->value, (int) $expiredPayment->fresh()->status);
        $this->assertTrue($action->isCancelledRecharge($expiredPayment->fresh()));
        $this->assertSame('unit_timeout', data_get($expiredPayment->fresh()->callback_raw, 'closed_reason'));
        $this->assertSame(PaymentStatusEnum::Pending->value, (int) $freshPayment->fresh()->status);
    }

    public function test_adjust_user_balance_action_uses_exact_money_math_and_enforces_idempotency(): void
    {
        $user = $this->createTestUser('balance-action', '0.10');
        $action = app(AdjustUserBalanceAction::class);

        $first = $action->execute($user, 0.20, '精确小数加款', [
            'idempotency_key' => 'unit-exact-money-credit',
            'operator_name' => 'unit-admin',
        ]);

        $this->assertSame('0.30', number_format(app(AccountService::class)->cashBalance($user->fresh(), true), 2, '.', ''));
        $this->assertInstanceOf(Invoice::class, $first['invoice']);
        $this->assertInstanceOf(AccountTransaction::class, $first['transaction']);
        $this->assertInstanceOf(RechargeRecord::class, $first['recharge_record']);
        $this->assertSame('0.20', (string) $first['transaction']->change_amount);

        // 同键重放返回同一批单据且不二次动账
        $replayed = $action->execute($user->fresh(), 0.20, '精确小数加款', [
            'idempotency_key' => 'unit-exact-money-credit',
            'operator_name' => 'unit-admin',
        ]);
        $this->assertSame((int) $first['invoice']->id, (int) $replayed['invoice']->id);
        $this->assertSame((int) $first['transaction']->id, (int) $replayed['transaction']->id);
        $this->assertSame('0.30', number_format(app(AccountService::class)->cashBalance($user->fresh(), true), 2, '.', ''));

        // 同键反向扣款必须拒绝
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('相反方向');
        $action->execute($user->fresh(), -0.20, '反向重放', [
            'idempotency_key' => 'unit-exact-money-credit',
        ]);
    }

    public function test_reconcile_original_refund_action_inspects_expired_lease_and_releases_cash_hold_on_failed(): void
    {
        $user = $this->createTestUser('reconcile-action', '20.00');

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVREC'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'type' => InvoiceType::RECHARGE,
            'amount' => '15.00',
            'paid_amount' => '15.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
        ]);

        $payment = Payment::query()->create([
            'payment_no' => 'PAYREC'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'trade_no' => 'TRADE-REC-01',
            'amount' => '15.00',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now(),
        ]);

        $cashHold = AccountTransaction::query()->create([
            'user_id' => (int) $user->id,
            'account_type' => 'cash',
            'event_type' => FinanceLedgerEventType::RECHARGE_REFUND,
            'change_amount' => '-15.00',
            'balance_after' => '20.00',
            'source_type' => 'payment',
            'source_id' => (int) $payment->id,
            'origin_type' => 'payment',
            'origin_id' => (int) $payment->id,
            'remark' => '充值原路退款冻结',
        ]);

        $claimId = 'claim-'.bin2hex(random_bytes(4));
        $requestNo = 'REFREQ-'.strtoupper(bin2hex(random_bytes(4)));

        $payment->forceFill([
            'callback_raw' => [
                'original_refund' => [
                    'state' => 'processing',
                    'claim_id' => $claimId,
                    'request_no' => $requestNo,
                    'lease_expires_at' => now()->subMinutes(10)->toIso8601String(),
                    'snapshot' => [
                        'payment_id' => (int) $payment->id,
                        'invoice_id' => (int) $invoice->id,
                        'order_id' => 0,
                        'claim_id' => $claimId,
                        'out_request_no' => $requestNo,
                        'refund_amount' => 15.00,
                        'cash_hold_id' => (int) $cashHold->id,
                    ],
                ],
            ],
        ])->save();

        $referralService = $this->createMock(ReferralService::class);
        $referralService->expects($this->once())
            ->method('releaseHeldRewardAfterFailedRefund')
            ->with(null, 'refund:reconcile:failed:'.(int) $payment->id);

        $action = new ReconcileOriginalRefundAction(app(AccountService::class), $referralService);

        // inspect 会自动把租约过期的 processing 推进为 unknown
        $inspected = $action->inspect((int) $payment->id);
        $this->assertCount(1, $inspected);
        $this->assertSame('unknown', $inspected[0]['state']);

        // 人工登记 failed 后释放冻结余额并记录流水
        $reconciled = $action->reconcile((int) $payment->id, 'failed', '<b>人工核对无退款</b>');
        $this->assertSame('failed', $reconciled['state']);
        $this->assertSame('35.00', number_format(app(AccountService::class)->cashBalance($user->fresh(), true), 2, '.', ''));
        $this->assertSame('人工核对无退款', data_get($payment->fresh()->callback_raw, 'original_refund.resolution.evidence'));
    }

    public function test_validate_coupon_eligibility_action_calculates_exact_money_discounts_and_validates_rules(): void
    {
        $action = new ValidateCouponEligibilityAction;

        // 折扣券：29.99 元打 85 折 -> 减免 15% = 4.4985 -> half-up 4.50，折后 25.49
        $percentageCoupon = new Coupon([
            'discount_type' => 'percentage',
            'discount_value' => '85.00',
            'max_discount_amount' => null,
        ]);
        $discount = $action->calculateDiscount($percentageCoupon, Money::fromYuan('29.99'));
        $this->assertSame('4.50', $discount->toYuanString());
        $this->assertSame('25.49', $action->calculateFinalAmount(Money::fromYuan('29.99'), $discount)->toYuanString());

        // 满减券超出订单金额时保留最低 0.01 元应付额
        $fixedCoupon = new Coupon([
            'discount_type' => 'fixed',
            'discount_value' => '100.00',
            'max_discount_amount' => null,
        ]);
        $cappedDiscount = $action->calculateDiscount($fixedCoupon, Money::fromYuan('10.00'));
        $this->assertSame('9.99', $cappedDiscount->toYuanString());
        $this->assertSame('0.01', $action->calculateFinalAmount(Money::fromYuan('10.00'), $cappedDiscount)->toYuanString());

        // 折扣封顶 max_discount_amount 生效
        $cappedPercentageCoupon = new Coupon([
            'discount_type' => 'percentage',
            'discount_value' => '50.00',
            'max_discount_amount' => '12.00',
        ]);
        $this->assertSame('12.00', $action->calculateDiscount($cappedPercentageCoupon, Money::fromYuan('100.00'))->toYuanString());

        // 归一化规则
        $this->assertSame([10, 20], $action->normalizeProductIds(['group-1', '10', 20, 10, 0, -5]));
        $this->assertTrue($action->isScopeAllowedForOrderType('recurring', 'new'));
        $this->assertTrue($action->isScopeAllowedForOrderType('recurring', 'renew'));
        $this->assertFalse($action->isScopeAllowedForOrderType('renew', 'new'));
        $this->assertFalse($action->isScopeAllowedForOrderType('first_month', 'renew'));
    }

    public function test_validate_coupon_eligibility_action_evaluates_owned_coupon_payload_and_threshold(): void
    {
        $user = $this->createTestUser('coupon-eval');
        $suffix = bin2hex(random_bytes(4));

        $product = Product::query()->create([
            'name' => 'Eval Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '50.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        $coupon = Coupon::query()->create([
            'name' => 'Eval Coupon '.$suffix,
            'code' => 'EVAL'.strtoupper($suffix),
            'distribution_type' => 'public',
            'discount_scope' => 'first_month',
            'discount_type' => 'percentage',
            'discount_value' => '80.00',
            'min_amount' => '30.00',
            'max_discount_amount' => '15.00',
            'billing_cycles' => ['monthly'],
            'product_ids' => [(int) $product->id],
            'used_count' => 0,
            'status' => CouponStatus::ACTIVE,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);

        $userCoupon = UserCoupon::query()->create([
            'coupon_id' => (int) $coupon->id,
            'user_id' => (int) $user->id,
            'receive_type' => 'claim',
            'status' => UserCouponStatus::OWNED,
            'claimed_at' => now(),
        ]);
        $userCoupon->setRelation('coupon', $coupon);

        $action = new ValidateCouponEligibilityAction;
        $payload = $action->evaluate(
            $userCoupon,
            $product,
            'monthly',
            50.00,
            (int) $user->id,
            'new',
            null,
            fn (Coupon $item): array => [(int) $product->id => '测试云服务器'],
        );

        $this->assertSame('10.00', $payload['discount_amount']);
        $this->assertSame('40.00', $payload['final_amount']);
        $this->assertSame('测试云服务器', $payload['product_scope_text']);
        $this->assertSame('8 折优惠', $payload['discount_label']);

        // 低于最低消费门槛时拒绝
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('未达到优惠券最低消费门槛');
        $action->evaluate($userCoupon, $product, 'monthly', 29.99, (int) $user->id, 'new');
    }

    public function test_adjust_user_balance_rejects_sub_cent_zero_amount(): void
    {
        $user = $this->createTestUser('subcent-adjust', '10.00');
        $action = app(AdjustUserBalanceAction::class);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('调整金额不能为 0');

        $action->execute($user, 0.004, '亚分值测试', [
            'idempotency_key' => 'subcent-'.bin2hex(random_bytes(6)),
        ]);
    }

    public function test_cancel_expired_pending_recharge_parses_string_created_at(): void
    {
        $payment = new Payment;
        $payment->setRawAttributes(['created_at' => '2020-01-01 00:00:00']);

        $action = app(CancelExpiredPendingRechargeAction::class);
        $deadline = $action->paymentDeadline($payment);

        $this->assertSame(2020, $deadline->year);
        $this->assertTrue($action->isPaymentWindowExpired($payment));
    }

    private function createTestUser(string $prefix, string $balance = '0.00'): User
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => $prefix.'-'.$suffix.'@example.com',
            'password' => bin2hex(random_bytes(8)),
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        if ($balance !== '0.00') {
            $user->forceFill(['balance' => $balance])->save();
            app(AccountService::class)->setCashBalance($user, (float) $balance);
        }

        return $user->fresh() ?? $user;
    }
}
