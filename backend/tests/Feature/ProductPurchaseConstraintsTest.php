<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Http\Resources\Site\V2\SiteProductDetailResource;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Services\Provisioning\ProvisionService;
use App\Support\ProductProvisionHostname;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 商品购买约束三键（对齐魔方）：
 *
 * - #5 单账户持有上限 clientscount + clientscount_rule：
 *   「激活口径」下开通中/已开通/已暂停/已到期都占名额，已取消不占；
 *   「任意口径」按魔方语义全算。
 * - #8 主机名允许字符集 host_rule_upper/lower/num：
 *   filterPoolByCharset 按选中类别过滤生成池，全过滤时回退原池。
 *
 * 密码生成规则（#7）的生成器是私有方法且强依赖开通链路，其行为由
 * ProvisionService 的集成路径覆盖；本文件钉住可直接断言的两项。
 *
 * 不使用 RefreshDatabase（测试直连 idc），tearDown 物理清理。
 */
class ProductPurchaseConstraintsTest extends TestCase
{
    /** @var list<int> */
    private array $serviceIds = [];

    /** @var list<int> */
    private array $invoiceIds = [];

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    protected function tearDown(): void
    {
        foreach ([
            ['invoices', $this->invoiceIds],
            ['services', $this->serviceIds],
            ['users', $this->userIds],
            ['products', $this->productIds],
        ] as [$table, $ids]) {
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->delete();
            }
        }

