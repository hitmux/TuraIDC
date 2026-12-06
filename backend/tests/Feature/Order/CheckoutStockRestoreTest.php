<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\System\OperationLogService;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\DemoServers\Logic\DemoServers;

/**
 * 库存预扣与恢复对称：
 * 下单仅对有限正库存（stock > 0）预扣，取消按创建时实际预扣量（stock_reserved）恢复，
 * 不能对无限库存（-1）或未预扣的订单误加库存。
 */
class CheckoutStockRestoreTest extends TestCase
{
    public function test_checkout_cancel_restores_reserved_stock_for_finite_stock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, 2);
        $checkout = $this->makeCheckoutService();

        $invoice = $this->createCheckoutInvoice($checkout, $user, $product, $suffix);

        $this->assertSame(1, (int) $product->refresh()->stock);
        $this->assertSame(1, (int) data_get($invoice->config_snapshot, 'stock_reserved', -1));

        $checkout->cancel($invoice, [
            'actor_type' => 'client',
            'trace_id' => 'trace-stock-cancel-'.$suffix,
        ]);

        $this->assertSame(2, (int) $product->refresh()->stock);
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
    }

    public function test_checkout_cancel_does_not_touch_unlimited_stock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, -1);
        $checkout = $this->makeCheckoutService();

        $invoice = $this->createCheckoutInvoice($checkout, $user, $product, $suffix);

        $this->assertSame(-1, (int) $product->refresh()->stock);
        $this->assertSame(0, (int) data_get($invoice->config_snapshot, 'stock_reserved', -1));

        $checkout->cancel($invoice, [
            'actor_type' => 'client',
            'trace_id' => 'trace-stock-cancel-unlimited-'.$suffix,
        ]);

        $this->assertSame(-1, (int) $product->refresh()->stock);
    }

    public function test_checkout_cancel_restores_when_reserved_stock_hits_zero(): void
    {
        $suffix = bin2hex(random_bytes(4));
        // 库存恰好 1：预扣后降到 0，取消时必须按记录回补到 1（不能因当前库存为 0 而漏恢复）。
        [$user, $product] = $this->createUserAndProduct($suffix, 1);
        $checkout = $this->makeCheckoutService();

        $invoice = $this->createCheckoutInvoice($checkout, $user, $product, $suffix);

        $this->assertSame(0, (int) $product->refresh()->stock);
        $this->assertSame(1, (int) data_get($invoice->config_snapshot, 'stock_reserved', -1));

        $checkout->cancel($invoice, [
            'actor_type' => 'client',
            'trace_id' => 'trace-stock-cancel-zero-'.$suffix,
        ]);

        $this->assertSame(1, (int) $product->refresh()->stock);
    }

    public function test_cancelling_a_finite_reservation_preserves_later_unlimited_stock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, 1);
        $checkout = $this->makeCheckoutService();
        $invoice = $this->createCheckoutInvoice($checkout, $user, $product, $suffix);
        $product->forceFill(['stock' => -1])->save();
        $checkout->cancel($invoice, ['actor_type' => 'client']);
        $this->assertSame(-1, (int) $product->refresh()->stock);
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $invoice->refresh()->status);
    }

    public function test_legacy_order_without_stock_reserved_preserves_historical_restore(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, 3);
        $checkout = $this->makeCheckoutService();

        $invoice = $this->createCheckoutInvoice($checkout, $user, $product, $suffix);

        // 模拟历史数据：快照缺失 stock_reserved 字段时，按历史行为（有限库存 >= 0 才回补）。
        $invoice->forceFill(['config_snapshot' => ['legacy' => true]])->save();

        $checkout->cancel($invoice, [
            'actor_type' => 'client',
            'trace_id' => 'trace-stock-cancel-legacy-'.$suffix,
        ]);

        $this->assertSame(3, (int) $product->refresh()->stock);
    }

    public function test_cancel_and_refund_release_only_units_counted_when_upstream_becomes_finite(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, -1);
        $checkout = $this->makeCheckoutService();

        $cancelled = $this->createCheckoutInvoice($checkout, $user, $product, $suffix.'-cancel');
        $second = $this->createCheckoutInvoice($checkout, $this->createUser($suffix.'-second'), $product, $suffix.'-second');
        $refundUser = $this->createUser($suffix.'-refund');
        $refunded = $this->createCheckoutInvoice($checkout, $refundUser, $product, $suffix.'-refund');
        $this->assertSame(0, $cancelled->config_snapshot['stock_reserved']);
        $this->assertTrue($cancelled->config_snapshot['stock_unlimited_at_reserve']);
        $this->assertSame(-1, $product->refresh()->stock);

        // 原始库存 2、在途占用 3：本地为 0 且有 1 件缺口。
        $this->syncFiniteUpstreamStock($product, $suffix, 2);
        $this->assertSame(0, $product->refresh()->stock);
        $observation = $product->upstreamBindings()->firstOrFail()->upstream_product_snapshot_json;
        $this->assertSame(2, $observation['stock']);
        $this->assertSame(1, $observation['stock_reservation_deficit']);

        $checkout->cancel($cancelled, ['actor_type' => 'client']);
        $this->assertSame(0, $product->refresh()->stock);
        $checkout->cancel($second, ['actor_type' => 'client']);
        $this->assertSame(1, $product->refresh()->stock);

        $refunded->forceFill(['status' => InvoiceStatus::PAID, 'paid_amount' => $refunded->amount, 'paid_at' => now()])->save();
        $refunded->order()->firstOrFail()->forceFill(['status' => OrderStatus::PAID, 'paid_amount' => $refunded->amount, 'paid_at' => now()])->save();
        Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => $refundUser->id,
            'invoice_id' => $refunded->id,
            'order_id' => $refunded->order_id,
            'gateway' => 'alipay',
            'trade_no' => 'fixture-stock-refund-'.$suffix,
            'amount' => $refunded->amount,
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now(),
        ]);
        app(PaymentService::class)->refundInvoiceToBalance($refundUser, $refunded);

        $this->assertSame(2, $product->refresh()->stock);
        $this->assertSame(InvoiceStatus::REFUNDED, (int) $refunded->refresh()->status);
        $this->assertTrue((bool) data_get($refunded->order()->firstOrFail()->config_snapshot, 'stock_restored'));
    }

    public function test_cancel_keeps_units_consumed_after_the_latest_upstream_observation(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, -1);
        $checkout = $this->makeCheckoutService();
        $cancelled = $this->createCheckoutInvoice($checkout, $user, $product, $suffix.'-cancel');
        $fulfilled = $this->createCheckoutInvoice($checkout, $this->createUser($suffix.'-fulfilled'), $product, $suffix.'-fulfilled');

        $this->syncFiniteUpstreamStock($product, $suffix, 1);
        $fulfilled->order()->firstOrFail()->forceFill(['status' => OrderStatus::COMPLETED])->save();
        $checkout->cancel($cancelled, ['actor_type' => 'client']);

        $this->assertSame(0, $product->refresh()->stock);
        $this->assertSame(0, $product->upstreamBindings()->firstOrFail()->upstream_product_snapshot_json['stock_reservation_deficit']);
    }

    public function test_invoice_without_counted_order_cannot_restore_finite_upstream_stock(): void
    {
        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, -1);
        $checkout = $this->makeCheckoutService();
        $standalone = $this->createCheckoutInvoice($checkout, $user, $product, $suffix.'-standalone');
        $standalone->order()->firstOrFail()->forceFill(['status' => OrderStatus::CANCELLED])->save();
        $standalone->forceFill(['order_id' => null, 'config_snapshot' => []])->save();
        $this->createCheckoutInvoice($checkout, $this->createUser($suffix.'-open'), $product, $suffix.'-open');
        $this->syncFiniteUpstreamStock($product, $suffix, 2);
        $this->assertSame(1, $product->refresh()->stock);

        $checkout->cancel($standalone, ['actor_type' => 'client']);

        $this->assertSame(1, $product->refresh()->stock);
        $this->assertSame(InvoiceStatus::CANCELLED, (int) $standalone->refresh()->status);
    }

    public function test_browse_can_read_cached_stock_while_another_connection_locks_the_product(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('此回归需要独立 MySQL 连接持有商品行锁');
        }

        $suffix = bin2hex(random_bytes(4));
        [$user, $product] = $this->createUserAndProduct($suffix, -1);
        $this->createCheckoutInvoice($this->makeCheckoutService(), $user, $product, $suffix);
        $sync = $this->syncFiniteUpstreamStock($product, $suffix, 3);
        $product->refresh();

        config(['database.connections.stock_test_lock' => config('database.connections.'.DB::getDefaultConnection())]);
        $locker = DB::connection('stock_test_lock');
        $oldWait = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS wait_seconds')->wait_seconds;
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $locker->beginTransaction();
        try {
            $locker->table('products')->where('id', $product->id)->lockForUpdate()->first();

            $start = hrtime(true);
            $view = $sync->applyLiveStockToProduct($product);
            $this->assertLessThan(2_000_000_000, hrtime(true) - $start);
            $this->assertSame(2, $view->getAttribute('live_stock'));
            $this->assertSame(2, $product->refresh()->stock);
        } finally {
            $locker->rollBack();
            DB::purge('stock_test_lock');
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$oldWait);
        }
    }

    private function syncFiniteUpstreamStock(Product $product, string $suffix, int $stock): ProductSyncService
    {
        $this->activateIntegrationPluginForTest('upstream', 'demo_servers');
        $supplier = Supplier::query()->create(['name' => '库存测试 '.$suffix, 'code' => 'stock-'.$suffix, 'status' => 1]);
        $writer = app(UpstreamBindingWriter::class);
        $this->assertNotNull($writer->syncSupplierBinding($supplier, ['provider_key' => 'demo_servers']));
        $this->assertNotNull($writer->syncProductBinding($product, $supplier, '1001'));

        $driver = new class($stock) extends DemoServers
        {
            public function __construct(private readonly int $stock) {}

            public function fetchBatchProductStocks(Supplier $supplier, array $productIds, int $chunkSize = 8): array
            {
                return array_fill_keys($productIds, ['stock' => $this->stock, 'stock_control' => 1]);
            }
        };
        $sync = new ProductSyncService(new ProviderResolver(new ProviderRegistry([$driver])));
        $sync->applyLiveStockToProduct($product, true);

        return $sync;
    }

    private function createCheckoutInvoice(
        CheckoutService $checkout,
        User $user,
        Product $product,
        string $suffix,
    ): Invoice {
        $security = new CheckoutSecurityService;
        $quote = $checkout->quote($product, 'monthly', [], 1);
        $tokenData = $security->issueQuoteToken($product->id, 'monthly', [], $quote);

        return $checkout->create($user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'config' => [],
            'quote_token' => (string) ($tokenData['quote_token'] ?? ''),
        ], [
            'idempotency_key' => 'stock-restore-'.$suffix,
            'trace_id' => 'trace-stock-'.$suffix,
        ]);
    }

    private function makeCheckoutService(): CheckoutService
    {
        $productCatalogService = $this->createMock(ProductCatalogService::class);
        $productCatalogService->method('assertProductCanBeProvisioned');

        $couponService = $this->createMock(CouponService::class);
        $couponService->method('reserveOwnedCouponForInvoice')->willReturn([]);
        $couponService->method('releaseInvoiceCoupon');

        $operationLogService = $this->createMock(OperationLogService::class);
        $operationLogService->method('write');

        $adminOrderNotificationService = $this->createMock(AdminOrderNotificationService::class);
        $adminOrderNotificationService->method('notifyInvoicePaidAfterResponse');

        return new CheckoutService(
            new InvoiceService,
            $this->createMock(PaymentService::class),
            $productCatalogService,
            new CheckoutSecurityService,
            $couponService,
            $operationLogService,
            $adminOrderNotificationService,
        );
    }

    /**
     * @return array{0: User, 1: Product}
     */
    private function createUserAndProduct(string $suffix, int $stock): array
    {
        $user = $this->createUser($suffix);

        $product = Product::query()->create([
            'name' => 'Stock Restore Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '19.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => $stock,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        return [$user, $product];
    }

    private function createUser(string $suffix): User
    {
        return User::query()->create([
            'email' => 'stock-restore-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'is_verified' => 1,
            'verification_status' => 2,
        ]);
    }
}
