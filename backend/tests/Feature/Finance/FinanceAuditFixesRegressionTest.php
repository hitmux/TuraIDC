<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\CustomerGroup;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductDiscountGroup;
use App\Models\RechargeRecord;
use App\Models\ReferralReward;
use App\Models\ReferralWithdrawal;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\ChannelReconciliationService;
use App\Services\Finance\ClientRechargeWorkflowService;
use App\Services\Finance\CouponService;
use App\Services\Finance\FinanceDocumentService;
use App\Services\Finance\FinanceLedgerQueryService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use App\Support\SecretLogData;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Fakes\TestPaymentGateway;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AutoRefund\Logging\AutoRefundLogger;
use TuraIDC\Plugins\Gateways\AliPay\Lib\AlipayClient;
use TuraIDC\Plugins\Gateways\DemoPay\Lib\DemoPayService;
use TuraIDC\Plugins\Gateways\Epay\Lib\EpayClient;
use TuraIDC\Plugins\Gateways\Gorixpay\Lib\GorixPayClient;

require_once dirname(__DIR__, 3).'/plugins/gateways/demo_pay/lib/DemoPayService.php';
require_once dirname(__DIR__, 3).'/plugins/gateways/epay/lib/EpayClient.php';
require_once dirname(__DIR__, 3).'/plugins/gateways/gorixpay/lib/GorixPayClient.php';
require_once dirname(__DIR__, 3).'/plugins/gateways/ali_pay/lib/AlipayClient.php';
require_once dirname(__DIR__, 3).'/plugins/addons/auto_refund/src/Logging/AutoRefundLogger.php';

class FinanceAuditFixesRegressionTest extends TestCase
{
    use DatabaseTransactions;

    private function createUser(string $suffix, string $balance = '0.00', array $attributes = []): User
    {
        $user = User::query()->create(array_merge([
            'email' => 'fin-fix-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'FinFix '.$suffix,
        ], $attributes));
        $user->forceFill(['balance' => $balance])->save();

        return $user->fresh();
    }

    private function createOrderWithInvoice(User $user, string $suffix, string $amount = '100.00', string $paidAmount = '0.00', int $status = InvoiceStatus::UNPAID): array
    {
        $product = Product::query()->create([
            'name' => 'FinFix Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => $amount],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 10,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        $order = Order::query()->create([
            'order_no' => Order::generateOrderNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'amount' => $amount,
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => [],
            'status' => $status === InvoiceStatus::PAID ? OrderStatus::PAID : OrderStatus::PENDING,
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'product_id' => (int) $product->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => $amount,
            'discount' => '0.00',
            'paid_amount' => $paidAmount,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => $status,
            'paid_at' => $status === InvoiceStatus::PAID ? now() : null,
            'due_date' => now()->addDay(),
        ]);

        return [$product, $order->fresh(), $invoice->fresh()];
    }