        parent::tearDown();
    }

    public function test_filter_pool_by_charset_keeps_only_allowed_classes(): void
    {
        $pool = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        $digitsOnly = ProductProvisionHostname::filterPoolByCharset($pool, [
            'uppercase' => false, 'lowercase' => false, 'digits' => true,
        ]);
        $this->assertSame('23456789', $digitsOnly);

        $lowerAndDigits = ProductProvisionHostname::filterPoolByCharset($pool, [
            'uppercase' => false, 'lowercase' => true, 'digits' => true,
        ]);
        $this->assertNotSame('', $lowerAndDigits);
        $this->assertDoesNotMatchRegularExpression('/[A-Z]/', $lowerAndDigits);
        $this->assertMatchesRegularExpression('/[a-z]/', $lowerAndDigits);
    }

    public function test_filter_pool_falls_back_to_original_when_all_filtered_out(): void
    {
        // 纯数字池 + 只允许大写：过滤后为空，必须回退原池而不是把生成通道卡死
        $pool = '0123456789';
        $result = ProductProvisionHostname::filterPoolByCharset($pool, [
            'uppercase' => true, 'lowercase' => false, 'digits' => false,
        ]);

        $this->assertSame($pool, $result);
    }

    public function test_max_per_user_blocks_purchase_when_quota_reached(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'active',
        ]);

        // 已持有 2 台有效服务 → 第三次下单必须被拦
        $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);
        $this->makeService($user->id, $product->id, ServiceStatus::EXPIRED);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);

        try {
            $method->invoke($service, $product, (int) $user->id);
            $this->fail('达到持有上限时应抛出业务异常');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('最多可持有 2 台', $exception->getMessage());
        }
    }

    public function test_max_per_user_counts_open_unprovisioned_invoices_and_requested_quantity(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'active',
        ]);

        // 1. 已有 1 台服务 + 本次请求 quantity=2 → 1 + 2 > 2 必须拦截
        $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);
        $service = app(CheckoutService::class);

        try {
            $method->invoke($service, $product, (int) $user->id, 2);
            $this->fail('单次多件购买超过 max_per_user 时应抛出业务异常');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('最多可持有 2 台', $exception->getMessage());
        }

        // 2. 已有 1 台服务 + 1 张未落盘 Service 的待付/已付账单 → 再买 1 台（1 + 1 + 1 > 2）必须拦截
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '9.90',
            'discount' => '0.00',
            'billing_cycle' => 'monthly',
            'quantity' => 1,
            'status' => InvoiceStatus::PAID,
            'service_id' => null,
        ]);
        $this->invoiceIds[] = (int) $invoice->id;

        try {
            $method->invoke($service, $product, (int) $user->id, 1);
            $this->fail('存在未落盘 Service 的有效账单时应计入 max_per_user 占用');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('最多可持有 2 台', $exception->getMessage());
        }
    }

    public function test_cancelled_services_do_not_count_under_active_rule(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'active',
        ]);

        // 两台已取消 + 一台有效：激活口径下只算 1 台，不应被拦
        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);
        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);
        $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);
        $method->invoke($service, $product, (int) $user->id);

        $this->assertTrue(true, '激活口径下已取消服务不占名额');
    }

    public function test_any_rule_counts_cancelled_services(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'any',
        ]);

        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);
        $this->makeService($user->id, $product->id, ServiceStatus::CANCELLED);

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);

        try {
            $method->invoke($service, $product, (int) $user->id);
            $this->fail('任意口径下已取消服务也应占名额');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('最多可持有 2 台', $exception->getMessage());
        }
    }

    public function test_no_limit_when_max_per_user_missing(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([]);

        // 未配置限量：持有再多也不拦
        for ($index = 0; $index < 3; $index += 1) {
            $this->makeService($user->id, $product->id, ServiceStatus::ACTIVE);
        }

        $reflection = new \ReflectionClass(CheckoutService::class);
        $method = $reflection->getMethod('assertPurchaseRequires');
        $method->setAccessible(true);

        $service = app(CheckoutService::class);
        $method->invoke($service, $product, (int) $user->id);

        $this->assertTrue(true, '未配置 max_per_user 时不限制');
    }

    public function test_quote_splits_discountable_and_exempt_config_amounts(): void
    {
        $product = $this->makeProduct([]);

        $product->forceFill([
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'cpu',
                    'name' => 'CPU',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'cpu',
                    'discount_exempt' => false,
                    'sub' => [
                        ['id' => 11, 'option_name_first' => '2', 'option_name' => '2 核', 'hidden' => 0, 'pricing' => ['monthly' => '10.00']],
                        ['id' => 12, 'option_name_first' => '4', 'option_name' => '4 核', 'hidden' => 0, 'pricing' => ['monthly' => '30.00']],
                    ],
                ],
                [
                    'id' => 2,
                    'field' => 'disk',
                    'name' => '数据盘',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'disk',
                    'discount_exempt' => true,
                    'sub' => [
                        ['id' => 21, 'option_name_first' => '50', 'option_name' => '50G', 'hidden' => 0, 'pricing' => ['monthly' => '20.00']],
                    ],
                ],
            ],
        ])->save();

        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', ['cpu' => '12', 'disk' => '21']);

        // 参与折扣的只有 CPU（30）；数据盘 20 是豁免部分
        $this->assertSame(30.0, (float) $quote['discountable_config_amount']);
        $this->assertSame(20.0, (float) $quote['discount_exempt_config_amount']);
        $this->assertSame(50.0, (float) $quote['config_amount']);
    }

    public function test_quote_excludes_discount_exempt_config_setup_fee_from_discount_base_and_uses_decimal_multiply(): void
    {
        $product = $this->makeProduct([]);
        $product->forceFill([
            'pricing' => ['monthly' => '100.00'],
            'setup_fee' => '10.00',
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'cpu',
                    'name' => 'CPU',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'cpu',
                    'discount_exempt' => false,
                    'sub' => [
                        ['id' => 11, 'option_name_first' => '4', 'option_name' => '4 核', 'hidden' => 0, 'pricing' => ['monthly' => '30.00'], 'setup_fee' => '5.00'],
                    ],
                ],
                [
                    'id' => 2,
                    'field' => 'ip',
                    'name' => '独立 IP',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'ip',
                    'discount_exempt' => true,
                    'sub' => [
                        ['id' => 21, 'option_name_first' => '1', 'option_name' => '1 个', 'hidden' => 0, 'pricing' => ['monthly' => '20.00'], 'setup_fee' => '8.00'],
                    ],
                ],
            ],
        ])->save();

        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'monthly', ['cpu' => '11', 'ip' => '21'], 1);

        // base=100, discountable_config=30, exempt_config=20
        // product_setup=10, discountable_config_setup=5, exempt_config_setup=8 -> total setup=23
        // 可打折基数 = 100 + 30 + 10 + 5 = 145.00；折扣豁免 = 20 + 8 = 28.00；合计 = 173.00
        $this->assertSame('23.00', $quote['setup_fee']);
        $this->assertSame('15.00', $quote['discountable_setup_fee']);
        $this->assertSame('8.00', $quote['discount_exempt_setup_fee']);
        $this->assertSame('145.00', $quote['discount_base_amount']);
        $this->assertSame('28.00', $quote['discount_exempt_amount']);
        $this->assertSame('173.00', $quote['total_amount']);

        // 快照乘法精度校验（如 19.99 * 3 = 59.97，不出现浮点误差）
        $product->forceFill([
            'pricing' => ['monthly' => '19.99'],
            'setup_fee' => '0.00',
            'config_options' => [],
        ])->save();
        $snapshot = $checkout->buildConfigPricingSnapshot($product->fresh(), 'monthly', [], 3);
        $this->assertSame('59.97', $snapshot['total_amount']);
    }

    public function test_pending_paid_order_is_not_double_counted_against_max_per_user_and_trial_quota(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct([
            'max_per_user' => 2,
            'max_per_user_rule' => 'active',
        ]);
        $product->forceFill([
            'trial_enabled' => 1,
            'trial_days' => 7,
            'trial_price' => '0.00',
            'trial_max_per_user' => 2,
            'trial_num_rule' => 0,
        ])->save();

        // 构造一笔已支付新购订单与账单，调用 ProvisionService::createLocalService 创建 PENDING 服务
        $order = Order::query()->create([
            'order_no' => 'ORDPENDING'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => 'Pending Quota Test',
            'product_type_snapshot' => (string) $product->product_type,
            'type' => 'new',
            'amount' => '0.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config_snapshot' => [],
            'config_pricing_snapshot' => [],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);
        $invoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'product_id' => (int) $product->id,
            'type' => InvoiceType::NEW_PURCHASE,
            'amount' => '0.00',
            'discount' => '0.00',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'status' => InvoiceStatus::PAID,
            'service_id' => null,
        ]);
        $this->invoiceIds[] = (int) $invoice->id;

        $createLocalService = new \ReflectionMethod(ProvisionService::class, 'createLocalService');
        $createLocalService->setAccessible(true);
        /** @var Service $service */
        $service = $createLocalService->invoke(app(ProvisionService::class), $order->fresh(['product']));
        $this->serviceIds[] = (int) $service->id;

        // 1. createLocalService 必须立即回写 invoice.service_id，不等到 ACTIVE
        $this->assertSame((int) $service->id, (int) $invoice->fresh()->service_id);

        // 2. max_per_user=2 时，已存在 1 笔已付待开通（PENDING）订单，仍允许买第 2 台（不被双重计成 2 台）
        $checkout = app(CheckoutService::class);
        $assertPurchase = new \ReflectionMethod(CheckoutService::class, 'assertPurchaseRequires');
        $assertPurchase->setAccessible(true);
        $assertPurchase->invoke($checkout, $product, (int) $user->id, 1);

        $assertTrial = new \ReflectionMethod(CheckoutService::class, 'assertTrialQualification');
        $assertTrial->setAccessible(true);
        $assertTrial->invoke($checkout, $product->fresh(), $user, 1);

        // 3. 即使历史脏数据 invoice.service_id 仍为 NULL（但 services.order_id 已落盘），双保险去重也不得双重计数
        $invoice->forceFill(['service_id' => null])->saveQuietly();
        $assertPurchase->invoke($checkout, $product, (int) $user->id, 1);
        $assertTrial->invoke($checkout, $product->fresh(), $user, 1);

        // 清理 shadow order
        DB::table('orders')->where('id', (int) $order->id)->delete();

        $this->assertTrue(true);
    }

    public function test_markup_charge_quantity_distinguishes_non_stage_and_stage_range_options(): void
    {
        $checkout = app(CheckoutService::class);
        $method = new \ReflectionMethod(CheckoutService::class, 'applyMarkupToAmount');
        $method->setAccessible(true);

        $markup = [
            'enabled' => true,
            'mode' => 'fixed',
            'unit_price' => 2.0,
            'multiplier' => 1.0,
            'extra_amount' => 0.0,
        ];

        $nonStageOption = [
            'option_type' => 11,
            'option_mode' => 'range',
            'qty_minimum' => 10,
            'qty_stage' => 1,
        ];
        $this->assertSame(20.0, $method->invoke($checkout, 0.0, $markup, ['bw' => 10], 'bw', $nonStageOption, 'monthly'));
        $this->assertSame(40.0, $method->invoke($checkout, 0.0, $markup, ['bw' => 20], 'bw', $nonStageOption, 'monthly'));

        $stageOption = [
            'option_type' => 17,
            'option_mode' => 'range',
            'qty_minimum' => 10,
            'qty_stage' => 1,
        ];
        $this->assertSame(2.0, $method->invoke($checkout, 0.0, $markup, ['mem' => 10], 'mem', $stageOption, 'monthly'));
        $this->assertSame(22.0, $method->invoke($checkout, 0.0, $markup, ['mem' => 20], 'mem', $stageOption, 'monthly'));

        // 非阶梯超末档兜底分支同样按 quantity / step 计费
        $detailMethod = new \ReflectionMethod(CheckoutService::class, 'calculateRangeOptionExtraDetail');
        $detailMethod->setAccessible(true);
        $nonStageGapOption = [
            'option_type' => 11,
            'option_mode' => 'range',
            'qty_minimum' => 10,
            'qty_maximum' => 100,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 10, 'qty_maximum' => 20, 'hidden' => 0, 'pricing' => ['monthly' => '2.00']],
            ],
        ];
        $detail = $detailMethod->invoke($checkout, $nonStageGapOption, 'monthly', ['bw' => 30], 'bw');
        $this->assertSame(60.0, (float) $detail['amount']);
        $this->assertSame(30, (int) $detail['steps']);
    }

    private function makeUser(): User
    {
        $user = User::query()->create([
            'username' => 'quota-'.bin2hex(random_bytes(4)),
            'password' => 'Temp@123456',
            'email' => 'quota-'.bin2hex(random_bytes(4)).'@example.com',
            'status' => 1,
        ]);
        $this->userIds[] = (int) $user->id;

        return $user;
    }

    private function makeProduct(array $requires): Product
    {
        $product = Product::query()->create([
            'name' => 'quota-product-'.bin2hex(random_bytes(4)),
            'product_type' => 'cloud_server',
            'console_template' => 'compute',
            'pricing' => ['monthly' => '9.90'],
            'setup_fee' => '0.00',
            'status' => 1,
            'stock' => -1,
            'sort_order' => 0,
            'auto_setup' => 0,
            'purchase_requires' => $requires,
            'config_options' => [],
        ]);
        $this->productIds[] = (int) $product->id;

        return $product;
    }

    private function makeService(int $userId, int $productId, int $status): Service
    {
        $service = Service::query()->create([
            'user_id' => $userId,
            'product_id' => $productId,
            'name' => 'quota-svc-'.bin2hex(random_bytes(4)),
            'billing_cycle' => 'monthly',
            'amount' => '9.90',
            'status' => $status,
        ]);
        $this->serviceIds[] = (int) $service->id;

        return $service;
    }
}

