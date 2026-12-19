<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use Tests\Fakes\TestPaymentGateway;
use Tests\TestCase;

/**
 * 原路退款要求在 DB::transactionLevel() === 0 的独立事务边界发起，
 * 不能包在 DatabaseTransactions 内执行。
 */
class OriginalRefundDuplicateCreditTest extends TestCase
{
    public function test_f08_normal_alipay_with_duplicate_credited_payment_still_allows_refunding_primary(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'fin-dup-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'FinDup '.$suffix,
        ]);
        $user->forceFill(['balance' => '0.00'])->save();

        $product = Product::query()->create([
            'name' => 'FinDup Product '.$suffix,
            'product_type' => 'vps',
            'pricing' => ['monthly' => '60.00'],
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
            'amount' => '60.00',
            'discount' => '0.00',
            'paid_amount' => '60.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => [],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'product_id' => (int) $product->id,
            'type' => 'new_purchase',
            'amount' => '60.00',
            'discount' => '0.00',
            'paid_amount' => '60.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);

        $primary = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'trade_no' => 'PRI-'.$suffix,
            'amount' => '60.00',
            'status' => PaymentStatus::SUCCESS,
            'callback_raw' => ['source' => 'alipay_notify'],
        ]);
        Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'trade_no' => 'DUP-'.$suffix,
            'amount' => '60.00',
            'status' => PaymentStatus::SUCCESS,
            'callback_raw' => [
                'credited_to_balance' => true,
                'duplicate_paid' => true,
            ],
        ]);

        $gateway = new TestPaymentGateway(['key' => PaymentGatewayCode::ALIPAY, 'enabled' => true]);
        $result = $this->makePaymentService($gateway)->refundOrder(
            $order->fresh(['invoice']),
            ['refund_method' => 'original'],
            ['operator_type' => 'admin', 'operator_id' => 1, 'operator_name' => 'tester', 'trace_id' => 'f08-primary-'.$suffix]
        );

        $this->assertFalse((bool) ($result['already_refunded'] ?? false));
        $this->assertSame(PaymentStatus::REFUNDED, (int) $primary->fresh()->status);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $invoice->fresh()->status);
        $this->assertDatabaseHas('refunds', [
            'payment_id' => (int) $primary->id,
            'invoice_id' => (int) $invoice->id,
            'refund_method' => 'original',
        ]);
    }

    private function makePaymentService(PaymentGatewayInterface $gateway): PaymentService
    {
        return new PaymentService(
            $this->createMock(ProvisionService::class),
            $this->makePaymentGatewayManagerForTest($gateway),
            $this->createMock(ServiceRenewService::class),
            app(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            app(CouponService::class),
            new InvoiceService,
        );
    }
}
