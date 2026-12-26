<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Services\Finance\CheckoutService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 配置项子项初装费与系数（对齐魔方子项 setup_fee / coefficient）。
 *
 * 语义：
 *   - coefficient（默认 1）作用于子项周期价（单选子项与范围型档位步价）；
 *   - sub.setup_fee 是该子项被选中时的一次性初装费，汇总进设置费，
 *     不参与折扣基数、不乘系数。
 */
class ProductConfigSubItemPricingTest extends TestCase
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

    public function test_sub_item_coefficient_scales_price_and_setup_fee_joins_setup_total(): void
    {
        $product = Product::query()->create([
            'name' => 'subitem-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '5.00',
            'config_options' => [[
                'id' => 1,
                'field' => 'bandwidth',
                'form_key' => 'bandwidth',
                'name' => '带宽',
                'option_name' => '带宽',
                'option_type' => 1,
                'option_mode' => 'select',
                'required' => 1,
                'hidden' => 0,
                'sub' => [[
                    'id' => 'bw_10m',
                    'option_name' => '10M',
                    'option_name_first' => '10M',
                    'pricing' => ['monthly' => '20.00'],
                    // 系数 1.5 → 周期价 20 × 1.5 = 30；初装费 7 元不乘系数
                    'coefficient' => '1.5',
                    'setup_fee' => '7.00',
                    'hidden' => 0,
                ]],
            ]],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $quote = app(CheckoutService::class)->quote($product, 'monthly', ['bandwidth' => '10M'], 1);

        // 配置项金额 = 20 × 1.5 = 30.00
        $this->assertSame('30.00', $quote['config_amount']);
        // 设置费 = 商品周期初装费 5.00 + 子项初装费 7.00 = 12.00
        $this->assertSame('12.00', $quote['unit_setup_fee']);
        // 合计 = 10 + 30 + 12 = 52.00
        $this->assertSame('52.00', $quote['total_amount']);
    }

    public function test_missing_coefficient_defaults_to_one(): void
    {
        $product = Product::query()->create([
            'name' => 'subitem-nocoeff-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [[
                'id' => 1,
                'field' => 'bandwidth',
                'form_key' => 'bandwidth',
                'name' => '带宽',
                'option_name' => '带宽',
                'option_type' => 1,
                'option_mode' => 'select',
                'required' => 1,
                'hidden' => 0,
                'sub' => [[
                    'id' => 'bw_20m',
                    'option_name' => '20M',
                    'option_name_first' => '20M',
                    'pricing' => ['monthly' => '20.00'],
                    'hidden' => 0,
                ]],
            ]],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $quote = app(CheckoutService::class)->quote($product, 'monthly', ['bandwidth' => '20M'], 2);

        // 无系数 → 20.00；数量 2 缩放 40.00
        $this->assertSame('40.00', $quote['config_amount']);
        $this->assertSame('0.00', $quote['unit_setup_fee']);
    }

    public function test_range_tier_with_negative_price_rejects_when_hit_and_allows_other_valid_tier(): void
    {
        $product = Product::query()->create([
            'name' => 'subitem-range-neg-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '10.00'],
            'setup_fee' => '0.00',
            'config_options' => [[
                'id' => 1,
                'field' => 'data_disk',
                'form_key' => 'data_disk',
                'name' => '数据盘',
                'option_name' => '数据盘',
                'option_type' => 14,
                'option_mode' => 'range',
                'qty_minimum' => 1,
                'qty_maximum' => 100,
                'qty_stage' => 1,
                'required' => 1,
                'hidden' => 0,
                'sub' => [
                    [
                        'id' => 'tier_disabled',
                        'qty_minimum' => 1,
                        'qty_maximum' => 50,
                        'pricing' => ['monthly' => '-1.00'],
                        'hidden' => 0,
                    ],
                    [
                        'id' => 'tier_valid',
                        'qty_minimum' => 51,
                        'qty_maximum' => 100,
                        'pricing' => ['monthly' => '2.00'],
                        'hidden' => 0,
                    ],
                ],
            ]],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $checkout = app(CheckoutService::class);

        // 1. 命中负价禁用档位（1..50）-> 422 拦截，不得按免费放行
        try {
            $checkout->quote($product, 'monthly', ['data_disk' => 20], 1);
            $this->fail('命中 -1 禁用范围档位时必须拦截');
        } catch (BusinessException $exception) {
            $this->assertSame(422, $exception->getCode());
            $this->assertSame(42200, $exception->getErrorCode());
            $this->assertSame('所选配置在当前计费周期不可用', $exception->getMessage());
        }

        // 2. 命中有效第二档位（51..100）-> 正常计价，不被第一档 -1 误杀
        $validQuote = $checkout->quote($product, 'monthly', ['data_disk' => 60], 1);
        $this->assertSame('120.00', $validQuote['config_amount']);
        $this->assertSame('130.00', $validQuote['total_amount']);
    }

    public function test_select_option_with_negative_price_rejects_and_negative_fallback_fee_clamps_to_zero(): void
    {
        $product = Product::query()->create([
            'name' => 'subitem-select-neg-'.bin2hex(random_bytes(4)),
            'product_type' => 'server',
            'pricing' => ['monthly' => '50.00'],
            'setup_fee' => '0.00',
            'config_options' => [[
                'id' => 1,
                'field' => 'line',
                'form_key' => 'line',
                'name' => '线路',
                'option_name' => '线路',
                'option_type' => 1,
                'option_mode' => 'select',
                'required' => 1,
                'hidden' => 0,
                'sub' => [
                    [
                        'id' => 'line_disabled',
                        'option_name' => '停售线路',
                        'option_name_first' => 'disabled_line',
                        'pricing' => ['monthly' => '-1.00'],
                        'hidden' => 0,
                    ],
                    [
                        'id' => 'line_neg_fee',
                        'option_name' => '负附加费线路',
                        'option_name_first' => 'neg_fee_line',
                        'pricing' => ['monthly' => '0.00', 'monthly_fee' => '-15.00'],
                        'hidden' => 0,
                    ],
                ],
            ]],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $checkout = app(CheckoutService::class);

        // 1. 单选子项为 -1.00 -> 422 拦截
        try {
            $checkout->quote($product, 'monthly', ['line' => 'disabled_line'], 1);
            $this->fail('单选子项负价必须拦截');
        } catch (BusinessException $exception) {
            $this->assertSame(422, $exception->getCode());
            $this->assertSame(42200, $exception->getErrorCode());
            $this->assertSame('所选配置在当前计费周期不可用', $exception->getMessage());
        }

        // 2. monthly=0 且 monthly_fee 为负数 -> 钳制为 0，不能倒扣基础价
        $clampedQuote = $checkout->quote($product, 'monthly', ['line' => 'neg_fee_line'], 1);
        $this->assertSame('0.00', $clampedQuote['config_amount']);
        $this->assertSame('50.00', $clampedQuote['total_amount']);
    }
}
