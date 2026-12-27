<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Exceptions\BusinessException;
use App\Http\Resources\Site\V2\SiteProductCardResource;
use App\Http\Resources\Site\V2\SiteProductDetailResource;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\ThirdProductGroup;
use App\Models\User;
use App\Services\Finance\CheckoutSecurityService;
use App\Services\Finance\CheckoutService;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\ZjmfUpstream\ProductService as UpstreamProductService;
use App\Support\AdminPermissions;
use App\Support\ProductPayType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 商品试用：从后台配置到前台展示、下单、开通、上游透传的完整口径。
 *
 * 六条：
 *   1. 后台保存试用配置（开关 + 天数 + 试用价 + 每人一次）；
 *   2. 站点详情/卡片接口下发 trial 块，且 pricing_entries 里追加 ontrial 周期；
 *   3. 试用报价只收试用价，不计配置项价格与设置费；
 *   4. 试用下单 → 0 元账单 → 余额收口 → 服务带 ontrial 周期与到期时间；
 *   5. 每人仅一次：第二次试用下单被拒；未开试用商品的试用单被拒；
 *   6. 上游透传：我们作为上游时 pay_type / ontrialmax 下发试用，
 *      作为下游导入上游试用品时落到本地 trial_* 列。
 */
class V2ProductTrialTest extends TestCase
{
    use DatabaseTransactions;

