<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Constants\UserCouponStatus;
use App\Exceptions\BusinessException;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiDriver;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Tests\TestCase;

class ServiceRenewCouponRegressionTest extends TestCase
{
    public function test_it_cancels_stale_pending_renew_invoice_before_creating_coupon_invoice(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $couponCode = 'CPNRENEW'.strtoupper($suffix);

        $user = User::query()->create([
            'email' => 'renew-coupon-'.$suffix.'@example.com',
            'password' => 'secret123',
            'phone' => '137'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'Renew Coupon Product',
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
            'order_id' => null,
            'name' => 'Renewable Service',
            'domain' => 'renew-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);

        $coupon = Coupon::query()->create([
            'name' => 'Renew Coupon',
            'code' => $couponCode,
            'distribution_type' => 'public',
            'discount_scope' => 'renew',
            'discount_type' => 'fixed',
            'discount_value' => '5.00',
            'min_amount' => '0.00',
            'used_count' => 0,
            'status' => 1,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);

        $userCoupon = UserCoupon::query()->create([
            'coupon_id' => (int) $coupon->id,
            'user_id' => (int) $user->id,
            'receive_type' => 'claim',
            'status' => UserCouponStatus::OWNED,
            'claimed_at' => now()->subHour(),
        ]);

        $existingOrder = Order::query()->create([
            'order_no' => 'RENEWOLD'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '未配置规格 #'.(int) $product->id,
            'product_type_snapshot' => (string) $product->product_type,
            'service_id' => (int) $service->id,
            'type' => 'renew',
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'coupon_code' => $couponCode,
            'amount' => '20.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'config_snapshot' => [],
            'coupon_snapshot' => [],
            'status' => OrderStatus::PENDING,
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVRENEW'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'order_id' => (int) $existingOrder->id,
            'service_id' => (int) $service->id,
            'type' => 'renew',
            'amount' => '20.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'coupon_code' => $couponCode,
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDay(),
        ]);

        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $existingOrder->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => 'alipay',
            'amount' => '20.00',
            'status' => PaymentStatus::PENDING,
        ]);

        $couponPayload = [
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'code' => $couponCode,
            'discount_amount' => '5.00',
        ];

        $couponService = $this->createMock(CouponService::class);
        // 续费建单在"事务外预判 + 服务行锁内重查"两阶段都会比对优惠金额，
        // 允许 previewOwnedCoupon 至少调用一次，适配既有两阶段复用检查。
        $couponService->expects($this->atLeastOnce())
            ->method('previewOwnedCoupon')
            ->with(
                (int) $userCoupon->id,
                (int) $user->id,
                $this->callback(fn (Product $candidate): bool => (int) $candidate->id === (int) $product->id),
                'monthly',
                20.0,
                'renew',
                (int) $invoice->id
            )
            ->willReturn($couponPayload);
        $couponService->expects($this->once())
            ->method('reserveOwnedCouponForInvoice')
            ->with(
                (int) $userCoupon->id,
                (int) $user->id,
                $this->callback(fn (Product $candidate): bool => (int) $candidate->id === (int) $product->id),
                'monthly',
                20.0,
                'renew'
            )
            ->willReturn($couponPayload);
        $couponService->expects($this->once())
            ->method('releaseInvoiceCoupon')
            ->with($this->callback(fn (Invoice $candidate): bool => (int) $candidate->id === (int) $invoice->id));

        $paymentService = $this->createMock(PaymentService::class);
        $paymentService->expects($this->once())
            ->method('syncProjection')
            ->with($this->callback(fn (Payment $candidate): bool => (int) $candidate->id === (int) $payment->id));

        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->expects($this->once())->method('write');
        $operationLogService->expects($this->once())->method('writeServiceConsoleLog');

        $this->app->instance(CouponService::class, $couponService);
        $this->app->instance(PaymentService::class, $paymentService);
        $this->app->instance(InvoiceService::class, new InvoiceService);
        $this->app->instance(ProductCatalogService::class, $this->createMock(ProductCatalogService::class));
        $this->app->instance(CheckoutSecurityService::class, new CheckoutSecurityService);
        $this->app->instance(OperationLogService::class, $operationLogService);
        $this->app->instance(AdminOrderNotificationService::class, $this->createMock(AdminOrderNotificationService::class));

        $renewService = new ServiceRenewService(
            new InvoiceService,
            new ProviderResolver(
                new ProviderRegistry([
                    new HostingPanelApiDriver($this->createMock(HostingPanelApiTransport::class)),
                ])
            ),
            $couponService,
            $operationLogService,
            $this->createMock(SettingService::class),
            $this->createMock(NotificationService::class),
        );

        $newInvoice = $renewService->createRenewInvoiceForUser(
            $user,
            (int) $service->id,
            'monthly',
            (int) $userCoupon->id,
            [
                'actor_type' => 'client',
                'actor_user_id' => (int) $user->id,
                'actor_name' => (string) $user->email,
                'trace_id' => 'renew-coupon-'.$suffix,
            ]
        );

        $this->assertDatabaseHas('invoices', [
            'id' => (int) $invoice->id,
            'status' => InvoiceStatus::CANCELLED,
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::FAILED,
        ]);

        $this->assertNotSame((int) $invoice->id, (int) $newInvoice->id);
        $this->assertDatabaseHas('invoices', [
            'id' => (int) $newInvoice->id,
            'service_id' => (int) $service->id,
            'status' => InvoiceStatus::UNPAID,
            'coupon_id' => (int) $coupon->id,
            'user_coupon_id' => (int) $userCoupon->id,
            'discount' => '5.00',
            'amount' => '15.00',
        ]);
    }

    public function test_per_user_limit_renew_coupon_reuses_and_switches_cycles_without_self_lock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'renew-limit-'.$suffix.'@example.com',
            'password' => 'secret123',
            'phone' => '138'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'Renew Limit Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '20.00', 'annually' => '240.00'],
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
            'name' => 'Limit Renewable Service',
            'domain' => 'limit-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);

        $coupon = Coupon::query()->create([
            'name' => 'Per User Limit 1 Renew Coupon',
            'code' => 'LIM1'.strtoupper($suffix),
            'distribution_type' => 'public',
            'discount_scope' => 'renew',
            'discount_type' => 'fixed',
            'discount_value' => '5.00',
            'min_amount' => '0.00',
            'per_user_limit' => 1,
            'used_count' => 0,
            'status' => 1,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);

        $userCoupon = UserCoupon::query()->create([
            'coupon_id' => (int) $coupon->id,
            'user_id' => (int) $user->id,
            'receive_type' => 'claim',
            'status' => UserCouponStatus::OWNED,
            'claimed_at' => now()->subHour(),
        ]);

        $renewService = app(ServiceRenewService::class);

        // 1. 首次创建月付续费单（带 per_user_limit=1 优惠券）
        $firstInvoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly', (int) $userCoupon->id);
        $this->assertSame('15.00', number_format((float) $firstInvoice->amount, 2, '.', ''));

        // 1.1 重开本服务续费预览弹窗：即使券处于 reserved_until 预留期且 per_user_limit=1，仍应展示并可预览折后价
        $previewSameService = $renewService->previewForUser($user, (int) $service->id, 'monthly', (int) $userCoupon->id);
        $this->assertContains(
            (int) $userCoupon->id,
            array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), (array) ($previewSameService['available_coupons'] ?? []))
        );
        $this->assertSame((int) $userCoupon->id, (int) ($previewSameService['selected_user_coupon_id'] ?? 0));
        $this->assertSame('5.00', (string) ($previewSameService['selected_coupon']['discount_amount'] ?? ''));

