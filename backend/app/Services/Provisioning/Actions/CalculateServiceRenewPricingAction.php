<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Actions;

use App\Constants\BillingCycle;
use App\Enums\ServiceStatusEnum;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\AgentDiscountService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\Contracts\ProvidesRenewableCycleFiltering;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\ProviderResolver;
use App\Support\DatabaseSchema;
use App\Support\ProductPayType;
use App\ValueObjects\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 服务续费计价、周期过滤与状态/到期时间推算动作。
 *
 * 职责边界：
 * - 定价计算：统一处理锁价快照（含试用转正锁价）与商品基准定价，叠加代理组/客户组折扣；
 * - 金额精度：通过 `App\ValueObjects\Money`（整数分）完成原价/折后价/成本底线格式化及 50% 迁移优惠底线校验，
 *   消除浮点边界误差，同时保持对外返回字符串格式与既有 API 口径 100% 一致；
 * - 上游失败边界：当驱动实现 `ProvidesRenewableCycleFiltering` 且上游周期探测失败或返回 null 时，
 *   向上游标记 `upstream_cycles_unavailable = true`（fail-closed），阻止用户对未确认周期提前扣款。
 */
final class CalculateServiceRenewPricingAction
{
    public function __construct(
        private readonly ProviderResolver $providerResolver,
        private ?PluginBindingResolver $bindingResolver = null,
        private ?AgentDiscountService $agentDiscountService = null,
    ) {}

    /**
     * 判断服务是否为不可续费类型（免费或一次性商品）。
     */
    public function isNonRenewableService(Service $service, ?Product $effectiveProduct): bool
    {
        $normalizedCycle = BillingCycle::normalize((string) $service->billing_cycle);
        if (in_array($normalizedCycle, [BillingCycle::FREE, BillingCycle::ONE_TIME], true)) {
            return true;
        }

        return $effectiveProduct instanceof Product
            && in_array($effectiveProduct->payType(), [ProductPayType::FREE, ProductPayType::ONETIME], true);
    }

    /**
     * 判断锁价快照中是否至少存在一个有效正价周期（base_amount > 0 或 manual_amount > 0）。
     *
     * @param  array<string, mixed>  $lockedPricing
     */
    public function hasValidLockedPricingCycle(array $lockedPricing): bool
    {
        foreach (BillingCycle::EXTENDED_LABELS as $cycle => $_label) {
            $entry = $lockedPricing[$cycle] ?? null;
            if (! is_array($entry)) {
                continue;
            }

            $baseAmount = $this->parseMoneyOrZero($entry['base_amount'] ?? null);
            $manualAmount = $this->parseMoneyOrZero($entry['manual_amount'] ?? null);
            if ($baseAmount->isPositive() || $manualAmount->isPositive()) {
                return true;
            }
        }

        return false;
    }

