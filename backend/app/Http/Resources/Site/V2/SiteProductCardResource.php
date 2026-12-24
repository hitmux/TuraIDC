<?php

declare(strict_types=1);

namespace App\Http\Resources\Site\V2;

use App\Constants\BillingCycle;
use App\Http\Resources\Site\V2\Concerns\ResolvesSiteAgentDiscount;
use App\Models\Product;
use App\Services\ProductCatalog\ProductDescriptionService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSpecHighlightService;
use App\Services\ProductCatalog\ProductStartingPriceResolver;
use App\Support\Money;
use App\Support\ProductGroupHierarchyFields;
use App\Support\ProductPayType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteProductCardResource extends JsonResource
{
    use ResolvesSiteAgentDiscount;

    private const BILLING_CYCLES = BillingCycle::RENEWABLE_LABELS;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->resource;
        $display = app(ProductDisplayNameResolver::class)->resolveForProduct($product);
        $specHighlight = app(ProductSpecHighlightService::class);
        $hierarchy = ProductGroupHierarchyFields::fromProduct($product);
        $productType = (string) ($hierarchy['product_type'] ?? $hierarchy['service_type_code'] ?? $product->product_type ?? '');
        $payType = $product->payType();
        $pricing = $this->pricing($product, $payType);
        $primaryCycle = $this->primaryCycle($pricing, $payType);
        $primaryPrice = $primaryCycle !== '' ? ($pricing[$primaryCycle] ?? '0.00') : '0.00';

        // 弹性商品（配置项组合定价）没有基础月价：起价回落到「最低配置」的月价之和，
        // 否则购物车卡片会显示 ¥0.00。免费与一次性买断商品不回落，避免主价被月付配置价覆盖。
        if ($payType !== ProductPayType::FREE && $payType !== ProductPayType::ONETIME && (float) $primaryPrice <= 0) {
            $starting = app(ProductStartingPriceResolver::class)->resolve($product);
            if ($starting['source'] === 'config_options') {
                $primaryCycle = $starting['cycle'];
                $primaryPrice = $starting['amount'];
            }
        }
        $agentDiscount = $this->siteAgentDiscount($product, $request, $primaryPrice);
        // 分组浏览（/product-groups/{id}/products）用的就是这个资源，是购物车卡片网格
        // 的主要数据源，所以描述必须在这里下发；自动生成与 spec_highlights 同源，算一次两处用。
        $highlights = $specHighlight->resolveHighlightsForProduct($product);
        $description = app(ProductDescriptionService::class)->resolve($product, $highlights);

        return [
            'id' => (int) $product->id,
            'name' => (string) ($display['product_display_name'] !== '' ? $display['product_display_name'] : ($product->custom_display_name ?? '')),
            'display_name' => (string) $display['product_display_name'],
            'product_display_name' => (string) $display['product_display_name'],
            'combined_display_name' => (string) $display['combined_display_name'],
            'product_spec_display' => (string) $display['product_spec_display'],
            'cpu_memory_display' => (string) $display['cpu_memory_display'],
            'cpu_display' => (string) ($display['cpu_display'] ?? ''),
            'memory_display' => (string) ($display['memory_display'] ?? ''),
            'cpu_model_name' => (string) ($product->getAttribute('cpu_model_name') ?? ''),
            'cpu_base_frequency' => (string) ($product->getAttribute('cpu_base_frequency') ?? ''),
            'cpu_turbo_frequency' => (string) ($product->getAttribute('cpu_turbo_frequency') ?? ''),
            'product_type' => $productType,
            ...$hierarchy,
            'pay_type' => $payType,
            'pricing' => $pricing,
            'pricing_entries' => $this->pricingEntries($pricing, $product),
            'primary_cycle' => $primaryCycle,
            'primary_price' => $primaryPrice,
            'setup_fee' => number_format((float) ($product->setup_fee ?? 0), 2, '.', ''),
            'stock' => (int) ($product->stock ?? -1),
            'auto_setup' => (int) ($product->auto_setup ?? 0),
            // 当前履约链路按单笔订单开通单台实例，站点对外资源统一收口为 false，防止展示多件购买入口
            'allow_qty' => false,
            // 试用：卡片上要显示「试用价 + 天数」的角标，没有这组字段前端只能靠猜
            'trial' => [
                'enabled' => $product->hasTrial(),
                'days' => (int) ($product->trial_days ?? 0),
                'price' => number_format($product->trialPrice(), 2, '.', ''),
                // 折后试用价：与主周期同一套用户层级折扣（客户组/代理组）。不下发它前端
                // 只能显示原价，与主价格「¥4.50 9折」口径不一致。
                'discounted_price' => (static function () use ($product, $agentDiscount): string {
                    $price = (float) number_format($product->trialPrice(), 2, '.', '');
                    $rate = (float) ($agentDiscount['agent_discount_rate'] ?? 100);
                    if ($rate >= 100) {
                        return number_format($price, 2, '.', '');
                    }

                    return number_format(Money::round(Money::multiply($price, Money::divide($rate, 100))), 2, '.', '');
                })(),

                'once_per_user' => (int) ($product->trial_once_per_user ?? 1) === 1,

                'cycle_type' => $product->trialCycleType(),

                'max_per_user' => $product->trialMaxPerUser(),

                'num_rule' => $product->trialCountsActiveOnly(),

                'conditions' => $product->trialConditions(),
            ],
            'spec_highlights' => $highlights,
            'description_html' => $description['html'],
            'spec_highlight_text' => $specHighlight->highlightText($highlights),
            ...$agentDiscount,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pricing(Product $product, string $payType): array
    {
        if ($payType === ProductPayType::FREE) {
            return [BillingCycle::FREE => '0.00'];
        }

        if ($payType === ProductPayType::ONETIME) {
            $rawPricing = (array) ($product->pricing ?? []);
            $rawAmount = $rawPricing[BillingCycle::ONE_TIME] ?? 0;
            if (is_numeric($rawAmount) && (float) $rawAmount < 0) {
                return [];
            }

            $onetimeAmount = is_numeric($rawAmount)
                ? number_format((float) $rawAmount, 2, '.', '')
                : '0.00';

            return [BillingCycle::ONE_TIME => $onetimeAmount];
        }

        $pricing = [];

        foreach ((array) ($product->pricing ?? []) as $cycle => $amount) {
            $cycle = (string) $cycle;
            if (! array_key_exists($cycle, self::BILLING_CYCLES) || (float) $amount < 0) {
                continue;
            }

            $pricing[$cycle] = is_numeric($amount)
                ? number_format((float) $amount, 2, '.', '')
                : '0.00';
        }

        return $pricing;
    }

    /**
     * @param  array<string, string>  $pricing
     * @return array<int, array<string, string>>
     */
    private function pricingEntries(array $pricing, Product $product): array
    {
        $payType = $product->payType();

        if ($payType === ProductPayType::FREE) {
            return [[
                'cycle' => BillingCycle::FREE,
                'label' => '免费领取',
                'amount' => '0.00',
                'setup_fee' => '0.00',
                'total_amount' => '0.00',
                'pay_type' => ProductPayType::FREE,
            ]];
        }

        if ($payType === ProductPayType::ONETIME) {
            if (! array_key_exists(BillingCycle::ONE_TIME, $pricing)) {
                return [];
            }

            $onetimeAmount = $pricing[BillingCycle::ONE_TIME];
            $onetimeSetupFee = number_format($product->getSetupFeeByBillingCycle(BillingCycle::ONE_TIME), 2, '.', '');

            return [[
                'cycle' => BillingCycle::ONE_TIME,
                'label' => '一次性买断',
                'amount' => $onetimeAmount,
                'setup_fee' => $onetimeSetupFee,
                'total_amount' => Money::format(Money::add($onetimeAmount, $onetimeSetupFee)),
                'pay_type' => ProductPayType::ONETIME,
            ]];
        }

        $entries = [];

        foreach (self::BILLING_CYCLES as $cycle => $label) {
            if (! array_key_exists($cycle, $pricing)) {
                continue;
            }

            $amount = $pricing[$cycle];
            // 每周期独立初装费：优先取 setup_fees[$cycle]，未配置回落全局 setup_fee
            $entrySetupFee = number_format($product->getSetupFeeByBillingCycle($cycle), 2, '.', '');
            $entries[] = [
                'cycle' => $cycle,
                'label' => $label,
                'amount' => $amount,
                'setup_fee' => $entrySetupFee,
                'total_amount' => Money::format(Money::add($amount, $entrySetupFee)),
            ];
        }

        return $entries;
    }

    /**
     * @param  array<string, string>  $pricing
     */
    private function primaryCycle(array $pricing, string $payType): string
    {
        if ($payType === ProductPayType::FREE) {
            return BillingCycle::FREE;
        }

        if ($payType === ProductPayType::ONETIME) {
            return array_key_exists(BillingCycle::ONE_TIME, $pricing) ? BillingCycle::ONE_TIME : '';
        }

        foreach (self::BILLING_CYCLES as $cycle => $_label) {
            if (isset($pricing[$cycle]) && (float) $pricing[$cycle] > 0) {
                return $cycle;
            }
        }

        return array_key_first($pricing) ?? '';
    }
}