    public function test_admin_saves_trial_configuration(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '试用测试商品',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_days' => 7,
            'trial_price' => '1.50',
            'trial_once_per_user' => true,
        ])->assertOk();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(1, (int) $fresh->trial_enabled);
        $this->assertSame(7, (int) $fresh->trial_days);
        $this->assertSame('1.50', number_format($fresh->trialPrice(), 2, '.', ''));
        $this->assertTrue($fresh->hasTrial());
        $this->assertSame(now()->addDays(7)->toDateString(), $fresh->trialExpiry()->toDateString());
    }

    /**
     * 站点没有任何 0 元商品：开启试用却把试用价填成 0 必须被拒，
     * 不能生成一张没有支付入口的 0 元账单（生产账单 INV202612232034326855）。
     */
    public function test_admin_cannot_enable_trial_with_zero_price(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '零元试用必须被拒',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_days' => 3,
            'trial_price' => '0.00',
        ])->assertUnprocessable();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(0, (int) $fresh->trial_enabled);
    }

    /**
     * 历史脏数据（trial_enabled=1 但 trial_price=0.00）也不能再被当成免费试用卖出。
     */
    public function test_zero_priced_trial_is_not_offered_even_if_flag_is_set(): void
    {
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_enabled' => 1, 'trial_days' => 3, 'trial_price' => '0.00'])->save();

        $fresh = $product->fresh();
        $this->assertFalse($fresh->hasTrial());
        $detail = (new SiteProductDetailResource($fresh))->resolve();
        $this->assertFalse((bool) ($detail['trial']['enabled'] ?? false));
        $this->assertNull(collect($detail['pricing_entries'])->firstWhere('cycle', BillingCycle::ON_TRIAL));

        $this->expectExceptionMessage('该商品未开放试用');
        app(CheckoutService::class)->create((int) $this->createUser()->id, [
            'product_id' => (int) $fresh->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => 'token',
        ], ['idempotency_key' => 'trial-zero-price-'.uniqid()]);
    }

    /**
     * 保存最小字段集时，库存/设置费/购买要求/排序/试用不能被重置——
     * 这是「编辑页保存一次就把配置清掉」的回归闸门。
     */
    public function test_minimal_payload_does_not_reset_preserved_columns(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();
        Product::query()->whereKey((int) $product->id)->update([
            'stock' => 12,
            'setup_fee' => '5.00',
            'sort_order' => 9,
            'purchase_requires' => ['require_verification' => true],
            'trial_enabled' => 1,
            'trial_days' => 3,
            'trial_price' => '1.00',
        ]);

        // 只提交名称与分组（模拟历史脚本/最小字段集保存）
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '仅改名',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
        ])->assertOk();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame(12, (int) $fresh->stock);
        $this->assertSame('5.00', number_format((float) $fresh->setup_fee, 2, '.', ''));
        $this->assertSame(9, (int) $fresh->sort_order);
        $this->assertTrue((bool) ($fresh->purchase_requires['require_verification'] ?? false));
        $this->assertSame(1, (int) $fresh->trial_enabled);
        $this->assertSame(3, (int) $fresh->trial_days);
    }

    public function test_site_detail_and_card_expose_trial_and_ontrial_cycle(): void
    {
        $product = $this->createProduct(trial: true)->fresh();

        // 直接解析资源：站点接口还有分组可见性等条件，试用字段的口径由资源保证
        $detail = (new SiteProductDetailResource($product))->resolve();
        $this->assertTrue($detail['trial']['enabled']);
        $this->assertSame(7, (int) $detail['trial']['days']);

        $trialEntry = collect($detail['pricing_entries'])->firstWhere('cycle', BillingCycle::ON_TRIAL);
        $this->assertNotNull($trialEntry, '试用周期必须出现在 pricing_entries 里');
        $this->assertSame('1.50', $trialEntry['amount']);
        $this->assertSame('0.00', $trialEntry['setup_fee']);
        $this->assertSame(7, (int) $trialEntry['trial_days']);

        $card = (new SiteProductCardResource($product))->resolve();
        $this->assertTrue($card['trial']['enabled']);
        $this->assertSame(7, (int) $card['trial']['days']);
    }

    public function test_trial_quote_only_charges_trial_price(): void
    {
        $product = $this->createProduct(trial: true);
        // HandlesOrderCalculation 是 trait，不可 app() 解析；CheckoutService 使用它，取它即可
        $calculator = app(CheckoutService::class);

        $quote = $calculator->quote($product, BillingCycle::ON_TRIAL);

        $this->assertSame('1.50', $quote['unit_base_amount']);
        $this->assertSame('0.00', $quote['unit_config_amount']);
        $this->assertSame('0.00', $quote['unit_setup_fee']);
        $this->assertSame('1.50', $quote['total_amount']);
    }

    public function test_trial_order_charges_trial_price_and_service_carries_trial_expiry(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);

        // 报价凭证由 CheckoutSecurityService 签发（下单必须带），测试里直接签一份
        $quote = app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        $invoice = app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-checkout-'.uniqid()]);

        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertSame('1.50', number_format((float) $invoice->amount, 2, '.', ''));
        $this->assertSame(BillingCycle::ON_TRIAL, (string) $invoice->billing_cycle);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status, '试用单必须是待支付的正常账单，不能是 0 元单');

        // 支付链路的履约派发对「无供应商商品」会停在待人工开通并报
        // 「支付后履约未完成」（异步回调里抛，不属于本用例的验收点）。
        // 这里直接把账单置为已付，再走开通服务验证试用服务的落库口径：
        // 周期 ontrial、到期时间=now+试用天数。
        $invoice->forceFill([
            'status' => InvoiceStatus::PAID,
            'paid_amount' => $invoice->amount,
            'paid_at' => now(),
        ])->save();
        $order = $invoice->fresh(['order.product'])->order;
        $order->forceFill(['status' => OrderStatus::PAID])->save();

        app(ProvisionService::class)->processPaidInvoice($invoice->fresh(['order.product']));

        $service = Service::query()->where('order_id', (int) ($invoice->order_id ?? 0))->first()
            ?? Service::query()->where('user_id', (int) $user->id)->latest('id')->first();
        $this->assertNotNull($service, '试用单必须建出服务');
        $this->assertSame(BillingCycle::ON_TRIAL, (string) $service->billing_cycle);
        $this->assertNotNull($service->expires_at, '试用服务必须有到期时间，否则到期巡检永远不暂停它');
    }

    public function test_trial_is_limited_to_one_per_user_and_requires_trial_enabled_product(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);

        // 语义上已有一台试用服务
        Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '试用中服务',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'amount' => 0,
            'status' => 1,
            'auto_renew' => 0,
        ]);

        $this->expectExceptionMessage('每人最多试用 1 台');
        app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => 'token',
        ], ['idempotency_key' => 'trial-limit-'.uniqid()]);
    }

    public function test_trial_requires_the_configured_qualifications(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_conditions' => ['realname', 'phone']])->save();

        $product->refresh();
        $quote = app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        try {
            app(CheckoutService::class)->create((int) $user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => BillingCycle::ON_TRIAL,
                'quantity' => 1,
                'config' => [],
                'quote_token' => $quoteToken,
            ], ['idempotency_key' => 'trial-cond-'.uniqid()]);
            $this->fail('未满足试用资格时不应放行');
        } catch (BusinessException $exception) {
            // 提示文案与魔方一致：「试用需要实名认证、手机验证」
            $this->assertStringContainsString('试用需要', $exception->getMessage());
            $this->assertStringContainsString('实名认证', $exception->getMessage());
            $this->assertStringContainsString('手机验证', $exception->getMessage());
        }
    }

    public function test_trial_rejects_unknown_trial_conditions_fail_closed(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_conditions' => ['unknown_flag']])->save();

        $product->refresh();
        // 展示白名单保持过滤未知项，下单校验通过 rawTrialConditions() fail-closed 拦截
        $this->assertSame([], $product->trialConditions());
        $this->assertSame(['unknown_flag'], $product->rawTrialConditions());

        $quote = app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        try {
            app(CheckoutService::class)->create((int) $user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => BillingCycle::ON_TRIAL,
                'quantity' => 1,
                'config' => [],
                'quote_token' => $quoteToken,
            ], ['idempotency_key' => 'trial-unknown-cond-'.uniqid()]);
            $this->fail('存在未知试用资格条件时必须 fail-closed 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(40301, $exception->getErrorCode());
            $this->assertStringContainsString('暂不支持的试用资格条件（unknown_flag）', $exception->getMessage());
        }
    }

    public function test_trial_max_per_user_limits_trial_services(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_max_per_user' => 1])->save();

        Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '已占用的试用服务',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'amount' => 0,
            'status' => 1,
            'auto_renew' => 0,
        ]);

        $quote = app(CheckoutService::class)->quote($product->fresh(), BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        $this->expectExceptionMessage('每人最多试用 1 台');
        app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-max-'.uniqid()]);
    }

    public function test_trial_blocks_second_checkout_while_zero_yuan_invoice_is_paid_but_unprovisioned_or_pending(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_max_per_user' => 1, 'trial_num_rule' => 1])->save();
        $product = $product->fresh();

        // 1. 试用账单已置 PAID 但异步开通尚未落盘 Service（service_id = null）
        $paidInvoice = Invoice::query()->create([
            'invoice_no' => Invoice::generateInvoiceNo(),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'amount' => 1.50,
            'discount' => 0,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'status' => InvoiceStatus::PAID,
            'paid_amount' => 1.50,
            'paid_at' => now(),
            'service_id' => null,
        ]);

        $quote = app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        try {
            app(CheckoutService::class)->create((int) $user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => BillingCycle::ON_TRIAL,
                'quantity' => 1,
                'config' => [],
                'quote_token' => $quoteToken,
            ], ['idempotency_key' => 'trial-paid-window-'.uniqid()]);
            $this->fail('已付待开通试用单窗口内不得重复下单');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('每人最多试用 1 台', $exception->getMessage());
        }

        // 2. 服务已落盘但处于 PENDING 开通中状态，在 trial_num_rule=1（仅统计已开通）模式下同样必须拦截
        $pendingService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => '开通中试用服务',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'amount' => 1.50,
            'status' => 0,
            'auto_renew' => 0,
        ]);
        $paidInvoice->forceFill(['service_id' => (int) $pendingService->id])->save();

        try {
            app(CheckoutService::class)->create((int) $user->id, [
                'product_id' => (int) $product->id,
                'billing_cycle' => BillingCycle::ON_TRIAL,
                'quantity' => 1,
                'config' => [],
                'quote_token' => $quoteToken,
            ], ['idempotency_key' => 'trial-pending-window-'.uniqid()]);
            $this->fail('关联 PENDING 服务窗口内不得重复下单');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('每人最多试用 1 台', $exception->getMessage());
        }
    }

    public function test_trial_quote_rejects_product_without_trial_enabled(): void
    {
        $product = $this->createProduct(trial: false);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('该商品未开放试用');

        app(CheckoutService::class)->quote($product, BillingCycle::ON_TRIAL);
    }

    /**
     * 试用名额必须把未付的试用账单也算上：只统计已建服务时，用户可以连下多张
     * 待付试用单（每张都「还没占名额」），全部付款后拿到多台试用机。
     */
    public function test_pending_trial_invoice_counts_against_trial_quota(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_max_per_user' => 1])->save();

        $quote = app(CheckoutService::class)->quote($product->fresh(), BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $product->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        $invoice = app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-pending-1-'.uniqid()]);

        // 试用价必须为正：这张单是正常待支付账单，不是 0 元单
        $this->assertSame('1.50', number_format((float) $invoice->amount, 2, '.', ''));
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->status);
        $this->assertSame(0, Service::query()->where('user_id', (int) $user->id)->count());

        // 清除指纹复用缓存（volatile store），模拟绕过短窗指纹去重后再下第二张待付试用单：必须被名额校验拦截
        Cache::store('redis_volatile')->flush();
        $this->expectExceptionMessage('每人最多试用 1 台');
        app(CheckoutService::class)->create((int) $user->id, [
            'product_id' => (int) $product->id,
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config' => [],
            'quote_token' => $quoteToken,
        ], ['idempotency_key' => 'trial-pending-2-'.uniqid()]);
    }

    public function test_trial_hour_unit_advances_by_hours(): void
    {
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_days' => 6, 'trial_cycle_type' => 'hour'])->save();

        $fresh = Product::query()->findOrFail((int) $product->id);
        $this->assertSame('hour', $fresh->trialCycleType());
        $this->assertSame(
            now()->addHours(6)->toDateTimeString(),
            $fresh->trialExpiry()->toDateTimeString()
        );
    }

    public function test_upstream_payload_carries_trial_for_downstream(): void
    {
        $product = $this->createProduct(trial: true);
        $upstream = app(UpstreamProductService::class);

        $limit = $upstream->trialLimit((int) $product->id);
        $this->assertSame(1, $limit['data']['product']['ontrial']);

        $config = $upstream->config((int) $product->id);
        $payType = json_decode((string) $config['data']['products']['pay_type'], true);
        $this->assertSame(1, (int) ($payType['pay_ontrial_status'] ?? 0));
        $this->assertSame(7, (int) ($payType['pay_ontrial_cycle'] ?? 0));
        $this->assertSame('day', (string) ($payType['pay_ontrial_cycle_type'] ?? ''));
        $this->assertSame(1, (int) ($payType['pay_ontrial_num'] ?? 0));
        $this->assertSame([], (array) ($payType['pay_ontrial_condition'] ?? []));

        // 下游按 pricing 行的 ontrial 读试用价（ZjmfCatalogService::extractTrialFromResponse）：
        // 之前 toPricing 把 ontrial 当普通周期价取，永远是 -1 → 下游无法试用。
        $pricing = $config['data']['product_pricings'][0] ?? [];
        $this->assertSame('1.50', number_format((float) ($pricing['ontrial'] ?? -1), 2, '.', ''));
        $this->assertSame('0.00', number_format((float) ($pricing['ontrialfee'] ?? -1), 2, '.', ''));
    }

    public function test_upstream_pricing_reports_no_trial_with_negative_ontrial(): void
    {
        $product = $this->createProduct(trial: false);
        $config = app(UpstreamProductService::class)->config((int) $product->id);
        $pricing = $config['data']['product_pricings'][0] ?? [];

        $this->assertLessThan(0, (float) ($pricing['ontrial'] ?? 0));
    }

    public function test_trial_order_with_paid_config_options_locks_recurring_price_without_setup_fee(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'pricing' => ['monthly' => '19.00', 'annually' => '190.00'],
            'setup_fee' => '8.00',
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'cpu',
                    'name' => 'CPU',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'cpu',
                    'sub' => [
                        [
                            'id' => 12,
                            'option_name_first' => '4',
                            'option_name' => '4 核',
                            'hidden' => 0,
                            'pricing' => ['monthly' => '10.00', 'annually' => '100.00'],
                            'setup_fee' => '5.00',
                        ],
                    ],
                ],
            ],
        ])->save();

        $order = Order::query()->create([
            'order_no' => 'ORDTRIALCFG'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => 'Trial Config Product',
            'product_type_snapshot' => (string) $product->product_type,
            'type' => 'new',
            'amount' => '0.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config_snapshot' => ['cpu' => '12'],
            'config_pricing_snapshot' => [],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $createLocalService = new \ReflectionMethod(ProvisionService::class, 'createLocalService');
        /** @var Service $service */
        $service = $createLocalService->invoke(app(ProvisionService::class), $order->fresh(['product']));

        $this->assertTrue((bool) ($service->locked_pricing['monthly']['enabled'] ?? false));
        // 19.00 基础价 + 10.00 配置加价 = 29.00（不含商品初装费 8.00 与子项初装费 5.00）
        $this->assertSame('29.00', $service->locked_pricing['monthly']['base_amount']);
        $this->assertSame('290.00', $service->locked_pricing['annually']['base_amount']);

        $preview = app(ServiceRenewService::class)->previewForUser($user, (int) $service->id);
        $cycles = collect($preview['cycles'] ?? [])->keyBy('billing_cycle');
        $this->assertSame('29.00', $cycles['monthly']['original_amount'] ?? null);
        $this->assertSame('290.00', $cycles['annually']['original_amount'] ?? null);
    }

    public function test_elastic_zero_base_product_trial_locks_config_pricing_and_can_renew(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'pricing' => ['monthly' => '0.00'],
            'setup_fee' => '0.00',
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'bw',
                    'name' => '带宽',
                    'option_type' => 11,
                    'option_mode' => 'range',
                    'submit_field' => 'bw',
                    'qty_minimum' => 10,
                    'qty_maximum' => 100,
                    'qty_stage' => 1,
                    'sub' => [
                        [
                            'id' => 21,
                            'qty_minimum' => 10,
                            'qty_maximum' => 100,
                            'hidden' => 0,
                            'pricing' => ['monthly' => '2.00'],
                        ],
                    ],
                ],
            ],
        ])->save();

        $order = Order::query()->create([
            'order_no' => 'ORDTRIALEL'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => 'Elastic Trial Product',
            'product_type_snapshot' => (string) $product->product_type,
            'type' => 'new',
            'amount' => '0.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config_snapshot' => ['bw' => 10],
            'config_pricing_snapshot' => [],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $createLocalService = new \ReflectionMethod(ProvisionService::class, 'createLocalService');
        /** @var Service $service */
        $service = $createLocalService->invoke(app(ProvisionService::class), $order->fresh(['product']));

        $this->assertTrue((bool) ($service->locked_pricing['monthly']['enabled'] ?? false));
        $this->assertSame('20.00', $service->locked_pricing['monthly']['base_amount']);

        $preview = app(ServiceRenewService::class)->previewForUser($user, (int) $service->id);
        $monthly = collect($preview['cycles'] ?? [])->firstWhere('billing_cycle', BillingCycle::MONTHLY);
        $this->assertNotNull($monthly);
        $this->assertSame('20.00', $monthly['original_amount']);
    }

    public function test_free_and_onetime_services_cannot_list_cycles_or_renew(): void
    {
        $user = $this->createUser();
        $renewService = app(ServiceRenewService::class);

        $freeProduct = $this->createProduct();
        $freeProduct->forceFill([
            'pay_type' => ProductPayType::FREE,
            'pricing' => ['monthly' => '19.00'],
        ])->save();
        $freeService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $freeProduct->id,
            'name' => '免费服务',
            'billing_cycle' => BillingCycle::FREE,
            'amount' => 0,
            'status' => 1,
            'auto_renew' => 0,
        ]);

        $onetimeProduct = $this->createProduct();
        $onetimeProduct->forceFill([
            'pay_type' => ProductPayType::ONETIME,
            'pricing' => ['monthly' => '19.00', 'one_time' => '199.00'],
        ])->save();
        $onetimeService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $onetimeProduct->id,
            'name' => '一次性服务',
            'billing_cycle' => BillingCycle::ONE_TIME,
            'amount' => 199,
            'status' => 1,
            'auto_renew' => 0,
        ]);

        foreach ([$freeService, $onetimeService] as $service) {
            $preview = $renewService->previewForUser($user, (int) $service->id);
            $this->assertSame([], $preview['cycles']);

            try {
                $renewService->createRenewInvoiceForUser($user, (int) $service->id, BillingCycle::MONTHLY);
                $this->fail('免费或一次性服务不得创建续费账单');
            } catch (BusinessException $exception) {
                $this->assertSame('免费或一次性商品不支持续费', $exception->getMessage());
            }

            try {
                $renewService->createRenewOrderForUser($user, (int) $service->id, BillingCycle::MONTHLY);
                $this->fail('免费或一次性服务不得创建续费订单');
            } catch (BusinessException $exception) {
                $this->assertSame('免费或一次性商品不支持续费', $exception->getMessage());
            }
        }
    }

    public function test_upstream_export_carries_paid_trial_price_zero_ontrialfee_and_setup_fees_for_recurring_product(): void
    {
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'pay_type' => ProductPayType::RECURRING,
            'pricing' => ['monthly' => '19.00'],
            'setup_fee' => '8.00',
            'setup_fees' => ['monthly' => '2.00'],
            'trial_price' => '50.00',
        ])->save();

        $config = app(UpstreamProductService::class)->config((int) $product->id);
        $pricing = (array) ($config['data']['product_pricings'][0] ?? []);
        $payType = json_decode((string) $config['data']['products']['pay_type'], true);

        $this->assertSame(50.0, (float) ($pricing['ontrial'] ?? -1));
        $this->assertSame(0, (int) ($pricing['ontrialfee'] ?? -1));
        $this->assertSame(2.0, (float) ($pricing['msetupfee'] ?? -1));
        $this->assertSame(8.0, (float) ($pricing['qsetupfee'] ?? -1));
        $this->assertSame('recurring', (string) ($payType['pay_type'] ?? ''));
        $this->assertSame(1, (int) ($payType['pay_ontrial_status'] ?? 0));
    }

    public function test_upstream_export_carries_onetime_setup_fee_explicit_pay_type_and_disables_trial_for_non_recurring_products(): void
    {
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'pay_type' => ProductPayType::ONETIME,
            'pricing' => ['monthly' => '19.00', 'one_time' => '199.00'],
            'setup_fee' => '8.00',
            'setup_fees' => ['monthly' => '2.00', 'one_time' => '12.00'],
            'trial_price' => '50.00',
        ])->save();

        $this->assertFalse($product->fresh()->hasTrial());

        $config = app(UpstreamProductService::class)->config((int) $product->id);
        $pricing = (array) ($config['data']['product_pricings'][0] ?? []);
        $payType = json_decode((string) $config['data']['products']['pay_type'], true);

        $this->assertSame(-1, (int) ($pricing['ontrial'] ?? 0));
        $this->assertSame(0, (int) ($payType['pay_ontrial_status'] ?? -1));
        $this->assertSame(12.0, (float) ($pricing['osetupfee'] ?? -1));
        $this->assertSame('onetime', (string) ($payType['pay_type'] ?? ''));

        $product->forceFill(['pay_type' => ProductPayType::FREE])->save();
        $this->assertFalse($product->fresh()->hasTrial());

        $freeConfig = app(UpstreamProductService::class)->config((int) $product->id);
        $freePricing = (array) ($freeConfig['data']['product_pricings'][0] ?? []);
        $freePayType = json_decode((string) $freeConfig['data']['products']['pay_type'], true);
        $this->assertSame('free', (string) ($freePayType['pay_type'] ?? ''));
        $this->assertSame(-1, (int) ($freePricing['ontrial'] ?? 0));
        $this->assertSame(0, (int) ($freePayType['pay_ontrial_status'] ?? -1));
    }

    public function test_trial_days_max_scales_by_trial_cycle_type(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct();

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '小时试用上限通过',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_cycle_type' => 'hour',
            'trial_days' => 8760,
            'trial_price' => '1.00',
        ])->assertOk();

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '小时试用超限',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_cycle_type' => 'hour',
            'trial_days' => 8761,
            'trial_price' => '1.00',
        ])->assertUnprocessable()
            ->assertJsonStructure(['data' => ['errors' => ['trial_days']]]);

        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '按天试用超限',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_enabled' => true,
            'trial_cycle_type' => 'day',
            'trial_days' => 366,
            'trial_price' => '1.00',
        ])->assertUnprocessable()
            ->assertJsonStructure(['data' => ['errors' => ['trial_days']]]);
    }

    public function test_trial_build_locked_pricing_does_not_deadlock_when_all_quotes_fail(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'pricing' => ['monthly' => '0.00'],
            'config_options' => [],
        ])->save();

        $order = Order::query()->create([
            'order_no' => 'ORDTRIALFAIL'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => 'Elastic Fail Trial',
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

        $createLocalService = new \ReflectionMethod(ProvisionService::class, 'createLocalService');
        /** @var Service $service */
        $service = $createLocalService->invoke(app(ProvisionService::class), $order->fresh(['product']));

        $this->assertSame([], $service->locked_pricing);

        // 商品补配正价后，服务仍可正常获取续费周期，不会被全 enabled=false 快照死锁
        $product->forceFill(['pricing' => ['monthly' => '29.00']])->save();
        $preview = app(ServiceRenewService::class)->previewForUser($user, (int) $service->id);
        $monthly = collect($preview['cycles'] ?? [])->firstWhere('billing_cycle', BillingCycle::MONTHLY);
        $this->assertNotNull($monthly);
        $this->assertSame('29.00', $monthly['original_amount']);
    }

    public function test_trial_build_locked_pricing_only_locks_declared_cycles(): void
    {
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'pricing' => ['monthly' => '19.00'],
            'config_options' => [
                [
                    'id' => 1,
                    'field' => 'cpu',
                    'name' => 'CPU',
                    'option_type' => 1,
                    'option_mode' => 'select',
                    'submit_field' => 'cpu',
                    'sub' => [
                        [
                            'id' => 12,
                            'option_name_first' => '4',
                            'option_name' => '4 核',
                            'hidden' => 0,
                            'pricing' => [
                                'monthly' => '10.00',
                                'quarterly' => '30.00',
                                'semiannually' => '60.00',
                                'annually' => '100.00',
                            ],
                        ],
                    ],
                ],
            ],
        ])->save();

        $order = Order::query()->create([
            'order_no' => 'ORDTRIALDEC'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => 'Monthly Only Trial',
            'product_type_snapshot' => (string) $product->product_type,
            'type' => 'new',
            'amount' => '0.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => BillingCycle::ON_TRIAL,
            'quantity' => 1,
            'config_snapshot' => ['cpu' => '12'],
            'config_pricing_snapshot' => [],
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $createLocalService = new \ReflectionMethod(ProvisionService::class, 'createLocalService');
        /** @var Service $service */
        $service = $createLocalService->invoke(app(ProvisionService::class), $order->fresh(['product']));

        $this->assertTrue((bool) ($service->locked_pricing['monthly']['enabled'] ?? false));
        $this->assertSame('29.00', $service->locked_pricing['monthly']['base_amount']);
        foreach ([BillingCycle::QUARTERLY, BillingCycle::SEMIANNUALLY, BillingCycle::ANNUALLY] as $undeclaredCycle) {
            $this->assertFalse((bool) ($service->locked_pricing[$undeclaredCycle]['enabled'] ?? true));
            $this->assertNull($service->locked_pricing[$undeclaredCycle]['base_amount'] ?? null);
        }
    }

    public function test_free_and_onetime_services_reject_enable_auto_renew_but_allow_disable(): void
    {
        $user = $this->createUser();
        $renewService = app(ServiceRenewService::class);

        $freeProduct = $this->createProduct();
        $freeProduct->forceFill([
            'pay_type' => ProductPayType::FREE,
            'pricing' => ['monthly' => '19.00'],
        ])->save();
        $freeService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $freeProduct->id,
            'name' => '免费服务自动续费校验',
            'billing_cycle' => BillingCycle::FREE,
            'amount' => 0,
            'status' => 1,
            'auto_renew' => 1,
        ]);

        $onetimeProduct = $this->createProduct();
        $onetimeProduct->forceFill([
            'pay_type' => ProductPayType::ONETIME,
            'pricing' => ['one_time' => '199.00'],
        ])->save();
        $onetimeService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $onetimeProduct->id,
            'name' => '一次性服务自动续费校验',
            'billing_cycle' => BillingCycle::ONE_TIME,
            'amount' => 199,
            'status' => 1,
            'auto_renew' => 1,
        ]);

        foreach ([$freeService, $onetimeService] as $service) {
            try {
                $renewService->updateAutoRenewForUser($user, (int) $service->id, 1);
                $this->fail('免费或一次性服务不得开启自动续费');
            } catch (BusinessException $exception) {
                $this->assertSame('免费或一次性商品不支持自动续费', $exception->getMessage());
            }

            $result = $renewService->updateAutoRenewForUser($user, (int) $service->id, 0);
            $this->assertSame(0, $result['auto_renew']);
            $this->assertSame(0, (int) $service->fresh()->auto_renew);
        }
    }

    public function test_update_product_request_cross_validates_partial_trial_updates(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct(trial: true);
        $product->forceFill([
            'trial_cycle_type' => 'hour',
            'trial_days' => 720,
        ])->save();

        // hour 720 商品仅改 trial_days=500（不传 trial_cycle_type）：应沿用 hour 上限并通过
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '局部更新小时时长',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_days' => 500,
        ])->assertOk();
        $this->assertSame(500, (int) $product->fresh()->trial_days);
        $this->assertSame('hour', $product->fresh()->trialCycleType());

        // hour 720 商品仅改 trial_cycle_type='day'（不传 trial_days）：交叉校验应 422 拦截
        $product->forceFill(['trial_days' => 720, 'trial_cycle_type' => 'hour'])->save();
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '局部切换按天超限',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '19.00'],
            'trial_cycle_type' => 'day',
        ])->assertUnprocessable()
            ->assertJsonStructure(['data' => ['errors' => ['trial_days']]]);
    }

    public function test_admin_update_preserves_unknown_upstream_trial_conditions_and_keeps_checkout_fail_closed(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_LIST, AdminPermissions::PRODUCT_MANAGE]));
        $user = $this->createUser();
        $product = $this->createProduct(trial: true);
        $product->forceFill(['trial_conditions' => ['email', 'vip_only']])->save();

        // 1. 后台详情返回已知 conditions 与未知 unsupported_conditions
        $this->getJson('/api/v2/admin/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.product.trial.conditions', ['email'])
            ->assertJsonPath('data.product.trial.unsupported_conditions', ['vip_only']);

        // 2. 仅修改名称与价格（未传 trial_conditions）：完整保留原值，不能静默剥离未知条件
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '仅改名保留未知试用条件',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '25.00'],
        ])->assertOk()
            ->assertJsonPath('data.product.trial.unsupported_conditions', ['vip_only']);

        $fresh = $product->fresh();
        $this->assertSame(['email', 'vip_only'], $fresh->rawTrialConditions());

        // 3. 通过管理端提交已知 trial_conditions 且试用仍开启：自动合并保留未知条件
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '改已知条件仍保留未知条件',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '25.00'],
            'trial_enabled' => true,
            'trial_days' => 7,
            'trial_price' => '1.00',
            'trial_conditions' => ['phone'],
        ])->assertOk()
            ->assertJsonPath('data.product.trial.conditions', ['phone'])
            ->assertJsonPath('data.product.trial.unsupported_conditions', ['vip_only']);

        $fresh = $product->fresh();
        $this->assertSame(['phone', 'vip_only'], $fresh->rawTrialConditions());

        // 下单链路仍 fail-closed 拦截
        $quote = app(CheckoutService::class)->quote($fresh, BillingCycle::ON_TRIAL);
        $quoteToken = app(CheckoutSecurityService::class)->issueQuoteToken(
            (int) $fresh->id,
            BillingCycle::ON_TRIAL,
            [],
            $quote,
            ['user_id' => (int) $user->id],
        )['quote_token'];

        try {
            app(CheckoutService::class)->create((int) $user->id, [
                'product_id' => (int) $fresh->id,
                'billing_cycle' => BillingCycle::ON_TRIAL,
                'quantity' => 1,
                'config' => [],
                'quote_token' => $quoteToken,
            ], ['idempotency_key' => 'trial-preserve-unknown-'.uniqid()]);
            $this->fail('编辑后未知上游试用条件必须继续 fail-closed 拦截');
        } catch (BusinessException $exception) {
            $this->assertSame(40301, $exception->getErrorCode());
            $this->assertStringContainsString('vip_only', $exception->getMessage());
        }

        // 4. 显式关闭试用时允许清空 trial_conditions
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '关闭试用清空条件',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['monthly' => '25.00'],
            'trial_enabled' => false,
            'trial_conditions' => [],
        ])->assertOk()
            ->assertJsonPath('data.product.trial.enabled', false)
            ->assertJsonPath('data.product.trial.unsupported_conditions', []);

        $this->assertSame([], $product->fresh()->rawTrialConditions());
    }

    public function test_free_and_onetime_products_reject_explicit_trial_enable_and_auto_clear_on_pay_type_switch(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::PRODUCT_MANAGE]));
        $product = $this->createProduct(trial: true);

        // 1. 新建 free / onetime 商品显式开启试用 -> 422
        $this->postJson('/api/v2/admin/products', [
            'display_name' => '免费禁止试用',
            'third_product_group_id' => (int) $product->product_group_id,
            'pay_type' => ProductPayType::FREE,
            'pricing' => [],
            'trial_enabled' => true,
            'trial_days' => 7,
        ])->assertUnprocessable()
            ->assertJsonStructure(['data' => ['errors' => ['trial_enabled']]]);

        $this->postJson('/api/v2/admin/products', [
            'display_name' => '一次性禁止试用',
            'third_product_group_id' => (int) $product->product_group_id,
            'pay_type' => ProductPayType::ONETIME,
            'pricing' => ['one_time' => '199.00'],
            'trial_enabled' => true,
            'trial_days' => 7,
        ])->assertUnprocessable()
            ->assertJsonStructure(['data' => ['errors' => ['trial_enabled']]]);

        // 2. 将既有试用周期品切换为 onetime 且未显式开启试用：自动关闭 trial_enabled，不卡死管理员
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '切一次性自动关试用',
            'third_product_group_id' => (int) $product->product_group_id,
            'pay_type' => ProductPayType::ONETIME,
            'pricing' => ['one_time' => '199.00'],
        ])->assertOk();

        $switched = $product->fresh();
        $this->assertSame(ProductPayType::ONETIME, $switched->payType());
        $this->assertSame(0, (int) $switched->trial_enabled);
        $this->assertFalse($switched->hasTrial());

        // 3. 已为 onetime 的商品再次显式开启试用 -> 422
        $this->putJson('/api/v2/admin/products/'.$product->id, [
            'display_name' => '一次性编辑再开试用',
            'third_product_group_id' => (int) $product->product_group_id,
            'pricing' => ['one_time' => '199.00'],
            'trial_enabled' => true,
            'trial_days' => 7,
        ])->assertUnprocessable()
            ->assertJsonStructure(['data' => ['errors' => ['trial_enabled']]]);
    }

    public function test_upstream_trial_sync_caps_day_cycle_at_365_and_hour_cycle_at_8760(): void
    {
        $syncMethod = new \ReflectionMethod(ProductSyncService::class, 'buildImportedTrialPayload');
        $syncService = app(ProductSyncService::class);

        $syncDay = $syncMethod->invoke($syncService, [
            'ontrial' => 1,
            'ontrial_cycle' => 999,
            'ontrial_cycle_type' => 'day',
            'ontrial_price' => '1.00',
        ]);
        $this->assertSame(365, $syncDay['trial_days']);

        $syncHour = $syncMethod->invoke($syncService, [
            'ontrial' => 1,
            'ontrial_cycle' => 9999,
            'ontrial_cycle_type' => 'hour',
            'ontrial_price' => '1.00',
        ]);
        $this->assertSame(8760, $syncHour['trial_days']);

        $manifest = app(PluginScanner::class)->requireManifest(PluginDomain::UPSTREAM, 'zjmf_finance');
        app(PluginFileLoader::class)->ensureLoaded($manifest);
        $catalogClass = 'TuraIDC\\Plugins\\Servers\\ZjmfFinance\\Lib\\ZjmfCatalogService';
        $catalogInstance = (new \ReflectionClass($catalogClass))->newInstanceWithoutConstructor();
        $extractMethod = new \ReflectionMethod($catalogClass, 'extractTrialFromResponse');

        $extractedDay = $extractMethod->invoke($catalogInstance, [
            'products' => [
                'pay_type' => json_encode([
                    'pay_ontrial_status' => 1,
                    'pay_ontrial_cycle' => 999,
                    'pay_ontrial_cycle_type' => 'day',
                    'pay_ontrial_num' => 1,
                ]),
            ],
            'product_pricings' => [['ontrial' => '1.00']],
        ]);
        $this->assertSame(365, $extractedDay['ontrial_cycle']);

        $extractedHour = $extractMethod->invoke($catalogInstance, [
            'products' => [
                'pay_type' => json_encode([
                    'pay_ontrial_status' => 1,
                    'pay_ontrial_cycle' => 9999,
                    'pay_ontrial_cycle_type' => 'hour',
                    'pay_ontrial_num' => 1,
                ]),
            ],
            'product_pricings' => [['ontrial' => '1.00']],
        ]);
        $this->assertSame(8760, $extractedHour['ontrial_cycle']);
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'v2-trial-'.$suffix,
            'label' => 'V2 Trial',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'v2-trial-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'V2 Trial',
            'email' => 'v2-trial-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'trial-user-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'nickname' => 'Trial User',
            'status' => 1,
        ]);
    }

    private function createProduct(bool $trial = false): Product
    {
        $suffix = bin2hex(random_bytes(4));
        $firstGroup = FirstProductGroup::query()->create([
            'code' => 'trial-'.$suffix,
            'name' => 'Trial '.$suffix,
            'slug' => 'trial-'.$suffix,
            'description' => 'Trial',
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
            'legacy_product_type' => 'trial-'.$suffix,
        ]);
        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => (int) $firstGroup->id,
            'name' => 'Trial Second '.$suffix,
            'slug' => 'trial-second-'.$suffix,
            'description' => 'Trial Second',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
        $thirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => (int) $secondGroup->id,
            'name' => 'Trial Third '.$suffix,
            'slug' => 'trial-third-'.$suffix,
            'description' => 'Trial Third',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);

        return Product::query()->create([
            'product_group_id' => (int) $thirdGroup->id,
            'service_type_code' => (string) $firstGroup->code,
            'custom_display_name' => 'Trial Product',
            'product_type' => (string) $firstGroup->code,
            'pricing' => ['monthly' => '19.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'stock' => -1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 0,
            'trial_enabled' => $trial ? 1 : 0,
            'trial_days' => $trial ? 7 : 0,
            'trial_price' => $trial ? '1.50' : '0.00',
            'trial_once_per_user' => 1,
            'trial_cycle_type' => 'day',
            'trial_max_per_user' => 1,
            'trial_num_rule' => 0,
            'trial_conditions' => [],
        ])->refresh();
    }
}