/**
 * 免费领取（pay_type=free）：
 * - 购买页周期按钮只有一条 free（0 元），走既有零元账单直接收口链路；
 * - quote 对 free 周期 0 元（不计配置项与设置费）。
 */
class ProductPayTypeFreeTest extends TestCase
{
    /** @var list<int> */
    private array $productIds = [];

    protected function tearDown(): void
    {
        if ($this->productIds !== []) {
            DB::table('products')->whereIn('id', $this->productIds)->delete();
        }

        parent::tearDown();
    }

    public function test_free_product_entries_and_quote(): void
    {
        $product = Product::query()->create([
            'name' => 'free-claim-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '9.90', 'one_time' => '199.00'],
            'setup_fee' => '5.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
            'pay_type' => 'free',
        ]);
        $this->productIds[] = (int) $product->id;

        // pricing_entries：单条 free，0 元，定价区周期价与设置费都不生效
        $resource = new SiteProductDetailResource($product);
        $payload = $resource->toArray(request());
        $entries = $payload['pricing_entries'] ?? [];

        $this->assertCount(1, $entries);
        $this->assertSame('free', $entries[0]['cycle']);
        $this->assertSame('0.00', $entries[0]['amount']);
        $this->assertSame('0.00', $entries[0]['total_amount']);

        // quote：free 周期 0 元（不计配置项与设置费）
        $checkout = app(CheckoutService::class);
        $quote = $checkout->quote($product, 'free', [], 1);
        $this->assertSame('0.00', $quote['total_amount']);

        // 一次性买断：价格直接读商品 pricing.one_time（不会被 RENEWABLE 白名单过滤掉）
        $product->forceFill(['pay_type' => 'onetime'])->save();
        $onetimeEntries = (new SiteProductDetailResource($product->fresh()))->toArray(request())['pricing_entries'] ?? [];
        $this->assertCount(1, $onetimeEntries);
        $this->assertSame('one_time', $onetimeEntries[0]['cycle']);
        $this->assertSame('199.00', $onetimeEntries[0]['amount']);
        $this->assertSame('204.00', $onetimeEntries[0]['total_amount']);

        // 非免费商品严禁通过伪造 free 周期绕过计费获得 0 元报价
        try {
            $checkout->quote($product->fresh(), 'free', [], 1);
            $this->fail('onetime 商品不得接受 free 周期');
        } catch (BusinessException $exception) {
            $this->assertSame('所选计费周期与该商品付费类型不匹配', $exception->getMessage());
        }

        // onetime 商品严禁接受 monthly / ontrial
        foreach (['monthly', 'ontrial'] as $invalidCycle) {
            try {
                $checkout->quote($product->fresh(), $invalidCycle, [], 1);
                $this->fail("onetime 商品不得接受 {$invalidCycle} 周期");
            } catch (BusinessException $exception) {
                $this->assertSame('所选计费周期与该商品付费类型不匹配', $exception->getMessage());
            }
        }

        // free 商品严禁接受 monthly / one_time / ontrial
        $product->forceFill(['pay_type' => 'free'])->save();
        foreach (['monthly', 'one_time', 'ontrial'] as $invalidCycle) {
            try {
                $checkout->quote($product->fresh(), $invalidCycle, [], 1);
                $this->fail("free 商品不得接受 {$invalidCycle} 周期");
            } catch (BusinessException $exception) {
                $this->assertSame('所选计费周期与该商品付费类型不匹配', $exception->getMessage());
            }
        }

        // recurring 周期商品严禁接受 one_time 或 free
        $product->forceFill(['pay_type' => 'recurring'])->save();
        foreach (['one_time', 'free'] as $invalidCycle) {
            try {
                $checkout->quote($product->fresh(), $invalidCycle, [], 1);
                $this->fail("recurring 商品不得接受 {$invalidCycle} 周期");
            } catch (BusinessException $exception) {
                $this->assertSame('所选计费周期与该商品付费类型不匹配', $exception->getMessage());
            }
        }
    }
}
