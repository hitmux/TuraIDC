<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Contracts\UpstreamDriver;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\ProviderResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CheckoutUpstreamBindingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_checkout_reads_provider_from_eager_loaded_binding_and_bypasses_warm_stock(): void
    {
        [$supplierBinding, $pluginId] = $this->supplierBinding();
        $product = $this->boundProduct($supplierBinding, $pluginId);
        $buyer = User::factory()->create();
        $driver = new CheckoutStockFixtureDriver;
        app()->instance(ProviderResolver::class,
            new ProviderResolver(new ProviderRegistry([$driver]), app(PluginBindingResolver::class)));

        app(ProductCatalogService::class)->applyLiveStockToProduct($product, true);
        $this->assertSame(1, $driver->calls);
        $driver->hidden = true;

        try {
            $this->checkout($product, $buyer, '合成隐藏商品报价');
            $this->fail('缓存仍有量的上游隐藏商品应拒绝下单');
        } catch (BusinessException $exception) {
            $this->assertSame('该商品库存不足，无法继续下单', $exception->getMessage());
        }
        $this->assertSame(2, $driver->calls);
        $this->assertFalse(Invoice::query()->where('user_id', $buyer->id)->exists());
        $this->assertFalse(Order::query()->where('user_id', $buyer->id)->exists());
    }

    public function test_checkout_rejects_when_binding_changes_after_stock_precheck(): void
    {
        [$supplierBinding, $pluginId] = $this->supplierBinding();
        $product = $this->boundProduct($supplierBinding, $pluginId);
        $buyer = User::factory()->create();
        $catalog = $this->createMock(ProductCatalogService::class);
        $catalog->expects($this->once())->method('assertProductCanBeProvisioned')
            ->willReturnCallback(function (Product $checkedProduct): void {
                $checkedProduct->upstreamBindings()->update(['upstream_product_id' => '92002']);
                $checkedProduct->setAttribute('checked_remote_stock', 1);
            });
        $this->app->instance(ProductCatalogService::class, $catalog);

        try {
            $this->checkout($product, $buyer, '绑定切换前的合成报价');
            $this->fail('结算的上游商品已更换，应拒绝写入账单和预留');
        } catch (BusinessException $exception) {
            $this->assertSame('商品的上游绑定已变更，请稍后重试', $exception->getMessage());
        }

        $this->assertSame(1, (int) $product->refresh()->stock);
        $this->assertFalse(Invoice::query()->where('user_id', $buyer->id)->exists());
        $this->assertFalse(Order::query()->where('user_id', $buyer->id)->exists());
    }

    public function test_checkout_counts_open_reservations_for_aliases_of_the_same_upstream_product(): void
    {
        [$supplierBinding, $pluginId] = $this->supplierBinding();
        $first = $this->boundProduct($supplierBinding, $pluginId);
        $alias = $this->boundProduct($supplierBinding, $pluginId);
        $firstBuyer = User::factory()->create();
        $secondBuyer = User::factory()->create();
        $catalog = $this->createMock(ProductCatalogService::class);
        $catalog->expects($this->exactly(2))->method('assertProductCanBeProvisioned')
            ->willReturnCallback(function (Product $product): void {
                $product->setAttribute('checked_remote_stock', 1);
            });
        $this->app->instance(ProductCatalogService::class, $catalog);

        $invoice = $this->checkout($first, $firstBuyer, '第一个本地商品末件');
        try {
            $this->checkout($alias, $secondBuyer, '同一上游商品另一别名');
            $this->fail('两个本地商品不能共同预留同一件上游库存');
        } catch (BusinessException $exception) {
            $this->assertSame('该商品库存不足，无法继续下单', $exception->getMessage());
        }

        // 即使幂等缓存已丢失且上游没有余量，原请求仍返回原账单。
        Cache::store('redis_volatile')->flush();
        $this->assertSame($invoice->id, $this->checkout($first, $firstBuyer, '第一个本地商品末件')->id);
        $this->assertSame(0, (int) $first->refresh()->stock);
        $this->assertSame(1, (int) $alias->refresh()->stock);
        $this->assertFalse(Invoice::query()->where('user_id', $secondBuyer->id)->exists());
        $this->assertFalse(Order::query()->where('user_id', $secondBuyer->id)->exists());
    }

    private function checkout(Product $product, User $buyer, string $key): Invoice
    {
        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', []);
        $token = app(CheckoutSecurityService::class)->issueQuoteToken($product->id, 'monthly', [], $quote);

        return $checkout->create((int) $buyer->id, [
            'product_id' => $product->id,
            'billing_cycle' => 'monthly',
            'quote_token' => $token['quote_token'],
        ], ['idempotency_key' => hash('sha256', $key)]);
    }

    private function supplierBinding(): array
    {
        $this->activateIntegrationPluginForTest('upstream', 'zjmf_finance');
        $pluginId = (int) DB::table('integration_plugins')->where('plugin_key', ProviderKey::ZJMF_FINANCE_API)->value('id');
        $supplier = Supplier::query()->create([
            'name' => '结算绑定演练供应商',
            'code' => 'checkout-test-'.bin2hex(random_bytes(4)),
            'status' => 1,
        ]);
        $id = DB::table('supplier_plugin_bindings')->insertGetId([
            'supplier_id' => $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'status' => 1,
        ]);

        return [(int) $id, $pluginId];
    }

    private function boundProduct(int $supplierBinding, int $pluginId): Product
    {
        $product = Product::query()->create([
            'name' => '同时售卖的上游商品',
            'product_type' => 'server',
            'pricing' => ['monthly' => '19.00'],
            'stock' => 1,
            'status' => 1,
        ]);
        ProductUpstreamBinding::query()->create([
            'product_id' => $product->id,
            'supplier_plugin_binding_id' => $supplierBinding,
            'plugin_id' => $pluginId,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'upstream_product_id' => '92001',
            'status' => 1,
        ]);

        return $product;
    }
}

final class CheckoutStockFixtureDriver implements ProvidesConsoleCatalog, UpstreamDriver
{
    public int $calls = 0;

    public bool $hidden = false;

    public function key(): string
    {
        return ProviderKey::ZJMF_FINANCE_API;
    }

    public function label(): string
    {
        return '结算库存演练驱动';
    }

    public function capabilities(): array
    {
        return [ProvidesConsoleCatalog::class];
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    public function resolve(string $capability): ?object
    {
        return $this->supports($capability) ? $this : null;
    }

    public function fetchBatchProductStocks(Supplier $supplier, array $productIds): array
    {
        $this->calls++;

        return [92001 => ['stock' => 1, 'hidden' => $this->hidden]];
    }
}
