<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\Order;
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
    private array $createdOrderIds = [];

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdServiceIds = [];

    /** @var list<int> */
    private array $createdProductIds = [];

    protected function tearDown(): void
    {
        // 按外键依赖逆序解绑并清理测试记录，避免嵌套事务保存点与行锁冲突或脏数据残留
        if ($this->createdUserIds !== []) {
            $userInvoiceIds = DB::table('invoices')->whereIn('user_id', $this->createdUserIds)->pluck('id')->all();
            $allInvoiceIds = array_values(array_unique(array_merge($this->createdInvoiceIds, array_map('intval', $userInvoiceIds))));
            if ($allInvoiceIds !== []) {
                DB::table('refunds')->whereIn('invoice_id', $allInvoiceIds)->delete();
            }
            DB::table('account_transactions')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('operation_logs')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('payments')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('orders')->whereIn('user_id', $this->createdUserIds)->update(['service_id' => null]);
            DB::table('services')->whereIn('user_id', $this->createdUserIds)->update(['invoice_id' => null, 'order_id' => null]);
            DB::table('invoices')->whereIn('user_id', $this->createdUserIds)->update(['service_id' => null, 'order_id' => null]);
            DB::table('invoices')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('services')->whereIn('user_id', $this->createdUserIds)->delete();
            DB::table('orders')->whereIn('user_id', $this->createdUserIds)->delete();
        }
        if ($this->createdInvoiceIds !== []) {
            DB::table('refunds')->whereIn('invoice_id', $this->createdInvoiceIds)->delete();
        }
        if ($this->createdTransactionIds !== []) {
            DB::table('account_transactions')->whereIn('id', $this->createdTransactionIds)->delete();
        }
        if ($this->createdPaymentIds !== []) {
            DB::table('payments')->whereIn('id', $this->createdPaymentIds)->delete();
        }
        if ($this->createdOrderIds !== []) {
            DB::table('orders')->whereIn('id', $this->createdOrderIds)->update(['service_id' => null]);
        }
        if ($this->createdServiceIds !== []) {
            DB::table('services')->whereIn('id', $this->createdServiceIds)->update(['invoice_id' => null, 'order_id' => null]);
        }
        if ($this->createdInvoiceIds !== []) {
            DB::table('invoices')->whereIn('id', $this->createdInvoiceIds)->update(['service_id' => null, 'order_id' => null]);
            DB::table('invoices')->whereIn('id', $this->createdInvoiceIds)->delete();
        }
        if ($this->createdServiceIds !== []) {
            DB::table('services')->whereIn('id', $this->createdServiceIds)->delete();
        }
        if ($this->createdOrderIds !== []) {
            DB::table('orders')->whereIn('id', $this->createdOrderIds)->delete();
        }
        if ($this->createdProductIds !== []) {
            DB::table('products')->whereIn('id', $this->createdProductIds)->delete();
        }
        if ($this->createdUserIds !== []) {
            DB::table('user_accounts')->whereIn('user_id', $this->createdUserIds)->delete();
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

    public function test_partially_refunded_invoice_with_disabled_non_alipay_gateway_still_allows_balance_refund(): void
    {
        // 非支付宝网关（如 epay）停用/不再支持原路退款后，已部分退款的账单仍必须允许退回余额，
        // 不能因 payment.status=REFUNDED 误判为「该账单已完成退款」。
        $registry = new PaymentGatewayRegistry;
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->method('key')->willReturn(PaymentGatewayCode::EPAY);
        $gateway->method('supportsRefund')->willReturn(false);
        $registry->register($gateway);
        $this->app->instance(PaymentGatewayRegistry::class, $registry);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentService::class);
        $this->app->forgetInstance(UserService::class);

        $user = $this->makeUser();
        $invoice = $this->makeInvoice($user, [
            'status' => InvoiceStatus::PARTIALLY_REFUNDED,
            'service_id' => null,
        ]);
        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::EPAY,
            'gateway_key' => PaymentGatewayCode::EPAY,
            'trade_no' => 'TRDPART'.strtoupper(bin2hex(random_bytes(4))),
            'amount' => '20.00',
            'status' => PaymentStatus::REFUNDED,
            'paid_at' => now(),
            'callback_raw' => [],
        ]);
        $this->createdPaymentIds[] = (int) $payment->id;

        $actions = $this->resolveRefundActions($invoice->fresh(['service', 'order', 'payments']));

        $this->assertTrue($actions['can_balance'], '停用网关的部分退款账单仍应允许退回余额');
        $this->assertFalse($actions['can_original']);
        $this->assertSame('', $actions['blocked_reason']);
        $this->assertStringContainsString('部分退款账单不能再次原路退款', $actions['original_blocked_reason']);
    }

    public function test_delete_service_then_balance_refund_does_not_double_restore_stock(): void
    {
        $user = $this->makeUser();
        $product = $this->makeStockProduct(4);
        [$order, $invoice, $service] = $this->makeCheckoutOrderInvoiceService($user, $product, [
            'stock_reserved' => 1,
        ]);

        // 1. 先删服务：回补库存 4 -> 5，并在关联新购单快照标记 stock_restored=true
        app(UserService::class)->deleteService($user, (int) $service->id);
        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertTrue((bool) data_get($order->fresh()->config_snapshot ?? [], 'stock_restored', false));

        // 2. 再退余额：资源守卫默认拦截软删服务，这里显式传 enforceResourceGuard: false 走内部豁免退款路径，
        // 验证 Order 已有 stock_restored=true 时不再二次回补库存
        app(PaymentService::class)->refundInvoiceToBalance($user, $invoice->fresh(), enforceResourceGuard: false);
        $this->assertSame(5, (int) $product->fresh()->stock, '先删服务后退余额不得双倍回补库存');
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);
    }

    public function test_balance_refund_then_delete_service_does_not_double_restore_stock(): void
    {
        $user = $this->makeUser();
        $product = $this->makeStockProduct(4);
        [$order, $invoice, $service] = $this->makeCheckoutOrderInvoiceService(
            $user,
            $product,
            ['stock_reserved' => 1],
            ServiceStatus::PENDING,
            OrderStatus::PAID,
        );

        // 模拟未绑定 service_id 的待开通单先完成余额退款（库存 4 -> 5、订单置 REFUNDED + stock_restored=true），
        // 服务行本身仍保留 order_id 指向该订单。
        $order->forceFill(['service_id' => null])->save();
        $invoice->forceFill(['service_id' => null])->save();

        app(PaymentService::class)->refundInvoiceToBalance($user, $invoice->fresh());
        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertSame(OrderStatus::REFUNDED, (int) $order->fresh()->status);

        // 再删服务：通过 service.order_id 锁到已退款新购单，不得再次补库存
        app(UserService::class)->deleteService($user, (int) $service->id);
        $this->assertSame(5, (int) $product->fresh()->stock, '先退余额后删服务不得双倍回补库存');
    }

    public function test_delete_service_for_unlimited_order_after_switching_to_finite_stock_does_not_inflate_stock(): void
    {
        $user = $this->makeUser();
        // 下单时为不限量（stock=-1，stock_reserved=0, stock_unlimited_at_reserve=true），后续改为有限库存 3
        $product = $this->makeStockProduct(3);
        [$order, , $service] = $this->makeCheckoutOrderInvoiceService($user, $product, [
            'stock_reserved' => 0,
            'stock_unlimited_at_reserve' => true,
        ]);

        app(UserService::class)->deleteService($user, (int) $service->id);

        $this->assertSame(3, (int) $product->fresh()->stock, '无限库存期间下单后改有限库存，删服务不得凭空加库存');
        $this->assertTrue((bool) data_get($order->fresh()->config_snapshot ?? [], 'stock_restored', false));
    }

    public function test_delete_manual_admin_service_does_not_inflate_finite_stock(): void
    {
        $user = $this->makeUser();
        $product = $this->makeStockProduct(3);

        // 1. 带关联手工订单（admin_manual=true, source_type=manual）
        [$manualOrder, , $manualServiceWithOrder] = $this->makeCheckoutOrderInvoiceService($user, $product, [
            'admin_manual' => true,
            'source_type' => 'manual',
        ]);
        $manualServiceWithOrder->forceFill([
            'provision_data' => ['source_type' => 'manual', 'created_from_admin' => true],
        ])->save();

        app(UserService::class)->deleteService($user, (int) $manualServiceWithOrder->id);
        $this->assertSame(3, (int) $product->fresh()->stock, 'manual 手工单创建未扣库存，删服务不得误加库存');
        $this->assertTrue((bool) data_get($manualOrder->fresh()->config_snapshot ?? [], 'stock_restored', false));

        // 2. 无关联订单（create_order=0, source_type=manual）
        $manualServiceNoOrder = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'manual-no-order-'.bin2hex(random_bytes(3)),
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => ['source_type' => 'manual', 'created_from_admin' => true],
        ]);
        $this->createdServiceIds[] = (int) $manualServiceNoOrder->id;

        app(UserService::class)->deleteService($user, (int) $manualServiceNoOrder->id);
        $this->assertSame(3, (int) $product->fresh()->stock, '无订单 manual 手工服务删记录不得误加库存');

        $importedService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'imported-upstream-'.bin2hex(random_bytes(3)),
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [
                'source_type' => 'upstream',
                'existing_upstream_import' => true,
            ],
        ]);
        $this->createdServiceIds[] = (int) $importedService->id;

        app(UserService::class)->deleteService($user, (int) $importedService->id);
        $this->assertSame(3, (int) $product->fresh()->stock, '已有上游实例导入服务删记录不得误加库存');
    }

    private function makeStockProduct(int $stock): Product
    {
        $product = Product::query()->create([
            'custom_display_name' => 'refund-stock-probe-'.bin2hex(random_bytes(3)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '20.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => $stock,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->createdProductIds[] = (int) $product->id;

        return $product;
    }

    /**
     * @param  array<string, mixed>  $orderConfigSnapshot
     * @return array{0: Order, 1: Invoice, 2: Service}
     */
    private function makeCheckoutOrderInvoiceService(
        User $user,
        Product $product,
        array $orderConfigSnapshot,
        int $serviceStatus = ServiceStatus::ACTIVE,
        int $orderStatus = OrderStatus::COMPLETED,
    ): array {
        $order = Order::query()->create([
            'order_no' => Order::generateOrderNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => (string) $product->custom_display_name,
            'product_type_snapshot' => (string) $product->product_type,
            'type' => OrderType::NEW,
            'amount' => '20.00',
            'discount' => '0.00',
            'paid_amount' => '20.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => $orderConfigSnapshot,
            'config_pricing_snapshot' => [],
            'status' => $orderStatus,
            'paid_at' => now(),
        ]);
        $this->createdOrderIds[] = (int) $order->id;

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'order_id' => (int) $order->id,
            'name' => 'stock-svc-'.bin2hex(random_bytes(3)),
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => $serviceStatus,
            'provision_data' => [],
        ]);
        $this->createdServiceIds[] = (int) $service->id;

        $order->forceFill(['service_id' => (int) $service->id])->save();

        $invoice = $this->makeInvoice($user, [
            'order_id' => (int) $order->id,
            'product_id' => (int) $product->id,
            'service_id' => (int) $service->id,
            'type' => OrderType::NEW,
            'amount' => '20.00',
            'paid_amount' => '20.00',
            'status' => InvoiceStatus::PAID,
        ]);

        $service->forceFill(['invoice_id' => (int) $invoice->id])->save();

        // 写入对应余额扣款流水，确保 PaymentService::resolveBalanceRefundableAmount() 可识别可退金额 20.00
        $tx = AccountTransaction::query()->create([
            'user_id' => (int) $user->id,
            'account_type' => 'cash',
            'event_type' => FinanceLedgerEventType::INVOICE_PAYMENT,
            'source_type' => 'invoice',
            'source_id' => (int) $invoice->id,
            'change_amount' => '-20.00',
            'balance_after' => '0.00',
            'remark' => '余额支付测试',
        ]);
        $this->createdTransactionIds[] = (int) $tx->id;

        return [$order->fresh(), $invoice->fresh(), $service->fresh()];
    }

    private function resolveRefundActions(Invoice $invoice): array
    {
        $service = app(UserService::class);
        $reflection = new \ReflectionClass($service);

        $summaryMethod = $reflection->getMethod('buildInvoicePaymentSummary');
        $actionsMethod = $reflection->getMethod('resolveInvoiceRefundActions');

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