    /**
     * 构建服务续费周期配置（含代理/客户折扣、成本底线、上游可续周期收敛与迁移保底标记）。
     *
     * @return array{
     *     cycles: list<array<string, mixed>>,
     *     default_cycle: string,
     *     supports_upstream: bool,
     *     upstream_cycles_unavailable: bool,
     *     legacy_payment_floor: bool,
     *     host_id: int
     * }
     */
    public function buildRenewConfig(
        User $user,
        Service $service,
        ?Product $effectiveProduct,
        int $hostId,
        bool $supportsUpstream,
    ): array {
        if ($this->isNonRenewableService($service, $effectiveProduct)) {
            return [
                'cycles' => [],
                'default_cycle' => '',
                'supports_upstream' => false,
                'upstream_cycles_unavailable' => false,
                'legacy_payment_floor' => false,
                'host_id' => $hostId,
            ];
        }

        $cycles = [];
        $defaultCycle = trim((string) $service->billing_cycle);
        // 试用单开通时已把「基础价 + 配置项加价」写入 locked_pricing；
        // 若仍把裸商品定价作为 fallback 传给 getRenewPricingCycle，会被 Service::resolveRenewPricingConfig 覆盖回裸基础价。
        // 仅当 locked_pricing 至少存在一个正价周期时才视作有效锁价，避免空/全失效快照屏蔽商品定价。
        $lockedPricing = is_array($service->locked_pricing) ? $service->locked_pricing : null;
        $hasTrialLockedPricing = (string) $service->billing_cycle === BillingCycle::ON_TRIAL
            && $lockedPricing !== null
            && $this->hasValidLockedPricingCycle($lockedPricing);

        $rawProductPricing = $effectiveProduct instanceof Product ? $effectiveProduct->getAttribute('pricing') : null;
        $localPricing = $hasTrialLockedPricing
            ? []
            : Service::extractSupportedRenewPricing(is_array($rawProductPricing) ? $rawProductPricing : []);
        $supportedCycles = array_intersect_key(
            BillingCycle::EXTENDED_LABELS,
            $service->resolveRenewPricingConfig($localPricing),
        );

        foreach ($supportedCycles as $cycle => $label) {
            $cycleConfig = $service->getRenewPricingCycle($cycle, $localPricing);
            if (! is_array($cycleConfig) || empty($cycleConfig['enabled'])) {
                continue;
            }

            $localAmountMoney = $this->parseMoneyOrZero($cycleConfig['effective_amount'] ?? null);
            if (! $localAmountMoney->isPositive()) {
                continue;
            }

            $localAmount = (float) $localAmountMoney->toYuanString();
            $agentPricing = $effectiveProduct instanceof Product
                ? $this->agentDiscountService()->apply($effectiveProduct, $user, $localAmount)
                : [
                    'original_amount' => $localAmount,
                    'discounted_amount' => $localAmount,
                    'discount_amount' => 0.0,
                    'discount_kind' => '',
                    'agent_group_id' => null,
                    'agent_group_name' => null,
                    'customer_group_id' => null,
                    'customer_group_name' => null,
                    'product_discount_group_id' => null,
                    'discount_rate' => 100.0,
                    'cost_rate' => 0.0,
                    'cost_amount' => 0.0,
                ];

            $originalMoney = $this->parseMoneyOrZero($agentPricing['original_amount'] ?? $localAmount);
            $discountedMoney = $this->parseMoneyOrZero($agentPricing['discounted_amount'] ?? $localAmount);
            $discountMoney = $this->parseMoneyOrZero($agentPricing['discount_amount'] ?? 0);
            $costMoney = $this->parseMoneyOrZero($agentPricing['cost_amount'] ?? 0);

            $cycles[] = [
                'billing_cycle' => $cycle,
                'billing_cycle_label' => $label,
                'original_amount' => $originalMoney->toYuanString(),
                'amount' => $discountedMoney->toYuanString(),
                'discount_kind' => (string) ($agentPricing['discount_kind'] ?? ''),
                'agent_group_id' => $agentPricing['agent_group_id'] ?? null,
                'agent_group_name' => $agentPricing['agent_group_name'] ?? null,
                'customer_group_id' => $agentPricing['customer_group_id'] ?? null,
                'customer_group_name' => $agentPricing['customer_group_name'] ?? null,
                'product_discount_group_id' => $agentPricing['product_discount_group_id'] ?? null,
                'agent_discount_rate' => $agentPricing['discount_rate'] ?? 100.0,
                'agent_discount_amount' => $discountMoney->toYuanString(),
                'cost_rate' => $agentPricing['cost_rate'] ?? 0.0,
                'cost_amount' => $costMoney->toYuanString(),
                'upstream_amount' => '',
            ];
        }

        usort(
            $cycles,
            static fn (array $left, array $right): int => BillingCycle::sortRank((string) $left['billing_cycle']) <=> BillingCycle::sortRank((string) $right['billing_cycle'])
        );

        $filteredCycles = $this->filterCyclesByUpstreamRenewable($service, $effectiveProduct, $supportsUpstream, $hostId, $cycles);
        $cycles = $filteredCycles ?? [];

        if (! collect($cycles)->contains(static fn (array $item): bool => (string) ($item['billing_cycle'] ?? '') === $defaultCycle)) {
            $defaultCycle = (string) ($cycles[0]['billing_cycle'] ?? '');
        }

        return [
            'cycles' => $cycles,
            'default_cycle' => $defaultCycle,
            'supports_upstream' => $supportsUpstream,
            'upstream_cycles_unavailable' => $filteredCycles === null,
            'legacy_payment_floor' => DatabaseSchema::hasTable('mofang_migration_evidence')
                && DB::table('mofang_migration_evidence')
                    ->where('source_table', 'shd_host')
                    ->where('source_id', $service->id)
                    ->where('legacy_user_id', $user->id)
                    ->exists(),
            'host_id' => $hostId,
        ];
    }