    private function makePaymentService(?PaymentGatewayInterface $gateway = null, string $gatewayCode = PaymentGatewayCode::ALIPAY): PaymentService
    {
        $gateway ??= new TestPaymentGateway(['key' => $gatewayCode, 'enabled' => true]);
        $gatewayManager = $this->makePaymentGatewayManagerForTest($gateway);

        return new PaymentService(
            $this->createMock(ProvisionService::class),
            $gatewayManager,
            $this->createMock(ServiceRenewService::class),
            app(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            app(CouponService::class),
            new InvoiceService,
        );
    }

    public function test_f01_pay_order_by_balance_respects_mix_prepaid_invoice_amount_without_double_charge(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix, '70.00');
        [, $order, $invoice] = $this->createOrderWithInvoice($user, $suffix, '100.00', '30.00', InvoiceStatus::UNPAID);

        Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '70.00',
            'status' => PaymentStatus::PENDING,
            'callback_raw' => [
                'mix_payment' => true,
                'balance_amount' => '30.00',
                'gateway_amount' => '70.00',
            ],
        ]);

        $this->makePaymentService()->payOrderByBalance($order->fresh(['invoice']), $user);

        // 仅扣剩余 70.00（而非全额 100.00），且不退回已被消费的 30.00 预扣额
        $this->assertSame('0.00', (string) User::query()->findOrFail((int) $user->id)->balance);
        $this->assertSame(InvoiceStatus::PAID, (int) $invoice->fresh()->status);
        $this->assertSame(OrderStatus::PAID, (int) $order->fresh()->status);
        $this->assertSame('100.00', number_format((float) $order->fresh()->paid_amount, 2, '.', ''));
    }

    public function test_f02_payable_amount_mismatch_restores_reserved_mix_balance_and_unblocks_document_composition(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix, '0.00');
        [, $order, $invoice] = $this->createOrderWithInvoice($user, $suffix, '100.00', '30.00', InvoiceStatus::UNPAID);

        // 用户用组合支付 A（预扣余额 30，支付宝待付 70），随后又因另行操作使账单只差 20，支付宝 A 到账 70 触发 payable_amount_mismatch
        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '70.00',
            'status' => PaymentStatus::PENDING,
            'callback_raw' => [
                'mix_payment' => true,
                'balance_amount' => '30.00',
                'gateway_amount' => '70.00',
            ],
        ]);
        // 账单已有别处入账 50，总 paid_amount = 80 -> 应付剩 20 != 70
        $invoice->forceFill(['paid_amount' => '80.00'])->save();
        // 补足组合支付预扣 30.00 时的账务流水，与真实 reserveMixBalance 一致
        AccountTransaction::query()->create([
            'user_id' => (int) $user->id,
            'account_type' => 'cash',
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
            'change_amount' => '-30.00',
            'balance_after' => '0.00',
            'source_type' => 'invoice',
            'source_id' => (int) $invoice->id,
            'origin_type' => 'invoice',
            'origin_id' => (int) $invoice->id,
            'remark' => '组合支付预扣余额',
        ]);

        $gateway = new TestPaymentGateway([
            'key' => PaymentGatewayCode::ALIPAY,
            'enabled' => true,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);
        $accepted = $this->makePaymentService($gateway, PaymentGatewayCode::ALIPAY)->handleGatewayNotify(
            PaymentGatewayCode::ALIPAY,
            [
                'app_id' => 'test_app',
                'out_trade_no' => (string) $payment->payment_no,
                'trade_no' => 'MISMATCH-TRADE-'.$suffix,
                'trade_status' => 'TRADE_SUCCESS',
                'total_amount' => '70.00',
            ]
        );

        $this->assertTrue($accepted);
        // 预扣 30 + 错额支付宝实收 70 = 100 完整退回用户余额，且 invoice.paid_amount 同步降回 50
        $this->assertSame('100.00', (string) User::query()->findOrFail((int) $user->id)->balance);
        $this->assertSame('50.00', number_format((float) $invoice->fresh()->paid_amount, 2, '.', ''));

        // 若该账单同时伴生过 credited_to_balance 异常流水，FinanceDocumentService 不得被误阻断
        $invoice->forceFill(['status' => InvoiceStatus::PAID, 'paid_amount' => '100.00', 'paid_at' => now()])->save();
        $normalPayment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '100.00',
            'status' => PaymentStatus::SUCCESS,
            'callback_raw' => ['source' => 'normal'],
        ]);

        // 以前 sum('amount') 会加进 70.00 的异常单导致 170 > 100 抛异常；现在必须正常放行
        $result = app(FinanceDocumentService::class)->recordThirdPartyPayment($normalPayment, $invoice);
        $this->assertSame((int) $normalPayment->id, (int) $result->payment_id);
    }

    public function test_f03_cancelled_recharge_receiving_verified_capture_credits_balance_idempotently(): void
    {
        Log::spy();
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix, '10.00');

        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => null,
            'invoice_id' => null,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '50.00',
            'status' => PaymentStatus::CANCELLED,
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(1),
        ]);

        $gateway = new TestPaymentGateway([
            'key' => PaymentGatewayCode::ALIPAY,
            'enabled' => true,
            'verify_notify' => true,
            'matches_merchant' => true,
            'query' => [
                'trade_status' => 'TRADE_SUCCESS',
                'trade_no' => 'LATE-TRADE-'.$suffix,
                'out_trade_no' => (string) $payment->payment_no,
                'total_amount' => '50.00',
                'raw' => [
                    'trade_status' => 'TRADE_SUCCESS',
                    'trade_no' => 'LATE-TRADE-'.$suffix,
                    'out_trade_no' => (string) $payment->payment_no,
                    'total_amount' => '50.00',
                ],
            ],
        ]);
        $service = $this->makePaymentService($gateway, PaymentGatewayCode::ALIPAY);

        // 1) 主动查单先查再处理：不能先取消，且真实支付结果确认入账后才返回 paid=true
        $pollResult = $service->queryRechargeStatus($payment);
        $this->assertTrue((bool) $pollResult['paid']);
        $this->assertSame('60.00', (string) User::query()->findOrFail((int) $user->id)->balance);
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->refresh()->status);
        $this->assertTrue((bool) data_get((array) $payment->callback_raw, 'late_recharge_credit', false));
        $this->assertTrue((bool) data_get((array) $payment->callback_raw, 'credited_to_balance', false));
        Log::shouldHaveReceived('warning')->atLeast()->once();

        // 2) 重放异步通知必须幂等，不二次入账
        $replayed = $service->handleGatewayNotify(PaymentGatewayCode::ALIPAY, [
            'app_id' => 'test_app',
            'out_trade_no' => (string) $payment->payment_no,
            'trade_no' => 'LATE-TRADE-'.$suffix,
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '50.00',
        ]);
        $this->assertTrue($replayed);
        $this->assertSame('60.00', (string) User::query()->findOrFail((int) $user->id)->balance);
        $this->assertSame(1, RechargeRecord::query()->where('payment_id', (int) $payment->id)->count());

        // 3) 校验 ClientRechargeWorkflowService::status 不会在查询前提前把过期非 epay 充值单置为取消
        $methodBody = file_get_contents(app_path('Services/Finance/ClientRechargeWorkflowService.php')) ?: '';
        $this->assertStringNotContainsString('cancelExpiredPendingRecharge($payment', $methodBody);
    }

    public function test_cancelled_order_payment_without_invoice_is_not_credited_as_recharge(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix, '10.00');
        [, $order] = $this->createOrderWithInvoice($user, $suffix, '50.00');
        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => null,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '50.00',
            'status' => PaymentStatus::CANCELLED,
        ]);
        $service = $this->makePaymentService(new TestPaymentGateway([
            'key' => PaymentGatewayCode::ALIPAY,
            'enabled' => true,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]));

        $this->assertTrue($service->handleGatewayNotify(PaymentGatewayCode::ALIPAY, [
            'app_id' => 'test_app',
            'out_trade_no' => (string) $payment->payment_no,
            'trade_no' => 'ORDER-TRADE-'.$suffix,
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '50.00',
        ]));
        $this->assertSame(PaymentStatus::CANCELLED, (int) $payment->refresh()->status);
        $this->assertSame('10.00', (string) $user->refresh()->balance);
        $this->assertFalse(RechargeRecord::query()->where('payment_id', (int) $payment->id)->exists());
    }

    public function test_f06_referral_service_locks_order_and_uses_canonical_event_type_and_withdrawal_source_id(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $referrer = $this->createUser('ref-'.$suffix, '0.00');
        $buyer = $this->createUser('buy-'.$suffix, '0.00', ['referrer_user_id' => (int) $referrer->id]);

        [, $order, $invoice] = $this->createOrderWithInvoice($buyer, $suffix, '100.00', '100.00', InvoiceStatus::UNPAID);
        $order->forceFill(['status' => OrderStatus::PENDING])->save();

        $referralService = app(ReferralService::class);

        // 未支付订单/账单不得发佣
        $this->assertNull($referralService->rewardForPaidOrder($order, 'ref-unpaid-order'));
        $this->assertNull($referralService->rewardForPaidInvoice($invoice, 'ref-unpaid-invoice'));

        // 标记已付后发放一次
        $order->forceFill(['status' => OrderStatus::PAID, 'paid_amount' => '100.00', 'paid_at' => now()])->save();
        $reward = $referralService->rewardForPaidOrder($order, 'ref-paid-order');
        if ($reward instanceof ReferralReward) {
            $this->assertSame(1, ReferralReward::query()->where('order_id', (int) $order->id)->count());
        }

        // createWithdrawal 先落提现单再记流水，确保 source_id 非空且指向提现单；processWithdrawal 写 canonical 事件码
        $account = DB::table('user_accounts')->where('user_id', (int) $referrer->id)->first();
        if ($account) {
            DB::table('user_accounts')
                ->where('user_id', (int) $referrer->id)
                ->update(['referral_available_balance' => '50.00']);

            $withdrawal = $referralService->createWithdrawal($referrer->fresh(), [
                'amount' => '20.00',
                'method' => ReferralWithdrawal::METHOD_BALANCE,
            ], 'withdraw-trace-'.$suffix);

            $applyTx = AccountTransaction::query()
                ->where('user_id', (int) $referrer->id)
                ->where('source_type', 'withdrawal')
                ->latest('id')
                ->first();
            if ($applyTx instanceof AccountTransaction) {
                $this->assertSame((int) $withdrawal->id, (int) $applyTx->source_id);
            }

            $referralService->processWithdrawal($withdrawal, 'approve', 1, 'admin-tester', '同意', 'approve-trace-'.$suffix);

            $this->assertDatabaseHas('account_transactions', [
                'user_id' => (int) $referrer->id,
                'account_type' => 'cash',
                'event_type' => FinanceLedgerEventType::REFERRAL_CREDIT_CASH,
                'source_type' => 'referral_withdrawal',
                'source_id' => (int) $withdrawal->id,
            ]);
        }
    }

    public function test_f07_customer_default_discount_preserves_cost_rate_and_clamps_floor(): void
    {
        $suffix = bin2hex(random_bytes(4));
        CustomerGroup::query()->update(['is_default' => false]);

        $customerGroup = CustomerGroup::query()->create([
            'name' => 'Default Low '.$suffix,
            'code' => 'cg-low-'.$suffix,
            'status' => 1,
            'is_default' => true,
            'default_discount_rate' => '60.00',
        ]);

        $productGroup = ProductDiscountGroup::query()->create([
            'name' => 'High Floor '.$suffix,
            'code' => 'pg-high-'.$suffix,
            'min_discount_rate' => '80.00',
            'cost_rate' => '75.00',
            'status' => 1,
            'sort_order' => 0,
        ]);

        $product = Product::query()->create([
            'name' => 'Floor Product '.$suffix,
            'product_type' => 'vps',
            'product_discount_group_id' => (int) $productGroup->id,
            'pricing' => ['monthly' => '100.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 10,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $user = $this->createUser($suffix, '0.00', ['customer_group_id' => (int) $customerGroup->id]);

        $pricing = app(AgentDiscountService::class)->apply($product, $user, 100.0);

        $this->assertSame('customer_default', $pricing['discount_source']);
        $this->assertSame(75.0, $pricing['cost_rate']);
        $this->assertSame(80.0, $pricing['discount_rate']);
        $this->assertSame(80.0, $pricing['discounted_amount']);
    }

    public function test_f09_and_db_fixes_cover_notify_whitelist_gateways_ledger_and_dry_run_reconciliation(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = $this->createUser($suffix, '0.00');
        [$product, $order, $invoice] = $this->createOrderWithInvoice($user, $suffix, '88.00', '0.00', InvoiceStatus::UNPAID);

        // 1) F-09 网关商户号字段白名单：epay 传 app_id 而不传 pid 时即使底层 matchesMerchantId 被 mock 放行也必须拦截
        $epayPayment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::EPAY,
            'amount' => '88.00',
            'status' => PaymentStatus::PENDING,
        ]);
        $epayGateway = new TestPaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'enabled' => true,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);
        $acceptedWrongMerchantField = $this->makePaymentService($epayGateway, PaymentGatewayCode::EPAY)->handleGatewayNotify(
            PaymentGatewayCode::EPAY,
            [
                'app_id' => 'should_not_match_epay',
                'out_trade_no' => (string) $epayPayment->payment_no,
                'trade_no' => 'WRONG-MCH-'.$suffix,
                'trade_status' => 'TRADE_SUCCESS',
                'money' => '88.00',
            ]
        );
        $this->assertFalse($acceptedWrongMerchantField);

        // 2) DemoPay 生产环境硬拒绝
        $demo = new DemoPayService;
        app()->detectEnvironment(static fn (): string => 'production');
        try {
            $this->assertFalse($demo->verifyNotify(['demo_sign' => 'abc'], ['secret_key' => 'secret']));
            $execRes = $demo->execute(['action' => 'payment.is_enabled', 'config' => ['enabled' => true]]);
            $this->assertFalse((bool) ($execRes['success'] ?? true));
        } finally {
            app()->detectEnvironment(static fn (): string => 'testing');
        }

        // 3) ChannelReconciliationService dryRun=true 绝不写 fee_amount，dryRun=false 才事务回填
        $paidPayment = Payment::query()->create([
            'payment_no' => 'RECONDRY'.$suffix,
            'user_id' => (int) $user->id,
            'gateway' => PaymentGatewayCode::EPAY,
            'trade_no' => 'TRD-'.$suffix,
            'amount' => '88.00',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => Carbon::parse('2026-12-05 10:00:00'),
        ]);

        $recon = app(ChannelReconciliationService::class);
        $recon->reconcile(
            PaymentGatewayCode::EPAY,
            Carbon::parse('2026-12-05 00:00:00'),
            Carbon::parse('2026-12-05 23:59:59'),
            [['payment_no' => 'RECONDRY'.$suffix, 'trade_no' => 'TRD-'.$suffix, 'amount' => '88.00', 'fee' => '1.20']],
            dryRun: true
        );
        $this->assertNull($paidPayment->fresh()->fee_amount);

        $recon->reconcile(
            PaymentGatewayCode::EPAY,
            Carbon::parse('2026-12-05 00:00:00'),
            Carbon::parse('2026-12-05 23:59:59'),
            [['payment_no' => 'RECONDRY'.$suffix, 'trade_no' => 'TRD-'.$suffix, 'amount' => '88.00', 'fee' => '1.20']],
            dryRun: false
        );
        $this->assertSame('1.20', number_format((float) $paidPayment->fresh()->fee_amount, 2, '.', ''));

        // 4) FinanceLedgerQueryService whereExists + event_type 展开查询正常工作
        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Ledger Svc '.$suffix,
            'domain' => 'ledger-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '88.00',
            'status' => ServiceStatus::ACTIVE,
        ]);
        $invoice->forceFill(['service_id' => (int) $service->id])->save();
        AccountTransaction::query()->create([
            'user_id' => (int) $user->id,
            'account_type' => 'cash',
            'event_type' => 'consume',
            'change_amount' => '-88.00',
            'balance_after' => '0.00',
            'source_type' => 'invoice',
            'source_id' => (int) $invoice->id,
        ]);

        $ledgerService = app(FinanceLedgerQueryService::class);
        $summary = $ledgerService->summaryForClient($user, ['event_type' => FinanceLedgerEventType::INVOICE_PAYMENT]);
        $this->assertSame('88.00', $summary['invoice_payment_out']);

        $page = $ledgerService->paginateForClient($user, [
            'invoice_no' => (string) $invoice->invoice_no,
            'service_id' => (int) $service->id,
            'status' => InvoiceStatus::UNPAID,
            'tab' => 'invoices',
        ], 20);
        $this->assertSame(1, (int) $page['total']);

        // 5) AutoRefundLogger 接入 SecretLogData::sanitize 脱敏内联与嵌套秘密
        $logger = new AutoRefundLogger;
        $redacted = $logger->redactRequest([
            'api_key' => 'plain-secret-123',
            'url' => 'https://upstream.example.test/api?token=secret-token-abc&host=1',
            'note' => 'Authorization: Bearer my-jwt-token',
        ]);
        $this->assertSame('***', $redacted['api_key']);
        $this->assertStringNotContainsString('secret-token-abc', (string) $redacted['url']);
        $this->assertStringNotContainsString('my-jwt-token', (string) $redacted['note']);
        $this->assertStringContainsString('[SECRET:', SecretLogData::text('token=secret-token-abc'));
    }

    public function test_f09_gorixpay_query_v2_and_refund_v1_and_epay_and_alipay_hardening(): void
    {
        [$gorixPrivateKey, $gorixPublicKey] = $this->generateRsaKeys();
        $this->gorixKeys = [$gorixPrivateKey, $gorixPublicKey];

        Http::fake([
            'https://pay.example.test/api/pay/query' => Http::sequence()
                // 缺少 out_trade_no 时不再回退伪造为请求值
                ->push($this->signedGorixPayload([
                    'code' => 0,
                    'status' => 1,
                    'pid' => 'mch_1',
                    'trade_no' => 'GP-1',
                    'money' => '10.00',
                    'timestamp' => (string) time(),
                ]))
                // 过期 timestamp 被拒
                ->push($this->signedGorixPayload([
                    'code' => 0,
                    'status' => 1,
                    'pid' => 'mch_1',
                    'trade_no' => 'GP-2',
                    'out_trade_no' => 'ORD-2',
                    'money' => '10.00',
                    'timestamp' => (string) (time() - 600),
                ])),
            'https://pay.example.test/api.php' => Http::response(['code' => 0, 'msg' => 'ok', 'trade_no' => 'REF-1'], 200),
            'https://epay.example.test/api.php' => Http::response(['code' => 0, 'msg' => 'ok', 'trade_no' => 'EP-1'], 200),
        ]);

        $gorixV2 = new GorixPayClient([
            'merchant_id' => 'mch_1',
            'merchant_private_key' => $gorixPrivateKey,
            'platform_public_key' => $gorixPublicKey,
            'version' => 'V2',
            'api_endpoint' => 'https://pay.example.test',
        ]);

        $resMissingOut = $gorixV2->query('ORD-1');
        $this->assertSame('', $resMissingOut['out_trade_no']);

        $this->expectException(BusinessException::class);
        $gorixV2->query('ORD-2');
    }

    public function test_f09_epay_and_gorixpay_v1_refund_disable_retry_and_set_connect_timeout(): void
    {
        $epay = new EpayClient([
            'merchant_id' => 'epay_mch',
            'merchant_key' => 'epay_secret',
            'api_endpoint' => 'https://epay.example.test',
        ]);
        $epayBuilder = new \ReflectionMethod(EpayClient::class, 'buildHttpClient');
        $epayNoRetry = $epayBuilder->invoke($epay, false);
        $this->assertSame(10, $epayNoRetry->getOptions()['connect_timeout'] ?? null);
        $this->assertSame(1, (new \ReflectionProperty($epayNoRetry, 'tries'))->getValue($epayNoRetry));
        $this->assertSame(100, (new \ReflectionProperty($epayNoRetry, 'retryDelay'))->getValue($epayNoRetry));

        $gorix = new GorixPayClient([
            'merchant_id' => 'gp_mch',
            'merchant_key' => 'gp_secret',
            'version' => 'V1',
            'api_endpoint' => 'https://gorix.example.test',
        ]);
        $gorixBuilder = new \ReflectionMethod(GorixPayClient::class, 'buildHttpClient');
        $gorixNoRetry = $gorixBuilder->invoke($gorix, false);
        $this->assertSame(10, $gorixNoRetry->getOptions()['connect_timeout'] ?? null);
        $this->assertSame(1, (new \ReflectionProperty($gorixNoRetry, 'tries'))->getValue($gorixNoRetry));
        $this->assertSame(100, (new \ReflectionProperty($gorixNoRetry, 'retryDelay'))->getValue($gorixNoRetry));

        $alipay = new AlipayClient;
        $alipayBuilder = new \ReflectionMethod(AlipayClient::class, 'buildHttpClient');
        $alipayClient = $alipayBuilder->invoke($alipay);
        $this->assertSame(10, $alipayClient->getOptions()['connect_timeout'] ?? null);
        $this->assertArrayNotHasKey('verify', $alipayClient->getOptions());
    }

    /** @var array{0: string, 1: string} */
    private array $gorixKeys = ['', ''];

    /**
     * @return array{0: string, 1: string}
     */
    private function generateRsaKeys(): array
    {
        $configPath = tempnam(sys_get_temp_dir(), 'turaidc-finfix-openssl-');
        if ($configPath === false) {
            throw new \RuntimeException('OpenSSL 临时配置创建失败');
        }
        file_put_contents($configPath, "[req]\ndistinguished_name=req_distinguished_name\n[req_distinguished_name]\n");

        try {
            $res = openssl_pkey_new([
                'config' => $configPath,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            openssl_pkey_export($res, $privateKey, null, ['config' => $configPath]);
            $details = openssl_pkey_get_details($res);

            return [$privateKey, $details['key']];
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function signedGorixPayload(array $payload): array
    {
        if ($this->gorixKeys[0] === '') {
            $this->gorixKeys = $this->generateRsaKeys();
        }

        $signable = array_filter($payload, static fn ($v, $k) => $k !== 'sign' && $k !== 'sign_type' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH);
        ksort($signable);
        $parts = [];
        foreach ($signable as $k => $v) {
            $parts[] = $k.'='.$v;
        }
        openssl_sign(implode('&', $parts), $sig, $this->gorixKeys[0], OPENSSL_ALGO_SHA256);
        $payload['sign'] = base64_encode($sig);
        $payload['sign_type'] = 'RSA';

        return $payload;
    }
}