        // 1.2 同一用户的另一台服务打开续费预览弹窗：已被当前服务预占的券仍不可选，保持防双花边界
        $otherService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Other Renewable Service',
            'domain' => 'other-'.$suffix.'.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);
        $previewOtherService = $renewService->previewForUser($user, (int) $otherService->id, 'monthly', (int) $userCoupon->id);
        $this->assertNotContains(
            (int) $userCoupon->id,
            array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), (array) ($previewOtherService['available_coupons'] ?? []))
        );
        $this->assertSame(0, (int) ($previewOtherService['selected_user_coupon_id'] ?? 0));

        // 2. 同周期同券再次请求必须幂等复用，不得触发「已达到使用上限」自锁
        $reusedInvoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'monthly', (int) $userCoupon->id);
        $this->assertSame((int) $firstInvoice->id, (int) $reusedInvoice->id);

        // 3. 改选年付并继续使用同一张优惠券：自动取消旧月付单并释放预占券，成功创建年付单
        $annuallyInvoice = $renewService->createRenewInvoiceForUser($user, (int) $service->id, 'annually', (int) $userCoupon->id);
        $this->assertNotSame((int) $firstInvoice->id, (int) $annuallyInvoice->id);
        $this->assertSame('annually', (string) $annuallyInvoice->billing_cycle);
        $this->assertSame('5.00', number_format((float) $annuallyInvoice->discount, 2, '.', ''));
        $this->assertSame('235.00', number_format((float) $annuallyInvoice->amount, 2, '.', ''));
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $firstInvoice->fresh()->status);

        // 4. createRenewOrderForUser 复用分支与 createRenewInvoiceForUser 口径一致：停用券后拒绝继续复用
        $coupon->forceFill(['status' => 0])->save();
        try {
            $renewService->createRenewOrderForUser($user, (int) $service->id, 'annually', (int) $userCoupon->id);
            $this->fail('预期已停用优惠券在 createRenewOrderForUser 复用路径被拦截');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('已停用', $exception->getMessage());
        }
    }

    public function test_recharge_and_non_order_invoices_do_not_consume_first_order_coupon_eligibility(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'first-order-'.$suffix.'@example.com',
            'password' => 'secret123',
            'phone' => '139'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'First Order Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '50.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        // 新用户先创建充值、推荐奖励、退款等非业务消费账单，不应剥夺首单券资格
        foreach ([InvoiceType::RECHARGE, InvoiceType::REFERRAL_CREDIT, InvoiceType::REFUND, InvoiceType::DEDUCTION] as $idx => $type) {
            Invoice::query()->create([
                'invoice_no' => 'NONORD'.$idx.strtoupper($suffix),
                'user_id' => (int) $user->id,
                'type' => $type,
                'amount' => '100.00',
                'paid_amount' => '100.00',
                'status' => InvoiceStatus::PAID,
                'due_date' => now()->addDay(),
                'paid_at' => now(),
            ]);
        }

        $coupon = Coupon::query()->create([
            'name' => 'First Order Only Coupon',
            'code' => 'FIRST'.strtoupper($suffix),
            'distribution_type' => 'public',
            'discount_scope' => 'first_month',
            'discount_type' => 'fixed',
            'discount_value' => '10.00',
            'min_amount' => '0.00',
            'first_order_only' => true,
            'used_count' => 0,
            'status' => 1,
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
        ]);

        $userCoupon = UserCoupon::query()->create([
            'coupon_id' => (int) $coupon->id,
            'user_id' => (int) $user->id,
            'receive_type' => 'claim',
            'status' => UserCouponStatus::OWNED,
            'claimed_at' => now()->subHour(),
        ]);

        $payload = app(CouponService::class)->previewOwnedCoupon(
            (int) $userCoupon->id,
            (int) $user->id,
            $product,
            'monthly',
            50.0,
            'new'
        );

        $this->assertIsArray($payload);
        $this->assertSame('10.00', (string) ($payload['discount_amount'] ?? ''));
    }
}
