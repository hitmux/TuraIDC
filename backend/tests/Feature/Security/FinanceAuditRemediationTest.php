<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

require_once dirname(__DIR__, 3).'/plugins/addons/auto_refund/tests/Support/InstallsAutoRefundAddon.php';
require_once dirname(__DIR__, 3).'/plugins/gateways/demo_pay/lib/DemoPayService.php';
require_once dirname(__DIR__, 3).'/plugins/servers/zjmf_finance/lib/ZjmfProvisionService.php';
require_once dirname(__DIR__, 3).'/plugins/servers/zjmf_finance/lib/ZjmfFinanceTransport.php';
require_once dirname(__DIR__, 3).'/plugins/servers/zjmf_finance/lib/ZjmfUpstreamResponse.php';

use App\Constants\CouponStatus;
use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Constants\UserCouponStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ReferralReward;
use App\Models\ReferralWithdrawal;
use App\Models\Refund;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\ClientServiceConsole\ServiceTrafficPackageService;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Finance\FinanceDocumentService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\Data\PaymentPrecreateRequest;
use App\Services\Integrations\Payments\Data\PaymentPrecreateResult;
use App\Services\Integrations\Payments\Data\PaymentQueryResult;
use App\Services\Integrations\Payments\Data\PaymentRefundRequest;
use App\Services\Integrations\Payments\Data\PaymentRefundResult;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Payments\PaymentGatewayRegistry;
use App\Services\Order\OrderService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use App\Services\User\AccountService;
use App\Services\User\UserService;
use App\Support\ProductConfigOptionPresenter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\Support\InstallsAutoRefundAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AutoRefund\Models\AutoRefundApplication;
use TuraIDC\Plugins\Addons\AutoRefund\Models\AutoRefundProductRule;
use TuraIDC\Plugins\Addons\AutoRefund\Services\AutoRefundPolicy;
use TuraIDC\Plugins\Addons\AutoRefund\Services\AutoRefundService;
use TuraIDC\Plugins\Gateways\DemoPay\Lib\DemoPayService;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfProvisionService;

/**
 * 财务、支付、订单、优惠券、退款与续费审计修复回归测试。
 */
class FinanceAuditRemediationTest extends TestCase
{
    use DatabaseTransactions;
    use InstallsAutoRefundAddon;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    // ─────────────────────────── SEC-C1 ───────────────────────────

    public function test_sec_c1_refunded_payment_notify_and_query_never_recredit_balance(): void
    {
        [$user, $order, $invoice] = $this->makeUserOrderInvoice('secc1', '88.00', InvoiceStatus::REFUNDED, OrderStatus::REFUNDED);
        $invoice->forceFill(['created_at' => now()->subDays(3)])->save();

        $payment = $this->makePayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '88.00', PaymentStatus::REFUNDED);
        $balanceBefore = (float) $user->fresh()->balance;

        $alipay = $this->makeFakeGateway(PaymentGatewayCode::ALIPAY);
        $paymentService = $this->makePaymentServiceWithGateway($alipay);

        $accepted = $paymentService->handleAlipayNotify([
            'out_trade_no' => $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'ALI-REPLAY-1',
            'total_amount' => '88.00',
            'app_id' => 'test_app',
        ]);

        $this->assertTrue($accepted);
        $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
        $this->assertSame(PaymentStatus::REFUNDED, (int) $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);