    /**
     * 提取服务当前周期预估续费金额（使用 Money 整数分，保证非负）。
     *
     * @param  array{cycles: list<array<string, mixed>>}  $renewConfig
     */
    public function estimateCurrentCyclePrice(array $renewConfig, string $currentBillingCycle): Money
    {
        $currentCycle = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $currentBillingCycle)
            ?? collect($renewConfig['cycles'])->first();

        $amount = is_array($currentCycle)
            ? $this->parseMoneyOrZero($currentCycle['amount'] ?? null)
            : Money::zero();

        return $amount->isNegative() ? Money::zero() : $amount;
    }

    /**
     * 整数分判定实付金额是否达到基准金额的 50% 下限（2 * payableCents >= baseCents）。
     */
    public function paysAtLeastHalf(Money $baseAmount, Money $payableAmount): bool
    {
        return ($payableAmount->cents() * 2) >= $baseAmount->cents();
    }

    /**
     * 校验优惠后金额是否同时满足成本底线与迁移历史服务的 50% 实付底线。
     */
    public function isCouponPayableAllowed(
        Money $baseAmount,
        Money $finalAmount,
        Money $costAmount,
        bool $legacyPaymentFloor,
    ): bool {
        if ($finalAmount->lessThan($costAmount)) {
            return false;
        }

        if ($legacyPaymentFloor && ! $this->paysAtLeastHalf($baseAmount, $finalAmount)) {
            return false;
        }

        return true;
    }

    /**
     * 迁移历史服务续费 50% 优惠底线强拦截。
     *
     * @param  array<string, mixed>  $renewConfig
     */
    public function assertLegacyPromoPayable(array $renewConfig, float|string|Money $baseAmount, float|string|Money $payableAmount): void
    {
        if (empty($renewConfig['legacy_payment_floor'])) {
            return;
        }

        $baseMoney = $baseAmount instanceof Money ? $baseAmount : $this->parseMoneyOrZero($baseAmount);
        $payableMoney = $payableAmount instanceof Money ? $payableAmount : $this->parseMoneyOrZero($payableAmount);

        throw_if(
            ! $this->paysAtLeastHalf($baseMoney, $payableMoney),
            new BusinessException('支付金额低于原续费金额的50%，已自动拦截')
        );
    }

    /**
     * 推算续费成功后的服务强类型状态：
     * - 活跃/到期恢复为 Active；
     * - 暂停仅在非管理员暂停且暂停原因为到期欠费（expired）时恢复为 Active，其余保持 Suspended；
     * - 待开通（Pending）与已取消（Cancelled）严禁借续费翻转为 Active。
     */
    public function resolveRenewedStatus(
        int|ServiceStatusEnum $status,
        ?string $suspendedReason = null,
        ?string $suspendedOrigin = null,
    ): ServiceStatusEnum {
        $resolved = $status instanceof ServiceStatusEnum
            ? $status
            : ServiceStatusEnum::tryFrom($status);

        if ($resolved === null) {
            throw new \InvalidArgumentException('未知的服务状态值：'.(string) $status);
        }

        return match ($resolved) {
            ServiceStatusEnum::Active,
            ServiceStatusEnum::Expired => ServiceStatusEnum::Active,
            ServiceStatusEnum::Suspended => $this->canRestoreSuspendedOnRenew($suspendedReason, $suspendedOrigin)
                ? ServiceStatusEnum::Active
                : ServiceStatusEnum::Suspended,
            ServiceStatusEnum::Pending => ServiceStatusEnum::Pending,
            ServiceStatusEnum::Cancelled => ServiceStatusEnum::Cancelled,
        };
    }

    /**
     * 判定暂停态实例是否允许通过续费自动恢复：
     * 必须非管理员手动暂停且暂停原因为到期欠费（Service::SUSPENDED_REASON_EXPIRED）。
     */
    public function canRestoreSuspendedOnRenew(?string $suspendedReason, ?string $suspendedOrigin): bool
    {
        if (strtolower(trim((string) $suspendedOrigin)) === 'admin') {
            return false;
        }

        return trim((string) $suspendedReason) === Service::SUSPENDED_REASON_EXPIRED;
    }

    /**
     * 解析续费后的服务到期时间；优先采用上游返回的 `nextduedate`。
     *
     * @param  array<string, mixed>  $hostDetail
     */
    public function resolveRenewedExpiry(Service $service, string $billingCycle, array $hostDetail = []): Carbon
    {
        $upstreamDue = $this->resolveUpstreamDueDate($hostDetail['nextduedate'] ?? null);
        if ($upstreamDue instanceof Carbon) {
            return $upstreamDue;
        }

        $base = $service->expires_at instanceof Carbon && $service->expires_at->isFuture()
            ? $service->expires_at->copy()
            : now();

        return BillingCycle::advance($base, $billingCycle) ?? $base;
    }

    /**
     * 兼容上游到期字段的两种格式：秒级时间戳或 Y-m-d / Y-m-d H:i:s 日期字符串。
     */
    public function resolveUpstreamDueDate(mixed $nextDueDate): ?Carbon
    {
        if ($nextDueDate === null || $nextDueDate === '') {
            return null;
        }

        if (is_numeric($nextDueDate)) {
            $timestamp = (int) $nextDueDate;

            return $timestamp > 0
                ? Carbon::createFromTimestamp($timestamp, (string) config('app.timezone', 'UTC'))
                : null;
        }

        try {
            return Carbon::parse(trim((string) $nextDueDate));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 将任意合法金额标量解析为不可变 `Money` 值对象（无效或空值按零元处理）。
     */
    public function parseMoneyOrZero(mixed $value): Money
    {
        return Money::parseOrZero($value, allowRounding: true);
    }

    /**
     * 有上游续费能力时，把本地可选周期收敛到上游认可的可续周期（/host/renewpage 口径）。
     *
     * 上游失败边界：支持周期探测的驱动若返回 null 或抛出异常，一律返回 null 触发 fail-closed，
     * 避免对上游不支持的周期先扣本地款项。
     *
     * @param  list<array<string, mixed>>  $cycles
     * @return list<array<string, mixed>>|null
     */
    private function filterCyclesByUpstreamRenewable(
        Service $service,
        ?Product $effectiveProduct,
        bool $supportsUpstream,
        int $hostId,
        array $cycles,
    ): ?array {
        if (! $supportsUpstream || $hostId <= 0 || $cycles === []) {
            return $cycles;
        }

        $supplier = $this->supplierWithRuntimeCredentials(
            $this->pluginBindingResolver()->supplierForService($service)
                ?? ($effectiveProduct instanceof Product
                    ? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct)
                    : null),
        );
        if (! $supplier instanceof Supplier) {
            return null;
        }

        try {
            $renewal = $this->resolveRenewalCapability($service, $effectiveProduct);
        } catch (\Throwable) {
            return null;
        }

        if (! $renewal instanceof ProvidesRenewableCycleFiltering) {
            return $cycles;
        }

        try {
            $upstreamCycles = $renewal->renewableCycles($supplier, $hostId);
        } catch (\Throwable $exception) {
            Log::warning('[服务续费] 无法读取上游可续周期', [
                'service_id' => (int) $service->id,
                'host_id' => $hostId,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($upstreamCycles === null) {
            return null;
        }

        $filtered = array_values(array_filter(
            $cycles,
            static fn (array $item): bool => in_array((string) ($item['billing_cycle'] ?? ''), $upstreamCycles, true),
        ));
        if ($filtered === []) {
            Log::warning('[服务续费] 上游可续周期与本地定价周期无交集', [
                'service_id' => (int) $service->id,
                'host_id' => $hostId,
                'upstream_cycles' => $upstreamCycles,
                'local_cycles' => array_column($cycles, 'billing_cycle'),
            ]);
        }

        return $filtered;
    }

    private function resolveRenewalCapability(Service $service, ?Product $product = null): object
    {
        if ($product instanceof Product) {
            $resolved = $this->providerResolver->resolveForProduct($product);
            if ($resolved->supports(ProvidesRenewal::class)) {
                return $resolved->require(ProvidesRenewal::class, '当前服务未接入可续费的供应商接口');
            }
        }

        return $this->providerResolver
            ->resolveForService($service)
            ->require(ProvidesRenewal::class, '当前服务未接入可续费的供应商接口');
    }

    private function supplierWithRuntimeCredentials(?Supplier $supplier): ?Supplier
    {
        return $supplier instanceof Supplier
            ? $this->pluginBindingResolver()->supplierWithRuntimeCredentials($supplier)
            : null;
    }

    private function pluginBindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= new PluginBindingResolver;
    }

    private function agentDiscountService(): AgentDiscountService
    {
        return $this->agentDiscountService ??= new AgentDiscountService;
    }
}
