<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Actions;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderType;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\CouponService;

/**
 * 服务续费预览组装动作。
 *
 * 职责边界：
 * - 基于 `CalculateServiceRenewPricingAction` 产出的周期定价配置，叠加用户优惠券可用列表与选中试算；
 * - 通过 `App\ValueObjects\Money` 整数分统一校验成本底线与迁移历史服务的 50% 优惠底线；
 * - 复用同服务既有未付/逾期续费账单 ID 排除其自身优惠券预占，避免用户重开续费弹窗看不到已绑定限次券；
 * - 本动作纯只读，不产生写锁、不修改账单/服务状态。
 */
final class PreviewServiceRenewAction
{
    public function __construct(
        private readonly CouponService $couponService,
        private readonly CalculateServiceRenewPricingAction $pricingAction,
    ) {}

    /**
     * 组装面向用户的服务续费预览载荷。
     *
     * @param  array{
     *     cycles: list<array<string, mixed>>,
     *     default_cycle: string,
     *     supports_upstream: bool,
     *     upstream_cycles_unavailable: bool,
     *     legacy_payment_floor: bool,
     *     host_id: int
     * }  $renewConfig
     * @return array<string, mixed>
     */
    public function execute(
        User $user,
        Service $service,
        ?Product $effectiveProduct,
        array $renewConfig,
        ?string $selectedBillingCycle = null,
        int $userCouponId = 0,
    ): array {
        $rawProductPricing = $effectiveProduct instanceof Product ? $effectiveProduct->getAttribute('pricing') : null;
        $productPricing = Service::extractSupportedRenewPricing(is_array($rawProductPricing) ? $rawProductPricing : []);

        $currentCycle = collect($renewConfig['cycles'])->firstWhere('billing_cycle', (string) $service->billing_cycle)
            ?? collect($renewConfig['cycles'])->first();
        $previewAmountMoney = is_array($currentCycle)
            ? $this->pricingAction->parseMoneyOrZero($currentCycle['amount'] ?? null)
            : $this->pricingAction->parseMoneyOrZero(0);

        $resolvedBillingCycle = trim((string) ($selectedBillingCycle ?: $renewConfig['default_cycle']));
        $selectedCycleConfig = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $resolvedBillingCycle);
        if (! is_array($selectedCycleConfig)) {
            $resolvedBillingCycle = $renewConfig['default_cycle'];
            $selectedCycleConfig = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $resolvedBillingCycle);
        }

        $selectedAmountMoney = is_array($selectedCycleConfig)
            ? $this->pricingAction->parseMoneyOrZero($selectedCycleConfig['amount'] ?? null)
            : $previewAmountMoney;
        $selectedAmount = (float) $selectedAmountMoney->toYuanString();

        $reusableInvoiceId = $this->findReusableOpenRenewInvoiceId($user, $service, $resolvedBillingCycle);

        $availableCoupons = is_array($selectedCycleConfig) && $effectiveProduct instanceof Product
            ? $this->couponService->availableCouponsForCheckout(
                (int) $user->id,
                $effectiveProduct,
                $resolvedBillingCycle,
                $selectedAmount,
                'renew',
                $reusableInvoiceId
            )
            : [];

        $legacyFloor = $renewConfig['legacy_payment_floor'];
        $selectedCostMoney = is_array($selectedCycleConfig)
            ? $this->pricingAction->parseMoneyOrZero($selectedCycleConfig['cost_amount'] ?? null)
            : $this->pricingAction->parseMoneyOrZero(0);

        $availableCoupons = array_values(array_filter(
            $availableCoupons,
            fn (array $coupon): bool => $this->pricingAction->isCouponPayableAllowed(
                $selectedAmountMoney,
                $this->pricingAction->parseMoneyOrZero($coupon['final_amount'] ?? null),
                $selectedCostMoney,
                $legacyFloor,
            )
        ));

        $selectedCoupon = null;
        if (is_array($selectedCycleConfig) && $effectiveProduct instanceof Product && $userCouponId > 0) {
            try {
                $candidateCoupon = $this->couponService->previewOwnedCoupon(
                    $userCouponId,
                    (int) $user->id,
                    $effectiveProduct,
                    $resolvedBillingCycle,
                    $selectedAmount,
                    'renew',
                    $reusableInvoiceId
                );
                if (is_array($candidateCoupon)) {
                    $couponFinalMoney = $this->pricingAction->parseMoneyOrZero($candidateCoupon['final_amount'] ?? null);
                    if ($this->pricingAction->isCouponPayableAllowed(
                        $selectedAmountMoney,
                        $couponFinalMoney,
                        $selectedCostMoney,
                        $legacyFloor,
                    )) {
                        $selectedCoupon = $candidateCoupon;
                    }
                }
            } catch (\Throwable) {
                $selectedCoupon = null;
            }
        }

        $cycles = collect($renewConfig['cycles'])
            ->map(function (array $cycle) use ($effectiveProduct, $user, $userCouponId, $legacyFloor, $reusableInvoiceId): array {
                $cycleAmountMoney = $this->pricingAction->parseMoneyOrZero($cycle['amount'] ?? null);
                $cycleCostMoney = $this->pricingAction->parseMoneyOrZero($cycle['cost_amount'] ?? null);
                $originalAmount = (string) ($cycle['original_amount'] ?? $cycleAmountMoney->toYuanString());
                $discountAmount = '0.00';
                $finalAmount = $cycleAmountMoney->toYuanString();

                if ($effectiveProduct instanceof Product && $userCouponId > 0) {
                    try {
                        $couponPayload = $this->couponService->previewOwnedCoupon(
                            $userCouponId,
                            (int) $user->id,
                            $effectiveProduct,
                            (string) ($cycle['billing_cycle'] ?? ''),
                            (float) $cycleAmountMoney->toYuanString(),
                            'renew',
                            $reusableInvoiceId
                        );

                        if (is_array($couponPayload)) {
                            $couponFinalMoney = $this->pricingAction->parseMoneyOrZero($couponPayload['final_amount'] ?? null);
                            if ($this->pricingAction->isCouponPayableAllowed(
                                $cycleAmountMoney,
                                $couponFinalMoney,
                                $cycleCostMoney,
                                $legacyFloor,
                            )) {
                                $discountAmount = (string) ($couponPayload['discount_amount'] ?? '0.00');
                                $finalAmount = (string) ($couponPayload['final_amount'] ?? $originalAmount);
                            }
                        }
                    } catch (\Throwable) {
                        // 单个周期不满足优惠条件时保留原价展示
                    }
                }

                return [
                    ...$cycle,
                    'original_amount' => $originalAmount,
                    'discount_amount' => $discountAmount,
                    'amount' => $finalAmount,
                ];
            })
            ->values()
            ->all();

        $billingCycle = (string) $service->billing_cycle;

        return [
            'service_id' => (int) $service->id,
            'service_name' => (string) $service->name,
            'billing_cycle' => $billingCycle,
            'billing_cycle_label' => BillingCycle::label($billingCycle, $billingCycle),
            'expires_at' => $service->expires_at?->format('Y-m-d H:i:s'),
            'renew_price' => $previewAmountMoney->toYuanString(),
            'auto_renew' => (int) $service->auto_renew,
            'supports_upstream' => $renewConfig['supports_upstream'],
            'upstream_host_id' => $renewConfig['host_id'],
            'upstream_cycles_unavailable' => $renewConfig['upstream_cycles_unavailable'],
            'cycles' => $cycles,
            'default_cycle' => $resolvedBillingCycle,
            'available_coupons' => $availableCoupons,
            'selected_user_coupon_id' => is_array($selectedCoupon) ? (int) ($selectedCoupon['user_coupon_id'] ?? 0) : 0,
            'selected_coupon' => $selectedCoupon,
            'has_locked_pricing' => $service->usesCustomRenewPricing($productPricing),
            'has_custom_renew_pricing' => $service->usesCustomRenewPricing($productPricing),
        ];
    }

    /**
     * 查找当前服务可复用的未付/逾期续费账单 ID，用于预览阶段排除自身优惠券预占。
     */
    private function findReusableOpenRenewInvoiceId(User $user, Service $service, string $resolvedBillingCycle): ?int
    {
        $openRenewInvoices = Invoice::query()
            ->select(['id', 'billing_cycle', 'user_coupon_id'])
            ->where('user_id', (int) $user->id)
            ->where('service_id', (int) $service->id)
            ->where('type', OrderType::RENEW)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->orderByDesc('id')
            ->get();

        $reusableOpenInvoice = $openRenewInvoices->first(
            static fn (Invoice $candidate): bool => (string) $candidate->billing_cycle === $resolvedBillingCycle
        ) ?? $openRenewInvoices->first();

        return $reusableOpenInvoice instanceof Invoice ? (int) $reusableOpenInvoice->id : null;
    }
}
