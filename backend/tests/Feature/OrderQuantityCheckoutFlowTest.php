<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Exceptions\BusinessException;
use App\Http\Requests\Open\V2\OpenOrderStoreRequest;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use App\Services\Site\SiteProductQuoteService;
use App\Services\System\OperationLogService;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderQuantityCheckoutFlowTest extends TestCase
{
    public function test_invoice_creation_api_rejects_multiple_quantity_before_checkout(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "order-quantity-api-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '137'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/v2/client/invoices', [
            'product_id' => 1,
            'billing_cycle' => 'monthly',
            'quantity' => 2,
            'quote_token' => str_repeat('q', 20),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['quantity']]]);
    }

    public function test_checkout_rejects_multiple_quantity_to_prevent_partial_provisioning(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "order-quantity-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '139'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);

        $product = Product::query()->create([
            'name' => 'Bulk VPS Plan',
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '10.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 10,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $checkoutSecurity = new CheckoutSecurityService;
        $invoiceService = new InvoiceService;

        $productCatalogService = $this->createMock(ProductCatalogService::class);
        $productCatalogService->expects($this->never())
            ->method('assertProductCanBeProvisioned');

        $couponService = $this->createMock(CouponService::class);
        $couponService->method('reserveOwnedCouponForInvoice')->willReturn([]);

        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->method('write');

        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->method('notifyInvoicePaidAfterResponse');

        $checkoutService = new CheckoutService(
            $invoiceService,
            $this->createMock(PaymentService::class),
            $productCatalogService,
            $checkoutSecurity,
            $couponService,
            $operationLogService,
            $adminOrderNotificationService,
        );

        $quote = $checkoutService->quote($product, 'monthly', [], 2);
        $quotePayload = array_merge($quote, [
            'subtotal_amount' => $quote['total_amount'],
        ]);
        $tokenData = $checkoutSecurity->issueQuoteToken($product->id, 'monthly', [], $quotePayload);

        try {
            $checkoutService->create($user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => 'monthly',
                'quantity' => 2,
                'config' => [],
                'quote_token' => (string) ($tokenData['quote_token'] ?? ''),
            ], [
                'idempotency_key' => 'order-quantity-'.$suffix,
                'trace_id' => 'trace-order-quantity-'.$suffix,
            ]);

            $this->fail('多数量结算必须被拒绝');
        } catch (BusinessException $exception) {
            // 拆台履约落地前一律拦截 quantity > 1，防止收 N 倍款/库存却只开通 1 台并锁定 N 倍续费基价
            $this->assertSame('当前暂不支持单笔订单多件开通，请分单下单', $exception->getMessage());
        }

        $this->assertDatabaseMissing('invoices', ['user_id' => (int) $user->id]);
        $this->assertDatabaseMissing('orders', ['user_id' => (int) $user->id]);
    }

    public function test_checkout_and_open_order_request_reject_multiple_quantity_even_when_allow_qty_enabled(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "order-allow-qty-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '139'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);

        $product = Product::query()->create([
            'name' => 'AllowQty Flagged VPS Plan',
            'product_type' => 'server',
            'pricing' => ['monthly' => '99.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 10,
            'allow_qty' => 1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        // allow_qty 标志字段仍正常存取
        $this->assertSame(1, (int) $product->fresh()->allow_qty);

        // OpenOrderStoreRequest 收口 quantity <= 1
        $openRules = (new OpenOrderStoreRequest)->rules();
        $openValidator = Validator::make([
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quote_token' => str_repeat('q', 24),
            'idempotency_key' => 'open-qty-'.$suffix,
            'quantity' => 2,
        ], $openRules);
        $this->assertTrue($openValidator->fails());
        $this->assertArrayHasKey('quantity', $openValidator->errors()->toArray());

        $checkoutSecurity = new CheckoutSecurityService;
        $invoiceService = new InvoiceService;
        $productCatalogService = $this->createMock(ProductCatalogService::class);
        $productCatalogService->method('assertProductCanBeProvisioned');
        $couponService = $this->createMock(CouponService::class);
        $couponService->method('reserveOwnedCouponForInvoice')->willReturn([]);
        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->method('write');
        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->method('notifyInvoicePaidAfterResponse');

        $checkoutService = new CheckoutService(
            $invoiceService,
            $this->createMock(PaymentService::class),
            $productCatalogService,
            $checkoutSecurity,
            $couponService,
            $operationLogService,
            $adminOrderNotificationService,
        );

        // 即使商品 allow_qty=1，quantity=2 也必须被 CheckoutService::create 明确拦截
        $quote2 = $checkoutService->quote($product, 'monthly', [], 2);
        $token2 = $checkoutSecurity->issueQuoteToken($product->id, 'monthly', [], $quote2 + ['subtotal_amount' => $quote2['total_amount']]);

        try {
            $checkoutService->create($user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => 'monthly',
                'quantity' => 2,
                'config' => [],
                'quote_token' => (string) ($token2['quote_token'] ?? ''),
            ], [
                'idempotency_key' => 'allow-qty-reject-'.$suffix,
                'trace_id' => 'trace-allow-qty-reject-'.$suffix,
            ]);
            $this->fail('allow_qty=1 时 quantity=2 仍必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame('当前暂不支持单笔订单多件开通，请分单下单', $exception->getMessage());
            $this->assertSame(422, $exception->getCode());
        }

        // quantity=1 正常路径保持可用
        $quote1 = $checkoutService->quote($product, 'monthly', [], 1);
        $token1 = $checkoutSecurity->issueQuoteToken($product->id, 'monthly', [], $quote1);
        $invoice = $checkoutService->create($user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => [],
            'quote_token' => (string) ($token1['quote_token'] ?? ''),
        ], [
            'idempotency_key' => 'allow-qty-ok-'.$suffix,
            'trace_id' => 'trace-allow-qty-ok-'.$suffix,
        ]);

        $this->assertSame(1, (int) $invoice->quantity);
        $this->assertSame('99.00', (string) $invoice->amount);
    }

    public function test_invoice_checkout_persists_full_instance_spec_snapshot(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "invoice-spec-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '136'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);

        $product = Product::query()->create([
            'name' => '西安云电脑 A型',
            'remark' => '通用NAT',
            'product_type' => 'server',
            'pricing' => ['monthly' => '5.00'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'field' => 'cpu',
                    'option_type' => 6,
                    'sub' => [
                        ['id' => '2', 'option_name_first' => '2', 'option_name' => '2核', 'hidden' => 0],
                    ],
                ],
                [
                    'field' => 'memory',
                    'option_type' => 8,
                    'sub' => [
                        ['id' => '1024', 'option_name_first' => '1024', 'option_name' => '1G', 'hidden' => 0],
                    ],
                ],
            ],
            'purchase_requires' => [],
            'stock' => 10,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        Setting::setValue('product', 'instance_spec_catalog', json_encode([
            [
                'id' => 'spec_nat_2c1g',
                'value' => 'nat_2c1g',
                'text' => '通用NAT',
                'status' => '展示中',
                'bindings' => [
                    [
                        'product_id' => (int) $product->id,
                        'status' => 1,
                    ],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $checkoutSecurity = new CheckoutSecurityService;
        $invoiceService = new InvoiceService;

        $productCatalogService = $this->createMock(ProductCatalogService::class);
        $productCatalogService->method('assertProductCanBeProvisioned');

        $couponService = $this->createMock(CouponService::class);
        $couponService->method('reserveOwnedCouponForInvoice')->willReturn([]);

        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->method('write');

        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->method('notifyInvoicePaidAfterResponse');

        $checkoutService = new CheckoutService(
            $invoiceService,
            $this->createMock(PaymentService::class),
            $productCatalogService,
            $checkoutSecurity,
            $couponService,
            $operationLogService,
            $adminOrderNotificationService,
        );

        $config = [
            'cpu' => '2',
            'memory' => '1024',
        ];
        $quote = $checkoutService->quote($product, 'monthly', $config, 1);
        $tokenData = $checkoutSecurity->issueQuoteToken($product->id, 'monthly', $config, $quote);

        $invoice = $checkoutService->create($user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => $config,
            'quote_token' => (string) ($tokenData['quote_token'] ?? ''),
        ], [
            'idempotency_key' => 'invoice-spec-'.$suffix,
            'trace_id' => 'trace-invoice-spec-'.$suffix,
        ]);

        $invoice->refresh()->load('order');

        // 选购页规格亮点上线后（79cac9d「商品名移除规格 slug 后缀」），商品名不再拼接
        // 「-2vcpu-1gib」这类规格 slug：规格由 instance_spec_catalog 文本承载，商品名只回
        // 实例规格文本，避免同一页出现两种规格口径
        $this->assertSame('通用NAT', (string) $invoice->product_spec_snapshot);
        $this->assertSame('通用NAT', (string) $invoice->order?->product_spec_snapshot);
        $this->assertStringNotContainsString('-2vcpu', (string) $invoice->product_spec_snapshot);
    }

    #[DataProvider('rangeOptionShapes')]
    public function test_range_quantity_matches_quote_checkout_snapshots_and_upstream_mapping(array $shape): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "invoice-range-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '138'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);
        $product = Product::query()->create([
            'name' => '区间计费商品',
            'product_type' => 'server',
            'pricing' => ['monthly' => '5.00'],
            'setup_fee' => '0.00',
            'config_options' => [$shape + [
                'id' => 3101,
                'field' => 'bw',
                'name' => '带宽',
                'qty_minimum' => 0,
                'qty_maximum' => 100,
                'qty_stage' => 10,
                'sub' => [['id' => 3102, 'option_name_first' => '50', 'qty_minimum' => 50, 'qty_maximum' => 100, 'pricing' => ['monthly' => '1.50']]],
            ]],
            'purchase_requires' => [],
            'stock' => 10,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $quoteService = app(SiteProductQuoteService::class);
        $checkout = app(CheckoutService::class);

        foreach ([20, 101] as $outOfRange) {
            try {
                $quoteService->quoteForUser($product, ['billing_cycle' => 'monthly', 'config' => ['bw' => $outOfRange]], $user);
                $this->fail('范围外的数量不得签发报价');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('超出可选范围', $exception->getMessage());
            }
        }

        $quote = $quoteService->quoteForUser($product, ['billing_cycle' => 'monthly', 'config' => ['bw' => 50]], $user);
        // 数量型配置项按「ceil(数量 / 步长) × 单价」计费（qty_minimum 仅作起售量）：
        // bw=50, qty_stage=10 -> 5 × 1.50 = 7.50；bw=100 -> 10 × 1.50 = 15.00
        $this->assertSame('7.50', $quote['config_amount']);
        $this->assertSame('15.00', $checkout->quote($product, 'monthly', ['bw' => 100])['config_amount']);

        $orderData = [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quote_token' => $quote['quote_token'],
        ];
        try {
            $checkout->create($user->id, $orderData + ['config' => ['bw' => 20]], ['idempotency_key' => "range-invalid-{$suffix}"]);
            $this->fail('范围外的数量不得建单');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('超出可选范围', $exception->getMessage());
        }
        $this->assertDatabaseMissing('invoices', ['user_id' => (int) $user->id]);
        $this->assertDatabaseMissing('orders', ['user_id' => (int) $user->id]);
        $this->assertSame(10, (int) $product->refresh()->stock);

        $invoice = $checkout->create($user->id, $orderData + ['config' => ['bw' => 50]], ['idempotency_key' => "range-valid-{$suffix}"]);
        $invoice->refresh()->load('order');

        $this->assertSame('12.50', (string) $invoice->amount);
        $this->assertSame(50, $invoice->config_snapshot['bw']);
        $this->assertSame('7.50', $invoice->config_pricing_snapshot['config_amount']);
        $this->assertSame('50', $invoice->config_pricing_snapshot['items'][0]['value']);
        $this->assertSame(50, $invoice->order?->config_snapshot['bw']);

        $map = new \ReflectionMethod(ProvisionService::class, 'buildUpstreamConfigOptionMap');
        $this->assertSame([3101 => 50], $map->invoke(app(ProvisionService::class), $product, $invoice->order?->config_snapshot));
    }

    public static function rangeOptionShapes(): array
    {
        return [
            '标准数量类型' => [['option_type' => 11]],
            '显式区间模式' => [['option_type' => 0, 'option_mode' => 'range']],
        ];
    }

    public function test_quote_token_and_fingerprint_include_quantity(): void
    {
        $service = new CheckoutSecurityService;
        $quotePayload = [
            'quantity' => 2,
            'subtotal_amount' => '198.00',
            'total_amount' => '198.00',
            'base_amount' => '198.00',
            'config_amount' => '0.00',
            'setup_fee' => '0.00',
            'discount_amount' => '0.00',
        ];

        $token = $service->issueQuoteToken(10, 'monthly', [], $quotePayload);

        $service->assertQuoteToken(
            (string) ($token['quote_token'] ?? ''),
            10,
            'monthly',
            2,
            [],
            '198.00',
            '198.00',
            0,
        );

        $this->assertNotSame(
            $service->buildCheckoutFingerprint(10, 'monthly', 1, [], 0),
            $service->buildCheckoutFingerprint(10, 'monthly', 2, [], 0),
        );
    }

    public function test_process_paid_order_fulfillment_skips_missing_referral_profile_table(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "order-paid-flow-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '138'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => 'Auto Provision Test Host',
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 1,
        ]);

        $order = Order::query()->create([
            'order_no' => 'ORDPAIDFLOW'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '未配置规格 #'.(int) $product->id,
            'product_type_snapshot' => (string) $product->product_type,
            'type' => 'new',
            'amount' => '9.90',
            'discount' => '0.00',
            'paid_amount' => '9.90',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => [],
            'config_pricing_snapshot' => [],
            'status' => 1,
            'paid_at' => now(),
        ]);

        Invoice::query()->create([
            'invoice_no' => 'INVPAIDFLOW'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'type' => 'new',
            'amount' => '9.90',
            'paid_amount' => '9.90',
            'status' => 1,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);

        $provisionService = $this->createMock(ProvisionService::class);
        $provisionService->expects($this->once())
            ->method('processPaidOrder')
            ->with($this->callback(fn (Order $candidate): bool => (int) $candidate->id === (int) $order->id));

        $paymentService = new PaymentService(
            $provisionService,
            $this->makePaymentGatewayManagerForTest(),
            $this->createMock(ServiceRenewService::class),
            $this->createMock(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            $this->createMock(CouponService::class),
            new InvoiceService,
        );

        $paymentService->processPaidOrderFulfillmentById((int) $order->id);

        $this->assertDatabaseHas('orders', [
            'id' => (int) $order->id,
            'status' => 1,
        ]);
    }

    public function test_handle_paid_invoice_processes_renew_orders_synchronously(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => "order-renew-sync-{$suffix}@example.com",
            'password' => 'secret123',
            'phone' => '137'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);

        $product = Product::query()->create([
            'name' => '续费同步测试商品',
            'product_type' => 'server',
            'pricing' => ['monthly' => '16.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 1,
        ]);

        $order = Order::query()->create([
            'order_no' => 'ORDRENEWSYNC'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => '未配置规格 #'.(int) $product->id,
            'product_type_snapshot' => (string) $product->product_type,
            'type' => 'renew',
            'amount' => '16.00',
            'discount' => '0.00',
            'paid_amount' => '16.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config_snapshot' => [],
            'config_pricing_snapshot' => [],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'order_id' => (int) $order->id,
            'name' => 'Renew Sync Test Service',
            'domain' => 'renew-sync.example.com',
            'billing_cycle' => 'monthly',
            'amount' => '16.00',
            'status' => 1,
            'provision_data' => [
                'supplier_id' => '1',
                'upstream_host_id' => 58376,
            ],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);

        $order->forceFill([
            'service_id' => (int) $service->id,
        ])->save();

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVRENEWSYNC'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'type' => 'renew',
            'amount' => '16.00',
            'paid_amount' => '16.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);

        $serviceRenewService = $this->createMock(ServiceRenewService::class);

        $dispatcher = $this->createMock(PaidOrderBusinessFlowDispatcher::class);
        $dispatcher->expects($this->once())
            ->method('dispatchPaidInvoice')
            ->with(
                $this->callback(fn (Invoice $candidate): bool => (int) $candidate->id === (int) $invoice->id),
                'trace-renew-sync-'.$suffix
            );

        $couponService = $this->createMock(CouponService::class);
        $couponService->expects($this->once())
            ->method('syncInvoiceCouponUsageAfterResponse')
            ->with($this->callback(fn (Invoice $candidate): bool => (int) $candidate->id === (int) $invoice->id));

        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->expects($this->once())
            ->method('notifyInvoicePaidAfterResponse')
            ->with($this->callback(fn (Invoice $candidate): bool => (int) $candidate->id === (int) $invoice->id));

        $paymentService = new PaymentService(
            $this->createMock(ProvisionService::class),
            $this->makePaymentGatewayManagerForTest(),
            $serviceRenewService,
            $this->createMock(ReferralService::class),
            $dispatcher,
            $adminOrderNotificationService,
            $couponService,
            new InvoiceService,
        );

        $paymentService->handlePaidInvoice($invoice, 'trace-renew-sync-'.$suffix);
    }

    /**
     * 商品开启 require_verification 时，未实名用户在下单流程中应被拦截。
     *
     * 实名是按商品维度的开关，未开启的商品不拦截（覆盖见 ProductPurchaseRequiresCheckoutTest）。
     */
    public function test_checkout_service_requires_verified_user_for_new_purchase_when_product_flag_enabled(): void
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => 'invoice-verify-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Invoice Verify',
            'is_verified' => 0,
            'verification_status' => 0,
        ]);

        $product = Product::query()->create([
            'name' => 'Invoice Verify Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '66.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => ['require_verification' => true],
            'stock' => 8,
            'status' => 1,
            'sort_order' => 0,
            'provision_module' => null,
            'auto_setup' => 0,
        ]);

        $checkoutSecurity = new CheckoutSecurityService;
        $invoiceService = new InvoiceService;

        $productCatalogService = $this->createMock(ProductCatalogService::class);
        $productCatalogService->method('assertProductCanBeProvisioned');

        $couponService = $this->createMock(CouponService::class);
        $couponService->method('reserveOwnedCouponForInvoice')->willReturn([]);

        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->method('write');

        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->method('notifyInvoicePaidAfterResponse');

        $checkoutService = new CheckoutService(
            $invoiceService,
            $this->createMock(PaymentService::class),
            $productCatalogService,
            $checkoutSecurity,
            $couponService,
            $operationLogService,
            $adminOrderNotificationService,
        );

        $quote = $checkoutService->quote($product, 'monthly', [], 1);
        $tokenData = $checkoutSecurity->issueQuoteToken($product->id, 'monthly', [], $quote);

        try {
            $checkoutService->create($user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => 'monthly',
                'quantity' => 1,
                'config' => [],
                'quote_token' => (string) ($tokenData['quote_token'] ?? ''),
            ], [
                'idempotency_key' => 'invoice-verify-'.$suffix,
                'trace_id' => 'trace-invoice-verify-'.$suffix,
            ]);

            $this->fail('Expected BusinessException was not thrown.');
        } catch (BusinessException $exception) {
            $this->assertSame(40301, $exception->getErrorCode());
            $this->assertStringContainsString('实名认证', $exception->getMessage());
        }
    }
}