        $queryStatus = $paymentService->queryAlipayStatus($payment->fresh());
        $this->assertFalse($queryStatus['paid']);
        $this->assertSame('REFUNDED', $queryStatus['trade_status']);
        $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
    }

    public function test_sec_c1_expired_refunded_invoice_callback_never_credits_or_cancels(): void
    {
        [$user, $order, $invoice] = $this->makeUserOrderInvoice('secc1inv', '55.00', InvoiceStatus::PARTIALLY_REFUNDED, OrderStatus::PAID);
        $invoice->forceFill(['created_at' => now()->subDays(3)])->save();

        // 模拟另一笔 PENDING 支付单在账单已部分退款且窗口过期后收到延迟回调
        $payment = $this->makePayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '55.00', PaymentStatus::PENDING);
        $balanceBefore = (float) $user->fresh()->balance;

        $alipay = $this->makeFakeGateway(PaymentGatewayCode::ALIPAY);
        $paymentService = $this->makePaymentServiceWithGateway($alipay);

        $accepted = $paymentService->handleGatewayNotify(PaymentGatewayCode::ALIPAY, [
            'out_trade_no' => $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'ALI-LATE-2',
            'total_amount' => '55.00',
            'app_id' => 'test_app',
        ]);

        $this->assertTrue($accepted);
        $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
        $this->assertSame(InvoiceStatus::PARTIALLY_REFUNDED, (int) $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, (int) $payment->fresh()->status);
    }

    public function test_sec_c1_credit_captured_payment_refuses_when_refund_record_exists(): void
    {
        [$user, $order, $invoice] = $this->makeUserOrderInvoice('secc1ref', '40.00', InvoiceStatus::PAID, OrderStatus::PAID);
        $payment = $this->makePayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '40.00', PaymentStatus::PENDING);

        Refund::query()->create([
            'refund_no' => Refund::generateRefundNo(),
            'user_id' => (int) $user->id,
            'invoice_id' => (int) $invoice->id,
            'payment_id' => (int) $payment->id,
            'amount' => '40.00',
            'status' => Refund::STATUS_COMPLETED,
            'refund_method' => 'balance',
            'currency' => 'CNY',
            'reason' => 'existing refund',
            'refunded_at' => now(),
        ]);

        $balanceBefore = (float) $user->fresh()->balance;
        $paymentService = app(PaymentService::class);
        $method = new ReflectionMethod($paymentService, 'creditCapturedPaymentToBalance');
        $method->setAccessible(true);
        $method->invoke($paymentService, $payment, $invoice, 'ALI-REF-1', ['trace_id' => 't1'], 'invoice_already_paid');

        $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
    }

    // ─────────────────────────── SEC-C2 ───────────────────────────

    public function test_sec_c2_restore_reserved_mix_balance_refuses_on_paid_and_refunded_invoices(): void
    {
        foreach ([InvoiceStatus::PAID, InvoiceStatus::REFUNDED, InvoiceStatus::PARTIALLY_REFUNDED] as $status) {
            [$user, $order, $invoice] = $this->makeUserOrderInvoice('secc2_'.$status, '100.00', $status, OrderStatus::PAID);
            $invoice->forceFill(['paid_amount' => '100.00'])->save();

            $payment = $this->makePayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '70.00', PaymentStatus::PENDING, [
                'mix_payment' => true,
                'balance_amount' => 30.00,
            ]);

            $balanceBefore = (float) $user->fresh()->balance;
            $restored = app(PaymentService::class)->restoreReservedMixBalance($payment, [
                'closed_reason' => 'test_guard',
            ]);

            $this->assertFalse($restored);
            $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
            $this->assertEqualsWithDelta(100.0, (float) $invoice->fresh()->paid_amount, 0.001);
        }
    }

    public function test_sec_c2_mix_payment_does_not_reuse_stale_pending_payment(): void
    {
        [$user, $order, $invoice] = $this->makeUserOrderInvoice('secc2mix', '100.00', InvoiceStatus::UNPAID, OrderStatus::PENDING);
        $this->setUserCashBalance($user, 200.00);

        // 预先存在一笔同金额 70.00 的非组合 PENDING 支付单
        $stalePayment = $this->makePayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '70.00', PaymentStatus::PENDING, [
            'source' => 'alipay_precreate',
        ]);

        $alipay = $this->makeFakeGateway(PaymentGatewayCode::ALIPAY);
        $paymentService = $this->makePaymentServiceWithGateway($alipay);

        $result = $paymentService->payByBalanceAndAlipay($invoice, $user, 30.00);

        $this->assertNotSame((string) $stalePayment->payment_no, (string) $result['payment_no']);
        $newPayment = Payment::query()->where('payment_no', $result['payment_no'])->firstOrFail();
        $this->assertTrue((bool) data_get($newPayment->callback_raw, 'mix_payment'));
        $this->assertEqualsWithDelta(30.0, (float) data_get($newPayment->callback_raw, 'balance_amount'), 0.001);
        $this->assertEqualsWithDelta(170.0, (float) $user->fresh()->balance, 0.001);
    }

    // ─────────────────────────── SEC-C3 & SEC-M4 ───────────────────────────

    public function test_sec_c3_auto_refund_local_service_cancels_service_before_settling(): void
    {
        Http::fake();
        $this->installAutoRefundAddon();
        $user = $this->makeRefundUser();
        $fixture = $this->makeRefundService($user, [
            'host_id' => '8101',
            'amount' => '100.00',
            'refund_rule' => AutoRefundProductRule::RULE_FULL,
            'refund_type' => AutoRefundProductRule::TYPE_AUTO,
        ]);

        $balanceBefore = (float) $user->fresh()->balance;
        $presented = app(AutoRefundService::class)->submit($user, (int) $fixture['service']->id, '不需要了');

        $this->assertSame(AutoRefundApplication::STATUS_SETTLED, $presented['status']);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $fixture['service']->fresh()->status);
        $this->assertEqualsWithDelta($balanceBefore + 100.0, (float) $user->fresh()->balance, 0.001);
    }

    public function test_sec_c3_auto_refund_upstream_service_without_termination_support_falls_back_to_pending_review(): void
    {
        Http::fake();
        $this->installAutoRefundAddon();
        $user = $this->makeRefundUser();

        $supplier = Supplier::query()->create([
            'code' => 'SUP'.strtoupper(bin2hex(random_bytes(3))),
            'name' => 'Test Supplier',
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'product_type' => 'cloud_server',
            'custom_display_name' => '上游云主机',
            'pricing' => ['monthly' => '100.00'],
            'supplier_id' => (int) $supplier->id,
        ]);

        $fixture = $this->makeRefundService($user, [
            'product' => $product,
            'host_id' => '8102',
            'amount' => '100.00',
            'refund_rule' => AutoRefundProductRule::RULE_FULL,
            'refund_type' => AutoRefundProductRule::TYPE_AUTO,
        ]);

        $provisionData = (array) ($fixture['service']->provision_data ?? []);
        $provisionData['supplier_id'] = (int) $supplier->id;
        $fixture['service']->forceFill(['provision_data' => $provisionData])->save();

        $balanceBefore = (float) $user->fresh()->balance;
        $presented = app(AutoRefundService::class)->submit($user, (int) $fixture['service']->id, '上游测试');

        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, $presented['status']);
        $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $fixture['service']->fresh()->status);

        $appRow = AutoRefundApplication::query()->findOrFail((int) $presented['id']);
        $this->assertSame('failed', data_get($appRow->response_meta, 'auto_settle'));
        $this->assertNotEmpty(data_get($appRow->response_meta, 'auto_settle_error'));
    }

    public function test_sec_m4_auto_refund_created_status_blocks_first_refund_and_cancel_cannot_overwrite_settled(): void
    {
        $this->installAutoRefundAddon();
        $user = $this->makeRefundUser();
        $fixture1 = $this->makeRefundService($user, [
            'host_id' => '8201',
            'refund_type' => AutoRefundProductRule::TYPE_MANUAL,
            'requirement' => AutoRefundProductRule::REQUIREMENT_PRODUCT_FIRST,
        ]);
        $fixture2 = $this->makeRefundService($user, [
            'product' => $fixture1['product'],
            'host_id' => '8202',
            'with_rule' => false,
        ]);

        $createdApp = $this->makeApplicationRow($user, (int) $fixture1['service']->id, [
            'status' => AutoRefundApplication::STATUS_CREATED,
            'active_service_id' => (int) $fixture1['service']->id,
        ]);

        $eval = app(AutoRefundPolicy::class)->evaluate($fixture2['service']->fresh(['product', 'order.invoice', 'invoice', 'upstreamBinding']));
        $this->assertFalse($eval['refundable']);
        $this->assertContains(AutoRefundPolicy::REASON_FIRST_ONLY_USED, $eval['blocked_reasons']);

        // 已结算申请绝不允许被 cancel() 覆盖
        $createdApp->forceFill([
            'status' => AutoRefundApplication::STATUS_SETTLED,
            'channel' => AutoRefundApplication::CHANNEL_BRIDGE,
            'active_service_id' => null,
        ])->save();

        $this->expectException(BusinessException::class);
        app(AutoRefundService::class)->cancel($user, (int) $createdApp->id);
    }

    // ─────────────────────────── SEC-H7 ───────────────────────────

    public function test_sec_h7_select_option_whitelist_rejects_hidden_and_arbitrary_values(): void
    {
        $product = Product::query()->create([
            'product_type' => 'cloud_server',
            'custom_display_name' => '配置白名单测试商品',
            'pricing' => ['monthly' => '50.00'],
            'config_options' => [
                [
                    'id' => 101,
                    'name' => '线路',
                    'field' => 'line',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'hidden' => 0,
                    'sub' => [
                        [
                            'id' => 1001,
                            'option_name' => '普通线路',
                            'option_name_first' => 'bgp',
                            'hidden' => 0,
                            'pricing' => ['monthly' => '10.00'],
                        ],
                        [
                            'id' => 1002,
                            'option_name' => '内部高防线路',
                            'option_name_first' => 'vip_hidden',
                            'hidden' => 1,
                            'pricing' => ['monthly' => '999.00'],
                        ],
                    ],
                ],
            ],
        ]);

        $checkout = app(CheckoutService::class);
        $validQuote = $checkout->quote($product, 'monthly', ['line' => '1001']);
        $this->assertSame('60.00', $validQuote['total_amount']);

        // 隐藏子项必须抛 42200，而不是静默算 0 元
        try {
            $checkout->quote($product, 'monthly', ['line' => '1002']);
            $this->fail('Expected BusinessException for hidden sub-option');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 任意伪造数字 ID 必须抛 42200
        try {
            $checkout->quote($product, 'monthly', ['line' => '999999']);
            $this->fail('Expected BusinessException for unknown sub-option');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // ProductConfigOptionPresenter 不得透传隐藏子项或任意数字 ID
        $this->assertSame([101 => 1001], ProductConfigOptionPresenter::submitConfigByOptionId($product->config_options, ['line' => 'bgp']));
        $this->assertSame([], ProductConfigOptionPresenter::submitConfigByOptionId($product->config_options, ['line' => '1002']));
        $this->assertSame([], ProductConfigOptionPresenter::submitConfigByOptionId($product->config_options, ['line' => '999999']));

        // ZjmfProvisionService::resolveSubId 不得匹配 hidden 子项或透传任意数字 ID
        $zjmfService = (new \ReflectionClass(ZjmfProvisionService::class))->newInstanceWithoutConstructor();
        $resolveSubId = new ReflectionMethod($zjmfService, 'resolveSubId');
        $resolveSubId->setAccessible(true);
        $item = $product->config_options[0];
        $this->assertSame(1001, $resolveSubId->invoke($zjmfService, $item, 'bgp'));
        $this->assertNull($resolveSubId->invoke($zjmfService, $item, '1002'));
        $this->assertNull($resolveSubId->invoke($zjmfService, $item, '999999'));
    }

    // ─────────────────────────── SEC-H8 ───────────────────────────

    public function test_sec_h8_refund_invoice_enforces_referral_clawback_and_blocks_if_withdrawn(): void
    {
        $referrer = User::factory()->create();
        [$buyer, $order, $invoice] = $this->makeUserOrderInvoice('sech8', '100.00', InvoiceStatus::PAID, OrderStatus::PAID);
        $this->makePayment($buyer, $order, $invoice, PaymentGatewayCode::ALIPAY, '100.00', PaymentStatus::SUCCESS);

        // 场景 A：推荐奖励已释放但可提余额为 0（已被提现）-> refundInvoice 必须阻断并回滚，买家余额不增加
        $reward = ReferralReward::query()->create([
            'referrer_user_id' => (int) $referrer->id,
            'referred_user_id' => (int) $buyer->id,
            'order_id' => (int) $order->id,
            'order_amount' => '100.00',
            'reward_rate' => '10.00',
            'reward_amount' => '10.00',
            'status' => ReferralReward::STATUS_REWARDED,
            'available_at' => now()->subDay(),
            'released_at' => now()->subDay(),
            'rewarded_at' => now()->subDays(2),
        ]);

        $buyerBalanceBefore = (float) $buyer->fresh()->balance;

        try {
            app(UserService::class)->refundInvoice($buyer, (int) $invoice->id, [
                'refund_method' => 'balance',
                'remark' => '尝试绕过推广追回',
            ]);
            $this->fail('Expected BusinessException 42211 when referral reward was withdrawn');
        } catch (BusinessException $exception) {
            $this->assertSame(ReferralService::REFUND_BLOCKED_REWARD_WITHDRAWN_CODE, $exception->getErrorCode());
        }

        $this->assertEqualsWithDelta($buyerBalanceBefore, (float) $buyer->fresh()->balance, 0.001);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);

        // 场景 B：补足推荐人可提余额后再次 refundInvoice -> 退款成功且推广奖励原子撤销
        $accountService = app(AccountService::class);
        $accountService->updateAccount($referrer, ['referral_available_balance' => '10.00']);

        app(UserService::class)->refundInvoice($buyer, (int) $invoice->id, [
            'refund_method' => 'balance',
            'remark' => '正常账单退款',
        ]);

        $this->assertEqualsWithDelta($buyerBalanceBefore + 100.0, (float) $buyer->fresh()->balance, 0.001);
        $this->assertSame(ReferralReward::STATUS_REVERSED, (int) $reward->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $accountService->ensureAccount((int) $referrer->id)->referral_available_balance, 0.001);
    }

    public function test_sec_h8_hold_reward_prevents_withdrawal_during_gateway_refund_and_duplicate_pending_blocked(): void
    {
        $referrer = User::factory()->create();
        [$buyer, $order, $invoice] = $this->makeUserOrderInvoice('sech8hold', '200.00', InvoiceStatus::PAID, OrderStatus::PAID);

        $accountService = app(AccountService::class);
        $accountService->updateAccount($referrer, ['referral_available_balance' => '20.00']);

        $reward = ReferralReward::query()->create([
            'referrer_user_id' => (int) $referrer->id,
            'referred_user_id' => (int) $buyer->id,
            'order_id' => (int) $order->id,
            'order_amount' => '200.00',
            'reward_rate' => '10.00',
            'reward_amount' => '20.00',
            'status' => ReferralReward::STATUS_REWARDED,
            'available_at' => now()->subDay(),
            'released_at' => now()->subDay(),
            'rewarded_at' => now()->subDays(2),
        ]);

        $referralService = app(ReferralService::class);
        $hold = $referralService->holdRewardForPendingRefund($order, 'test-hold');

        $this->assertNotNull($hold);
        $this->assertSame(ReferralReward::STATUS_FROZEN, (int) $reward->fresh()->status);
        $this->assertEqualsWithDelta(0.0, (float) $accountService->ensureAccount((int) $referrer->id)->referral_available_balance, 0.001);
        $this->assertEqualsWithDelta(20.0, (float) $accountService->ensureAccount((int) $referrer->id)->referral_frozen_balance, 0.001);

        // 释放暂冻后恢复可提余额
        $referralService->releaseHeldRewardAfterFailedRefund($hold, 'test-release');
        $this->assertSame(ReferralReward::STATUS_REWARDED, (int) $reward->fresh()->status);
        $this->assertEqualsWithDelta(20.0, (float) $accountService->ensureAccount((int) $referrer->id)->referral_available_balance, 0.001);

        // 待处理提现唯一性校验（在事务锁内拦截）
        ReferralWithdrawal::query()->create([
            'user_id' => (int) $referrer->id,
            'amount' => '10.00',
            'method' => ReferralWithdrawal::METHOD_BALANCE,
            'status' => ReferralWithdrawal::STATUS_PENDING,
            'trace_id' => 'test-withdraw-pending',
        ]);

        $this->expectException(BusinessException::class);
        $referralService->createWithdrawal($referrer, ['amount' => 10.00, 'method' => ReferralWithdrawal::METHOD_BALANCE]);
    }

    // ─────────────────────────── BUG-H4 ───────────────────────────

    public function test_bug_h4_pay_order_by_balance_uses_invoice_id_and_no_order_id_collision(): void
    {
        [$user, $order1, $invoice1] = $this->makeUserOrderInvoice('bugh4_1', '50.00', InvoiceStatus::UNPAID, OrderStatus::PENDING);

        // 确保 invoice1.id 不与已有订单（含 order1）主键冲突，避免不同测试分片下
        // orders/invoices 自增序列对齐导致下方构造碰撞订单时被跳过。
        $safeInvoiceId = max(
            (int) DB::table('orders')->max('id'),
            (int) DB::table('invoices')->max('id'),
        ) + 1;
        if (DB::table('orders')->where('id', (int) $invoice1->id)->exists()) {
            DB::table('invoices')->where('id', (int) $invoice1->id)->update(['id' => $safeInvoiceId]);
            $invoice1 = Invoice::query()->findOrFail($safeInvoiceId);
        }

        $this->setUserCashBalance($user, 200.00);

        app(PaymentService::class)->payOrderByBalance($order1, $user);

        // payOrderByBalance 必须记录 source_id = invoice.id 而非 order.id
        $this->assertDatabaseHas('account_transactions', [
            'user_id' => (int) $user->id,
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
            'source_type' => 'invoice',
            'source_id' => (int) $invoice1->id,
        ]);

        // 构造碰撞场景：invoice2 的 order_id === invoice1.id（两张账单属于同一用户，invoice1 有余额流水，invoice2 为第三方支付）
        $collidingOrderId = (int) $invoice1->id;
        DB::table('orders')->insert([
            'id' => $collidingOrderId,
            'order_no' => 'ORD-COLLIDE-'.$collidingOrderId,
            'user_id' => (int) $user->id,
            'type' => OrderType::NEW,
            'amount' => '75.00',
            'paid_amount' => '75.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => OrderStatus::PAID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $invoice2 = Invoice::query()->create([
            'invoice_no' => 'INV-COLLIDE-'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'order_id' => $collidingOrderId,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '75.00',
            'paid_amount' => '75.00',
            'status' => InvoiceStatus::PAID,
            'due_date' => now()->addDay(),
            'paid_at' => now(),
        ]);
        $payment2 = $this->makePayment($user, Order::query()->findOrFail($collidingOrderId), $invoice2, PaymentGatewayCode::ALIPAY, '75.00', PaymentStatus::SUCCESS);

        // 不应把 invoice1 的余额扣款误算到 invoice2 上
        $hasBalanceMethod = new ReflectionMethod(PaymentService::class, 'invoiceHasBalancePayment');
        $hasBalanceMethod->setAccessible(true);
        $this->assertFalse($hasBalanceMethod->invoke(app(PaymentService::class), $invoice2));

        // FinanceDocumentService::recordThirdPartyPayment 不应因串单把余额 50 计入 invoice2 而报金额不一致
        $record = app(FinanceDocumentService::class)->recordThirdPartyPayment($payment2, $invoice2);
        $this->assertSame((int) $invoice2->id, (int) $record->invoice_id);
    }

    // ─────────────────────────── BUG-H5 ───────────────────────────

    public function test_bug_h5_already_fulfilled_renew_invoice_is_not_auto_refunded_when_newer_renew_exists(): void
    {
        $user = User::factory()->create();
        $product = Product::query()->create([
            'product_type' => 'cloud_server',
            'custom_display_name' => '续费幂等商品',
            'pricing' => ['monthly' => '30.00'],
        ]);
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'renew-svc',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'expires_at' => now()->addMonth(),
        ]);

        $order1 = Order::query()->create([
            'order_no' => 'RNW1'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'service_id' => (int) $service->id,
            'type' => OrderType::RENEW,
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);
        $invoice1 = Invoice::query()->create([
            'invoice_no' => 'RINV1'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order1->id,
            'product_id' => (int) $product->id,
            'service_id' => (int) $service->id,
            'type' => OrderType::RENEW,
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'billing_cycle' => 'monthly',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'config_snapshot' => ['fulfillment_pending' => true],
        ]);

        // 第一次处理 invoice1 -> 正常履约完成，并清除 fulfillment_pending
        $renewService = app(ServiceRenewService::class);
        $renewService->processPaidRenewInvoice($invoice1);

        $invoice1->refresh();
        $this->assertFalse((bool) data_get($invoice1->config_snapshot, 'fulfillment_pending'));
        $this->assertSame('succeeded', data_get($invoice1->config_snapshot, 'renew_fulfillment_status'));
        $this->assertSame(OrderStatus::COMPLETED, (int) $order1->fresh()->status);

        // 之后用户又支付了一笔更新的续费账单 invoice2
        $invoice2 = Invoice::query()->create([
            'invoice_no' => 'RINV2'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'service_id' => (int) $service->id,
            'type' => OrderType::RENEW,
            'amount' => '30.00',
            'paid_amount' => '30.00',
            'billing_cycle' => 'monthly',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
        ]);

        $balanceBefore = (float) $user->fresh()->balance;

        // 重放/重试已履约的 invoice1：绝对不能触发 autoRefundSupersededRenewInvoice
        $renewService->processPaidRenewInvoice($invoice1->fresh());

        $this->assertSame(InvoiceStatus::PAID, (int) $invoice1->fresh()->status);
        $this->assertEqualsWithDelta($balanceBefore, (float) $user->fresh()->balance, 0.001);
        $this->assertSame(0, Refund::query()->where('invoice_id', (int) $invoice1->id)->count());
    }

    // ─────────────────────────── BUG-H6 ───────────────────────────

    public function test_bug_h6_upgrade_order_not_completed_returns_false_preserving_fulfillment_pending(): void
    {
        [$user, $order, $invoice] = $this->makeUserOrderInvoice('bugh6', '25.00', InvoiceStatus::PAID, OrderStatus::PAID, OrderType::UPGRADE);

        // 模拟流量包履约失败后吞异常且未将 order.status 推进为 COMPLETED
        $mockTraffic = $this->createMock(ServiceTrafficPackageService::class);
        $mockTraffic->expects($this->once())
            ->method('processPaidTrafficPackageOrder');
        $this->app->instance(ServiceTrafficPackageService::class, $mockTraffic);

        $paymentService = app(PaymentService::class);
        $method = new ReflectionMethod($paymentService, 'provisionPaidOrder');
        $method->setAccessible(true);

        $result = $method->invoke($paymentService, $invoice->fresh(['order']));
        $this->assertFalse($result);
    }

    // ─────────────────────────── SEC-M6 ───────────────────────────

    public function test_sec_m6_overdue_invoice_blocks_coupon_reservation_and_used_coupon_not_reset(): void
    {
        $user = User::factory()->create();
        $product = Product::query()->create([
            'product_type' => 'cloud_server',
            'custom_display_name' => '优惠券测试商品',
            'pricing' => ['monthly' => '100.00'],
        ]);

        $coupon = Coupon::query()->create([
            'code' => 'SECM6'.strtoupper(bin2hex(random_bytes(3))),
            'name' => '私有券测试',
            'distribution_type' => 'private',
            'discount_type' => 'fixed',
            'discount_value' => '10.00',
            'discount_scope' => 'all',
            'status' => CouponStatus::ACTIVE,
            'min_amount' => '0.00',
        ]);

        $userCoupon = UserCoupon::query()->create([
            'coupon_id' => (int) $coupon->id,
            'user_id' => (int) $user->id,
            'receive_type' => 'grant',
            'status' => UserCouponStatus::OWNED,
            'granted_at' => now(),
        ]);

        // 逾期账单绑定了该券 -> 必须拦截再次预留
        Invoice::query()->create([
            'invoice_no' => 'OVD'.strtoupper(bin2hex(random_bytes(3))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '90.00',
            'discount' => '10.00',
            'status' => InvoiceStatus::OVERDUE,
            'due_date' => now()->subDay(),
        ]);

        $couponService = app(CouponService::class);

        try {
            $couponService->reserveOwnedCouponForInvoice((int) $userCoupon->id, (int) $user->id, $product, 'monthly', 100.00, 'new');
            $this->fail('Expected BusinessException when coupon is bound to an OVERDUE invoice');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('待支付账单', $exception->getMessage());
        }

        // 已核销（USED）的私有券在管理员重新保存发放列表时，绝不能被重置回 OWNED
        $userCoupon->forceFill([
            'status' => UserCouponStatus::USED,
            'used_at' => now(),
            'last_used_at' => now(),
        ])->save();

        $grantMethod = new ReflectionMethod($couponService, 'grantCouponToUsers');
        $grantMethod->setAccessible(true);
        $grantMethod->invoke($couponService, $coupon, [(int) $user->id], ['operator' => 'admin'], true);

        $this->assertSame(UserCouponStatus::USED, (int) $userCoupon->fresh()->status);
    }

    // ─────────────────────────── BUG-M3 ───────────────────────────

    public function test_bug_m3_mark_unpaid_manually_refuses_when_balance_deducted_or_manual_less_than_paid(): void
    {
        [$user, $order, $invoice] = $this->makeUserOrderInvoice('bugm3', '100.00', InvoiceStatus::PAID, OrderStatus::PAID);
        $invoice->forceFill(['paid_amount' => '100.00'])->save();

        // 存在手动入账 70 + 余额扣款 30
        $this->makePayment($user, $order, $invoice, PaymentGatewayCode::MANUAL, '70.00', PaymentStatus::SUCCESS);
        AccountTransaction::query()->create([
            'user_id' => (int) $user->id,
            'account_type' => 'cash',
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
            'change_amount' => '-30.00',
            'balance_after' => '70.00',
            'source_type' => 'invoice',
            'source_id' => (int) $invoice->id,
            'remark' => '账单余额支付 '.$invoice->invoice_no,
        ]);

        $orderService = app(OrderService::class);
        $method = new ReflectionMethod($orderService, 'markUnpaidManually');
        $method->setAccessible(true);

        $this->expectException(BusinessException::class);
        $method->invoke($orderService, $order->fresh('invoice'), ['remark' => '尝试清零'], ['operator_name' => 'admin']);
    }

    // ─────────────────────────── Low (DemoPayService) ───────────────────────────

    public function test_low_demo_pay_matches_merchant_id_strictly(): void
    {
        $service = new DemoPayService;

        $this->assertFalse($service->matchesMerchantId(null, ['merchant_id' => 'm1']));
        $this->assertFalse($service->matchesMerchantId('', ['merchant_id' => 'm1']));
        $this->assertFalse($service->matchesMerchantId('   ', ['merchant_id' => 'm1']));
        $this->assertFalse($service->matchesMerchantId('m1', ['merchant_id' => '']));
        $this->assertFalse($service->matchesMerchantId('m2', ['merchant_id' => 'm1']));
        $this->assertTrue($service->matchesMerchantId('m1', ['merchant_id' => 'm1']));
    }

    // ─────────────────────────── Helpers ───────────────────────────

    private function setUserCashBalance(User $user, float $balance): void
    {
        app(AccountService::class)->updateAccount($user, [
            'cash_balance' => number_format($balance, 2, '.', ''),
        ]);
    }

    /**
     * @return array{0: User, 1: Order, 2: Invoice}
     */
    private function makeUserOrderInvoice(
        string $tag,
        string $amount,
        int $invoiceStatus,
        int $orderStatus,
        string $orderType = OrderType::NEW,
    ): array {
        $suffix = strtoupper($tag.bin2hex(random_bytes(3)));
        $user = User::factory()->create();

        $order = Order::query()->create([
            'order_no' => 'ORD'.$suffix,
            'user_id' => (int) $user->id,
            'type' => $orderType,
            'amount' => $amount,
            'paid_amount' => $orderStatus === OrderStatus::PENDING ? '0.00' : $amount,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => $orderStatus,
            'paid_at' => $orderStatus === OrderStatus::PENDING ? null : now(),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INV'.$suffix,
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'type' => $orderType === OrderType::UPGRADE ? InvoiceType::UPGRADE : InvoiceType::NEW_PURCHASE,
            'amount' => $amount,
            'paid_amount' => $invoiceStatus === InvoiceStatus::UNPAID ? '0.00' : $amount,
            'status' => $invoiceStatus,
            'due_date' => now()->addDay(),
            'paid_at' => $invoiceStatus === InvoiceStatus::UNPAID ? null : now(),
        ]);

        return [$user, $order, $invoice];
    }

    /**
     * @param  array<string, mixed>  $callbackRaw
     */
    private function makePayment(
        User $user,
        Order $order,
        Invoice $invoice,
        string $gateway,
        string $amount,
        int $status,
        array $callbackRaw = [],
    ): Payment {
        $paymentNo = Payment::generatePaymentNo();
        DB::table('payments')->insert([
            'payment_no' => $paymentNo,
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway_key' => $gateway,
            'trade_no' => $status === PaymentStatus::PENDING ? null : 'TRD'.strtoupper(bin2hex(random_bytes(4))),
            'amount' => $amount,
            'status' => $status,
            'callback_raw' => json_encode($callbackRaw),
            'paid_at' => $status === PaymentStatus::PENDING ? null : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Payment::query()->where('payment_no', $paymentNo)->firstOrFail();
    }

    private function makeFakeGateway(string $key): PaymentGatewayInterface
    {
        return new class($key) implements PaymentGatewayInterface
        {
            public function __construct(private readonly string $gatewayKey) {}

            public function key(): string
            {
                return $this->gatewayKey;
            }

            public function name(): string
            {
                return 'Fake '.$this->gatewayKey;
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function matchesMerchantId(?string $merchantId): bool
            {
                return $merchantId !== null && trim($merchantId) !== '';
            }

            public function precreate(PaymentPrecreateRequest $request): PaymentPrecreateResult
            {
                return new PaymentPrecreateResult(
                    qrCode: 'https://pay.example.test/qr/'.$request->outTradeNo,
                    outTradeNo: $request->outTradeNo,
                    raw: ['fake' => true],
                );
            }

            public function query(string $outTradeNo): PaymentQueryResult
            {
                return new PaymentQueryResult(
                    tradeStatus: 'TRADE_SUCCESS',
                    tradeNo: 'FAKE-QUERY-1',
                    outTradeNo: $outTradeNo,
                    totalAmount: '88.00',
                    raw: ['fake' => true],
                );
            }

            public function refund(PaymentRefundRequest $request): PaymentRefundResult
            {
                return new PaymentRefundResult(
                    tradeNo: $request->tradeNo ?? 'FAKE-REFUND-1',
                    outTradeNo: $request->outTradeNo,
                    refundFee: number_format($request->refundAmount, 2, '.', ''),
                    fundChange: 'Y',
                    raw: ['fake' => true],
                );
            }

            public function supportsRefund(): bool
            {
                return true;
            }

            public function verifyNotify(array $payload): bool
            {
                return true;
            }

            public function buildNotifyResponse(bool $success): Response
            {
                return response($success ? 'success' : 'fail', 200);
            }
        };
    }

    private function makePaymentServiceWithGateway(PaymentGatewayInterface $gateway): PaymentService
    {
        $registry = new PaymentGatewayRegistry;
        $registry->register($gateway);
        $manager = new PaymentGatewayManager($registry);

        return new PaymentService(
            invoiceService: app(InvoiceService::class),
            provisionService: app(ProvisionService::class),
            serviceRenewService: app(ServiceRenewService::class),
            referralService: app(ReferralService::class),
            couponService: app(CouponService::class),
            adminOrderNotificationService: app(AdminOrderNotificationService::class),
            paidOrderBusinessFlowDispatcher: app(PaidOrderBusinessFlowDispatcher::class),
            paymentGatewayManager: $manager,
            financeDocumentService: app(FinanceDocumentService::class),
        );
    }
}
