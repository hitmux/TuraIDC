<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Exceptions\RefundHoldException;
use App\Jobs\PushServiceToZjmfDownstreamJob;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Automation\ServiceLifecycleAutomationService;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Services\Finance\AgentDiscountService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\CouponService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Finance\ServiceRefundHoldService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\Provisioning\Actions\CalculateServiceRenewPricingAction;
use App\Services\Provisioning\Actions\PreviewServiceRenewAction;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesCheckpointedInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesContextualRenewalRecovery;
use App\Services\Upstream\Contracts\ProvidesDirectInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\ProvidesRenewalQuote;
use App\Services\Upstream\Contracts\ProvidesRenewalRecovery;
use App\Services\Upstream\ProviderResolver;
use App\Services\ZjmfUpstream\ZjmfDownstreamPushService;
use App\Support\ManualServiceStatusOverride;
use App\Support\OrderInvoiceNoGenerator;
use App\Support\SensitiveDataSanitizer;
use App\Support\UpstreamInstanceId;
use App\ValueObjects\Money;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ServiceRenewService
{
    private const EXPIRED_SUSPENDED_AT_KEY = 'expired_suspended_at';

    private const UPSTREAM_RENEW_UNAVAILABLE = '上游续费暂不可用，请联系管理员';

    private const RENEW_FULFILLMENT_STATUS_KEY = 'renew_fulfillment_status';

    private const RENEW_FULFILLMENT_PROCESSING = 'processing';

    private const RENEW_FULFILLMENT_SUCCEEDED = 'succeeded';

    private const RENEW_FULFILLMENT_FAILED = 'failed';

    private const RENEW_ATTEMPT_ACTION = 'renew';

    /** 续费完成时允许覆盖到锁内最新 provision_data 的字段白名单。 */
    private const RENEW_PROVISION_DATA_KEYS = [
        'last_renewed_at',
        'last_renew_billing_cycle',
        'last_renew_invoice_id',
        'last_renew_invoice_no',
        'last_renew_order_id',
        'last_renew_order_no',
        'last_renew_source',
        'renew_error',
        self::RENEW_FULFILLMENT_STATUS_KEY,
        'renew_invoice_id',
        'renew_invoice_no',
        'upstream_invoice_id',
        'upstream_status',
    ];

    private ?ServiceUpstreamBindingWriter $serviceBindingWriter = null;

    private ?CalculateServiceRenewPricingAction $calculateRenewPricingAction = null;

    private ?PreviewServiceRenewAction $previewRenewAction = null;

    public function __construct(
        private InvoiceService $invoiceService,
        private ProviderResolver $providerResolver,
        private CouponService $couponService,
        private OperationLogService $operationLogService,
        private SettingService $settingService,
        private NotificationService $notificationService,
        private ?PluginBindingResolver $bindingResolver = null,
        private ?AgentDiscountService $agentDiscountService = null,
        private ?ServiceSuspensionService $suspensionService = null,
    ) {}

    /**
     * 计算指定服务当前计费周期的预估续费金额（与 previewForUser 的 renew_price 同口径，
     * 供充值页汇总等批量场景复用，避免重复查库与优惠券查询）。
     */
    public function estimateCurrentCycleRenewPrice(User $user, Service $service): float
    {
        $service = $this->healServiceProductMapping($service);
        $renewConfig = $this->buildRenewConfig($user, $service);

        return (float) $this->calculateRenewPricingAction()
            ->estimateCurrentCyclePrice($renewConfig, (string) $service->billing_cycle)
            ->toYuanString();
    }

    public function previewForUser(User $user, int $serviceId, ?string $selectedBillingCycle = null, int $userCouponId = 0): array
    {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);
        $renewConfig = $this->buildRenewConfig($user, $service);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;

        return $this->previewRenewAction()->execute(
            $user,
            $service,
            $effectiveProduct instanceof Product ? $effectiveProduct : null,
            $renewConfig,
            $selectedBillingCycle,
            $userCouponId,
        );
    }

    /**
     * @param  bool  $rejectBlockingPaidInvoice  手动续费路径为 true：命中「已支付但履约未完成」账单时拒绝复用并抛异常，
     *                                           避免把用户送去已支付账单的支付页得到「无需支付」死胡同；自动路径保持复用防双扣。
     */
    public function createRenewInvoiceForUser(User $user, int $serviceId, string $billingCycle, int $userCouponId = 0, array $context = [], bool $rejectBlockingPaidInvoice = false): Invoice
    {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);

        // 状态机守卫：已取消、待开通、管理员暂停或非到期暂停的服务不可续费。
        $this->assertServiceStatusAllowsRenew($service);

        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $effectiveProductModel = $effectiveProduct instanceof Product ? $effectiveProduct : null;
        throw_if($this->isNonRenewableService($service, $effectiveProductModel), new BusinessException('免费或一次性商品不支持续费'));

        $renewConfig = $this->buildRenewConfig($user, $service);
        throw_if($renewConfig['upstream_cycles_unavailable'], new BusinessException('暂时无法确认上游续费周期，请稍后重试', 50300, 503));
        $cycle = trim($billingCycle);
        $cycleOption = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $cycle);

        throw_if($renewConfig['upstream_blocked'] ?? false, new BusinessException(self::UPSTREAM_RENEW_UNAVAILABLE));
        throw_if(! is_array($cycleOption), new BusinessException('当前服务不支持所选续费周期'));
        throw_if(! $effectiveProduct instanceof Product, new BusinessException('服务关联商品不存在，无法创建续费账单'));

        $amount = round((float) ($cycleOption['amount'] ?? 0), 2);
        throw_if($amount <= 0, new BusinessException('当前续费周期金额无效'));

        $blockingPaidInvoice = $this->findBlockingPaidRenewInvoice($user, $service, $cycle);
        if ($blockingPaidInvoice instanceof Invoice) {
            if ($rejectBlockingPaidInvoice) {
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
                    'category' => 'renew',
                    'summary' => '拒绝重复创建续费账单（已支付处理中）',
                    'billing_cycle' => $cycle,
                    'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                    'amount' => number_format((float) $blockingPaidInvoice->amount, 2, '.', ''),
                    'invoice_id' => (int) $blockingPaidInvoice->id,
                    'invoice_no' => (string) $blockingPaidInvoice->invoice_no,
                    'reused_invoice' => false,
                    'paid_unfulfilled' => true,
                    'blocked_paid_invoice' => true,
                ], $context);

                throw new BusinessException('该周期已有一笔正在处理的续费（已支付），请勿重复支付，稍后可在服务控制台查看处理结果');
            }

            $blockingPaidInvoice->loadMissing(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']);
            $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
                'category' => 'renew',
                'summary' => '获取已支付待处理续费账单',
                'billing_cycle' => $cycle,
                'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                'amount' => number_format((float) $blockingPaidInvoice->amount, 2, '.', ''),
                'invoice_id' => (int) $blockingPaidInvoice->id,
                'invoice_no' => (string) $blockingPaidInvoice->invoice_no,
                'reused_invoice' => true,
                'paid_unfulfilled' => true,
            ], $context);

            return $blockingPaidInvoice;
        }

        // 同一续费窗口内已履约（含自动续费先扣款）时拦截再建单，避免同周期双扣。
        $this->assertNoFulfilledRenewForCycle($service, $cycle);

        $openInvoices = Invoice::query()
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->orderByDesc('id')
            ->get();

        /** @var Invoice|null $existingInvoice */
        $existingInvoice = $openInvoices->first(fn (Invoice $candidate): bool => (string) $candidate->billing_cycle === $cycle);

        /** @var list<Invoice> $invoicesToCancel */
        $invoicesToCancel = [];

        if ($existingInvoice instanceof Invoice) {
            $existingAmount = round((float) $existingInvoice->amount + (float) ($existingInvoice->discount ?? 0), 2);
            $existingDiscount = round((float) ($existingInvoice->discount ?? 0), 2);
            $expectedCouponPayload = $this->couponService->previewOwnedCoupon(
                $userCouponId > 0 ? $userCouponId : null,
                (int) $user->id,
                $effectiveProduct,
                $cycle,
                $amount,
                OrderType::RENEW,
                (int) $existingInvoice->id
            );
            $expectedDiscount = round((float) ($expectedCouponPayload['discount_amount'] ?? 0), 2);
            $expectedPayable = CheckoutService::payableAmount($amount, $expectedDiscount, (float) ($cycleOption['cost_amount'] ?? 0));
            $this->assertLegacyPromoPayable($renewConfig, $amount, $expectedPayable);

            if ($existingAmount === $amount && $existingDiscount === $expectedDiscount
                && (int) $existingInvoice->user_coupon_id === $userCouponId
                && (int) $existingInvoice->product_id === (int) $effectiveProduct->id) {
                $staleOtherInvoices = $openInvoices
                    ->filter(fn (Invoice $candidate): bool => (int) $candidate->id !== (int) $existingInvoice->id)
                    ->values()
                    ->all();
                foreach ($staleOtherInvoices as $staleInvoice) {
                    $this->cancelReplacedInvoice($staleInvoice, array_merge($context, [
                        'actor_type' => 'system',
                        'actor_user_id' => (int) $user->id,
                        'actor_name' => (string) ($user->display_name ?? $user->nickname ?? $user->email ?? ''),
                        'reason' => 'renew_invoice_replaced',
                    ]));
                }

                $existingInvoice->loadMissing(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']);
                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
                    'category' => 'renew',
                    'summary' => '获取待支付续费账单',
                    'billing_cycle' => $cycle,
                    'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                    'amount' => number_format(max($amount - $expectedDiscount, 0), 2, '.', ''),
                    'invoice_id' => (int) $existingInvoice->id,
                    'invoice_no' => (string) $existingInvoice->invoice_no,
                    'reused_invoice' => true,
                ], $context);

                return $existingInvoice;
            }

            // 参数不一致的未付账单（含同实例其他周期的未付单）：必须在持服务行锁事务外取消，避免阻塞锁并释放预占优惠券。
            $invoicesToCancel = $openInvoices->values()->all();
        } elseif ($openInvoices->isNotEmpty()) {
            // 跨周期切换：先取消旧周期未付续费账单，释放其预占优惠券并避免同实例并存多周期未付单。
            $invoicesToCancel = $openInvoices->values()->all();
        }

        $sourceProvisionData = $this->serviceProvisionData($service);
        $invoice = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($invoicesToCancel !== []) {
                foreach ($invoicesToCancel as $candidateToCancel) {
                    $this->cancelReplacedInvoice($candidateToCancel, array_merge($context, [
                        'actor_type' => 'system',
                        'actor_user_id' => (int) $user->id,
                        'actor_name' => (string) ($user->display_name ?? $user->nickname ?? $user->email ?? ''),
                        'reason' => 'renew_invoice_replaced',
                    ]));
                }
                $invoicesToCancel = [];
            }

            $txResult = DB::transaction(function () use ($user, $service, $cycle, $amount, $renewConfig, $cycleOption, $effectiveProduct, $userCouponId, $context, $sourceProvisionData): array {
                // 锁服务行串行化并发续费建单：把「复用检查」与「建单」收敛到同一事务/锁内，
                // 杜绝检查-新建窗口内的 TOCTOU 双账单（手动续费/支付回调/履约重试路径无缓存锁保护）。
                $lockedService = Service::query()->lockForUpdate()->findOrFail($service->id);
                $this->assertRenewStillAvailable($user, $lockedService, $cycle);

                // 锁内重查可复用未付账单：并发请求在服务行锁释放后能看到前一请求已创建的账单并复用。
                $concurrentOpenInvoices = Invoice::query()
                    ->where('user_id', $user->id)
                    ->where('service_id', $service->id)
                    ->where('type', OrderType::RENEW)
                    ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
                    ->orderByDesc('id')
                    ->get();

                /** @var Invoice|null $concurrentInvoice */
                $concurrentInvoice = $concurrentOpenInvoices->first(fn (Invoice $candidate): bool => (string) $candidate->billing_cycle === $cycle);

                if ($concurrentInvoice instanceof Invoice) {
                    $existingAmount = round((float) $concurrentInvoice->amount + (float) ($concurrentInvoice->discount ?? 0), 2);
                    $existingDiscount = round((float) ($concurrentInvoice->discount ?? 0), 2);
                    $expectedDiscount = round((float) ($this->couponService->previewOwnedCoupon(
                        $userCouponId > 0 ? $userCouponId : null,
                        (int) $user->id,
                        $effectiveProduct,
                        $cycle,
                        $amount,
                        OrderType::RENEW,
                        (int) $concurrentInvoice->id
                    )['discount_amount'] ?? 0), 2);
                    $expectedPayable = CheckoutService::payableAmount($amount, $expectedDiscount, (float) ($cycleOption['cost_amount'] ?? 0));
                    $this->assertLegacyPromoPayable($renewConfig, $amount, $expectedPayable);

                    if ($existingAmount === $amount && $existingDiscount === $expectedDiscount
                        && (int) $concurrentInvoice->user_coupon_id === $userCouponId
                        && (int) $concurrentInvoice->product_id === (int) $effectiveProduct->id) {
                        $extraInvoices = $concurrentOpenInvoices
                            ->filter(fn (Invoice $candidate): bool => (int) $candidate->id !== (int) $concurrentInvoice->id)
                            ->values()
                            ->all();
                        if ($extraInvoices !== []) {
                            return [
                                'invoice' => null,
                                'cancel' => $extraInvoices,
                            ];
                        }

                        return [
                            'invoice' => $concurrentInvoice->load(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']),
                            'cancel' => [],
                        ];
                    }

                    // 释放 Service 行锁后在事务外取消冲突未付账单，消除持行锁等待 Redis 锁及锁序反转隐患。
                    return [
                        'invoice' => null,
                        'cancel' => $concurrentOpenInvoices->values()->all(),
                    ];
                }

                if ($concurrentOpenInvoices->isNotEmpty()) {
                    return [
                        'invoice' => null,
                        'cancel' => $concurrentOpenInvoices->values()->all(),
                    ];
                }

                $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($effectiveProduct);
                $productSpecDisplay = $displayPayload['product_spec_display'];
                $couponPayload = $this->couponService->reserveOwnedCouponForInvoice(
                    $userCouponId > 0 ? $userCouponId : null,
                    (int) $user->id,
                    $effectiveProduct,
                    $cycle,
                    $amount,
                    'renew'
                );
                $discountAmount = round((float) ($couponPayload['discount_amount'] ?? 0), 2);
                $payableAmount = CheckoutService::payableAmount($amount, $discountAmount, (float) ($cycleOption['cost_amount'] ?? 0));
                $this->assertLegacyPromoPayable($renewConfig, $amount, $payableAmount);

                $created = Invoice::create([
                    'invoice_no' => Invoice::generateInvoiceNo(),
                    'user_id' => $user->id,
                    'product_id' => $effectiveProduct->id,
                    'product_spec_snapshot' => $productSpecDisplay,
                    'product_type_snapshot' => (string) $effectiveProduct->product_type,
                    'service_id' => $service->id,
                    'type' => OrderType::RENEW,
                    'amount' => $payableAmount,
                    'discount' => $discountAmount,
                    'paid_amount' => 0,
                    'coupon_id' => $couponPayload['coupon_id'] ?? null,
                    'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                    'coupon_code' => $couponPayload['code'] ?? null,
                    'billing_cycle' => $cycle,
                    'config_snapshot' => array_filter([
                        'renew_service_id' => (int) $service->id,
                        'renew_service_name' => (string) $service->name,
                        'source_type' => (string) (($sourceProvisionData['source_type'] ?? '') ?: 'manual'),
                        'created_by' => (string) ($context['source'] ?? $context['operator'] ?? ''),
                        'auto_renew' => ! empty($context['auto_renew']) ? 1 : null,
                        'auto_renew_trace_id' => ! empty($context['auto_renew']) ? (string) ($context['trace_id'] ?? '') : null,
                        'upstream_host_id' => $renewConfig['host_id'],
                        'supports_upstream' => $renewConfig['supports_upstream'],
                        'local_renew_amount' => number_format($amount, 2, '.', ''),
                        'legacy_renew_promo_base' => $renewConfig['legacy_payment_floor'] ? number_format($amount, 2, '.', '') : null,
                        'original_renew_amount' => (string) ($cycleOption['original_amount'] ?? number_format($amount, 2, '.', '')),
                        'agent_group_id' => $cycleOption['agent_group_id'] ?? null,
                        'agent_group_name' => $cycleOption['agent_group_name'] ?? null,
                        'customer_group_id' => $cycleOption['customer_group_id'] ?? null,
                        'customer_group_name' => $cycleOption['customer_group_name'] ?? null,
                        'discount_kind' => $cycleOption['discount_kind'] ?? null,
                        'product_discount_group_id' => $cycleOption['product_discount_group_id'] ?? null,
                        'agent_discount_rate' => $cycleOption['agent_discount_rate'] ?? 100,
                        'agent_discount_amount' => (string) ($cycleOption['agent_discount_amount'] ?? '0.00'),
                        'cost_rate' => $cycleOption['cost_rate'] ?? 0,
                        'cost_amount' => (string) ($cycleOption['cost_amount'] ?? '0.00'),
                        'upstream_amount' => (string) ($cycleOption['upstream_amount'] ?? ''),
                        'discount_amount' => number_format($discountAmount, 2, '.', ''),
                    ], fn ($value) => ! in_array($value, ['', null], true)),
                    'coupon_snapshot' => $couponPayload,
                    'status' => InvoiceStatus::UNPAID,
                    'due_date' => now()->addDays(7),
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                ]);

                $this->invoiceService->syncProjection($created);

                // 创建 shadow Order：续费需要同时产生订单，包含机器配置信息
                $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $created->invoice_no)
                    ?? Order::generateOrderNo();

                $order = Order::query()->create([
                    'order_no' => $orderNo,
                    'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
                    'user_id' => $user->id,
                    'product_id' => $effectiveProduct->id,
                    'product_spec_snapshot' => $productSpecDisplay,
                    'product_type_snapshot' => (string) $effectiveProduct->product_type,
                    'service_id' => $service->id,
                    'type' => OrderType::RENEW,
                    'coupon_id' => $couponPayload['coupon_id'] ?? null,
                    'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                    'coupon_code' => $couponPayload['code'] ?? null,
                    'amount' => $payableAmount,
                    'discount' => $discountAmount,
                    'paid_amount' => 0,
                    'billing_cycle' => $cycle,
                    'quantity' => 1,
                    'config_snapshot' => $created->config_snapshot,
                    'config_pricing_snapshot' => $created->config_pricing_snapshot,
                    'coupon_snapshot' => $couponPayload,
                    'status' => OrderStatus::PENDING,
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                ]);

                // 双向绑定
                $created->forceFill(['order_id' => $order->id])->save();

                return [
                    'invoice' => $created->load(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service']),
                    'cancel' => [],
                ];
            });

            if ($txResult['cancel'] !== []) {
                $invoicesToCancel = $txResult['cancel'];

                continue;
            }

            $invoice = $txResult['invoice'];
            break;
        }

        if (! $invoice instanceof Invoice) {
            throw new BusinessException('续费账单更新过于频繁，请稍后重试');
        }
        $discountAmount = round((float) ($invoice->discount ?? 0), 2);
        $payableAmount = round((float) $invoice->amount, 2);

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.invoice.create', [
            'category' => 'renew',
            'summary' => '创建续费账单',
            'billing_cycle' => $cycle,
            'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
            'amount' => number_format($payableAmount, 2, '.', ''),
            'discount' => number_format($discountAmount, 2, '.', ''),
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) $invoice->invoice_no,
            'reused_invoice' => false,
        ], $context);

        return $invoice;
    }

    public function createRenewOrderForUser(
        User $user,
        int $serviceId,
        string $billingCycle,
        int $userCouponId = 0,
        array $context = [],
        bool $requireBalanceForNewOrder = false,
    ): Order {
        // Auto-renew must fail closed for accounts disabled since the scheduler
        // loaded its candidate. Keep the preference intact so re-enabling can retry.
        $currentUser = User::query()->find((int) $user->id);
        throw_if(! $currentUser || (int) $currentUser->status !== 1, new BusinessException('账号已停用，无法续费'));
        $user = $currentUser;
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);

        // 状态机守卫（与 createRenewInvoiceForUser 同口径）：已取消、待开通、管理员暂停或非到期暂停不可续费。
        $this->assertServiceStatusAllowsRenew($service);

        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $effectiveProductModel = $effectiveProduct instanceof Product ? $effectiveProduct : null;
        throw_if($this->isNonRenewableService($service, $effectiveProductModel), new BusinessException('免费或一次性商品不支持续费'));

        $renewConfig = $this->buildRenewConfig($user, $service);
        throw_if($renewConfig['upstream_cycles_unavailable'], new BusinessException('暂时无法确认上游续费周期，请稍后重试', 50300, 503));
        $cycle = trim($billingCycle);
        $cycleOption = collect($renewConfig['cycles'])->firstWhere('billing_cycle', $cycle);

        throw_if($renewConfig['upstream_blocked'] ?? false, new BusinessException(self::UPSTREAM_RENEW_UNAVAILABLE));
        throw_if(! is_array($cycleOption), new BusinessException('当前服务不支持所选续费周期'));
        throw_if(! $effectiveProduct instanceof Product, new BusinessException('服务关联商品不存在，无法创建续费订单'));

        $amount = round((float) ($cycleOption['amount'] ?? 0), 2);
        throw_if($amount <= 0, new BusinessException('当前续费周期金额无效'));

        // 复用已支付未履约续费账单：用户已付过钱，直接返回既有订单，防止自动续费重复建单扣款
        $blockingPaidInvoice = $this->findBlockingPaidRenewInvoice($user, $service, $cycle);
        if ($blockingPaidInvoice instanceof Invoice && $blockingPaidInvoice->order instanceof Order) {
            $reusedOrder = $blockingPaidInvoice->order->loadMissing([
                'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                'invoice.service',
            ]);

            $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.order.create', [
                'category' => 'renew',
                'summary' => '获取已支付待处理续费订单',
                'billing_cycle' => $cycle,
                'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                'amount' => number_format((float) $blockingPaidInvoice->amount, 2, '.', ''),
                'order_id' => (int) $reusedOrder->id,
                'order_no' => (string) $reusedOrder->order_no,
                'invoice_id' => (int) $blockingPaidInvoice->id,
                'invoice_no' => (string) $blockingPaidInvoice->invoice_no,
                'reused_order' => true,
                'paid_unfulfilled' => true,
            ], $context);

            return $reusedOrder;
        }

        // 同一续费窗口内已履约（含自动续费先扣款）时拦截再建单，避免同周期双扣。
        $this->assertNoFulfilledRenewForCycle($service, $cycle);

        // 复用未付续费订单：金额、优惠与商品一致时直接支付既有订单，避免每次调度堆叠未付账单；
        // 跨周期切换或参数不一致时先取消旧未付单以释放预占优惠券。
        $openInvoices = Invoice::query()
            ->with('order')
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->orderByDesc('id')
            ->get();

        /** @var Invoice|null $existingInvoice */
        $existingInvoice = $openInvoices->first(
            fn (Invoice $candidate): bool => (string) $candidate->billing_cycle === $cycle && $candidate->order instanceof Order
        );
        $existingOrder = $existingInvoice?->order;

        /** @var list<Invoice> $invoicesToCancel */
        $invoicesToCancel = [];

        if ($existingInvoice instanceof Invoice && $existingOrder instanceof Order) {
            $existingAmount = round((float) $existingOrder->amount + (float) ($existingOrder->discount ?? 0), 2);
            $existingDiscount = round((float) ($existingOrder->discount ?? 0), 2);
            $expectedCouponPayload = $this->couponService->previewOwnedCoupon(
                $userCouponId > 0 ? $userCouponId : null,
                (int) $user->id,
                $effectiveProduct,
                $cycle,
                $amount,
                OrderType::RENEW,
                (int) $existingInvoice->id
            );
            $expectedDiscount = round((float) ($expectedCouponPayload['discount_amount'] ?? 0), 2);
            $expectedPayable = CheckoutService::payableAmount(
                $amount,
                $expectedDiscount,
                (float) ($cycleOption['cost_amount'] ?? 0)
            );
            $this->assertLegacyPromoPayable($renewConfig, $amount, min((float) $existingOrder->amount, $expectedPayable));

            if ($existingAmount === $amount && $existingDiscount === $expectedDiscount
                && (int) $existingOrder->user_coupon_id === $userCouponId
                && (int) $existingOrder->product_id === (int) $effectiveProduct->id) {
                $staleOtherInvoices = $openInvoices
                    ->filter(fn (Invoice $candidate): bool => (int) $candidate->id !== (int) $existingInvoice->id)
                    ->values()
                    ->all();
                foreach ($staleOtherInvoices as $staleInvoice) {
                    $this->cancelReplacedInvoice($staleInvoice, array_merge($context, [
                        'actor_type' => 'system',
                        'actor_user_id' => (int) $user->id,
                        'actor_name' => (string) ($user->display_name ?? $user->nickname ?? $user->email ?? ''),
                        'reason' => 'renew_order_replaced',
                    ]));
                }

                $reusedOrder = $existingOrder->loadMissing([
                    'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                    'invoice.service',
                ]);
                $reusedInvoice = $reusedOrder->invoice;

                $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.order.create', [
                    'category' => 'renew',
                    'summary' => '获取待支付续费订单',
                    'billing_cycle' => $cycle,
                    'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
                    'amount' => number_format(max($amount - $expectedDiscount, 0), 2, '.', ''),
                    'order_id' => (int) $reusedOrder->id,
                    'order_no' => (string) $reusedOrder->order_no,
                    'invoice_id' => (int) ($reusedInvoice->id ?? 0),
                    'invoice_no' => (string) ($reusedInvoice->invoice_no ?? ''),
                    'reused_order' => true,
                ], $context);

                return $reusedOrder;
            }

            $invoicesToCancel = $openInvoices->values()->all();
        } elseif ($openInvoices->isNotEmpty()) {
            $invoicesToCancel = $openInvoices->values()->all();
        }

        $sourceProvisionData = $this->serviceProvisionData($service);
        $order = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($invoicesToCancel !== []) {
                foreach ($invoicesToCancel as $candidateToCancel) {
                    $this->cancelReplacedInvoice($candidateToCancel, array_merge($context, [
                        'actor_type' => 'system',
                        'actor_user_id' => (int) $user->id,
                        'actor_name' => (string) ($user->display_name ?? $user->nickname ?? $user->email ?? ''),
                        'reason' => 'renew_order_replaced',
                    ]));
                }
                $invoicesToCancel = [];
            }

            $txResult = DB::transaction(function () use ($user, $service, $cycle, $amount, $renewConfig, $cycleOption, $effectiveProduct, $userCouponId, $context, $sourceProvisionData, $requireBalanceForNewOrder): array {
                // 锁服务行串行化并发续费建单：把「复用检查」与「建单」收敛到同一事务/锁内，
                // 杜绝检查-新建窗口内的 TOCTOU 双订单（手动续费/支付回调/履约重试路径无缓存锁保护）。
                $lockedService = Service::query()->lockForUpdate()->findOrFail($service->id);
                $this->assertRenewStillAvailable($user, $lockedService, $cycle);

                // 锁内重查可复用未付订单：并发请求在服务行锁释放后能看到前一请求已创建的订单并复用。
                $concurrentOpenInvoices = Invoice::query()
                    ->with('order')
                    ->where('user_id', $user->id)
                    ->where('service_id', $service->id)
                    ->where('type', OrderType::RENEW)
                    ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
                    ->orderByDesc('id')
                    ->get();

                /** @var Invoice|null $concurrentInvoice */
                $concurrentInvoice = $concurrentOpenInvoices->first(
                    fn (Invoice $candidate): bool => (string) $candidate->billing_cycle === $cycle && $candidate->order instanceof Order
                );
                $concurrentOrder = $concurrentInvoice?->order;

                if ($concurrentInvoice instanceof Invoice && $concurrentOrder instanceof Order) {
                    $existingAmount = round((float) $concurrentOrder->amount + (float) ($concurrentOrder->discount ?? 0), 2);
                    $existingDiscount = round((float) ($concurrentOrder->discount ?? 0), 2);
                    $expectedDiscount = round((float) ($this->couponService->previewOwnedCoupon(
                        $userCouponId > 0 ? $userCouponId : null,
                        (int) $user->id,
                        $effectiveProduct,
                        $cycle,
                        $amount,
                        OrderType::RENEW,
                        (int) $concurrentInvoice->id
                    )['discount_amount'] ?? 0), 2);
                    $expectedPayable = CheckoutService::payableAmount(
                        $amount,
                        $expectedDiscount,
                        (float) ($cycleOption['cost_amount'] ?? 0)
                    );
                    $this->assertLegacyPromoPayable($renewConfig, $amount, min((float) $concurrentOrder->amount, $expectedPayable));

                    if ($existingAmount === $amount && $existingDiscount === $expectedDiscount
                        && (int) $concurrentOrder->user_coupon_id === $userCouponId
                        && (int) $concurrentOrder->product_id === (int) $effectiveProduct->id) {
                        $extraInvoices = $concurrentOpenInvoices
                            ->filter(fn (Invoice $candidate): bool => (int) $candidate->id !== (int) $concurrentInvoice->id)
                            ->values()
                            ->all();
                        if ($extraInvoices !== []) {
                            return [
                                'order' => null,
                                'cancel' => $extraInvoices,
                            ];
                        }

                        return [
                            'order' => $concurrentOrder->loadMissing([
                                'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                                'invoice.service',
                            ]),
                            'cancel' => [],
                        ];
                    }

                    // 释放 Service 行锁后在事务外取消冲突账单，消除持行锁阻塞 CheckoutService::cancel 的锁嵌套风险。
                    return [
                        'order' => null,
                        'cancel' => $concurrentOpenInvoices->values()->all(),
                    ];
                }

                if ($concurrentOpenInvoices->isNotEmpty()) {
                    return [
                        'order' => null,
                        'cancel' => $concurrentOpenInvoices->values()->all(),
                    ];
                }

                $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
                throw_if((int) $lockedUser->status !== 1, new BusinessException('账号已停用，无法续费'));
                // 全额余额检查只用于新建自动续费单；已有账单按扣款事务读到的剩余应付额结算。
                throw_if($requireBalanceForNewOrder && (float) $lockedUser->balance < $amount, new InsufficientBalanceException);
                $user = $lockedUser;

                $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($effectiveProduct);
                $productSpecDisplay = $displayPayload['product_spec_display'];
                $couponPayload = $this->couponService->reserveOwnedCouponForOrder(
                    $userCouponId > 0 ? $userCouponId : null,
                    (int) $user->id,
                    $effectiveProduct,
                    $cycle,
                    $amount,
                    OrderType::RENEW
                );
                $discountAmount = round((float) ($couponPayload['discount_amount'] ?? 0), 2);
                // 订单金额存「券后应付额」，与新购（CheckoutService）及另一条续费入口保持同一口径。
                // 支付回调的 assertBusinessPaymentComposition 直接比对 order.amount 与 invoice.amount，
                // 这里若存毛额，带券续费在回调时必然抛「订单与账单金额不一致」并整笔回滚。
                $payableAmount = CheckoutService::payableAmount($amount, $discountAmount, (float) ($cycleOption['cost_amount'] ?? 0));
                $this->assertLegacyPromoPayable($renewConfig, $amount, $payableAmount);

                $createdOrder = Order::query()->create([
                    'order_no' => Order::generateOrderNo(),
                    'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
                    'user_id' => (int) $user->id,
                    'product_id' => (int) $effectiveProduct->id,
                    'product_spec_snapshot' => $productSpecDisplay,
                    'product_type_snapshot' => (string) $effectiveProduct->product_type,
                    'service_id' => (int) $service->id,
                    'type' => OrderType::RENEW,
                    'coupon_id' => $couponPayload['coupon_id'] ?? null,
                    'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                    'coupon_code' => $couponPayload['code'] ?? null,
                    'amount' => $payableAmount,
                    'discount' => $discountAmount,
                    'paid_amount' => 0,
                    'billing_cycle' => $cycle,
                    'quantity' => 1,
                    'config_snapshot' => array_filter([
                        'renew_service_id' => (int) $service->id,
                        'renew_service_name' => (string) $service->name,
                        'source_type' => (string) (($sourceProvisionData['source_type'] ?? '') ?: 'manual'),
                        'created_by' => (string) ($context['source'] ?? $context['operator'] ?? ''),
                        'auto_renew' => ! empty($context['auto_renew']) ? 1 : null,
                        'auto_renew_trace_id' => ! empty($context['auto_renew']) ? (string) ($context['trace_id'] ?? '') : null,
                        'upstream_host_id' => $renewConfig['host_id'],
                        'supports_upstream' => $renewConfig['supports_upstream'],
                        'local_renew_amount' => number_format($amount, 2, '.', ''),
                        'legacy_renew_promo_base' => $renewConfig['legacy_payment_floor'] ? number_format($amount, 2, '.', '') : null,
                        'original_renew_amount' => (string) ($cycleOption['original_amount'] ?? number_format($amount, 2, '.', '')),
                        'agent_group_id' => $cycleOption['agent_group_id'] ?? null,
                        'agent_group_name' => $cycleOption['agent_group_name'] ?? null,
                        'customer_group_id' => $cycleOption['customer_group_id'] ?? null,
                        'customer_group_name' => $cycleOption['customer_group_name'] ?? null,
                        'discount_kind' => $cycleOption['discount_kind'] ?? null,
                        'product_discount_group_id' => $cycleOption['product_discount_group_id'] ?? null,
                        'agent_discount_rate' => $cycleOption['agent_discount_rate'] ?? 100,
                        'agent_discount_amount' => (string) ($cycleOption['agent_discount_amount'] ?? '0.00'),
                        'cost_rate' => $cycleOption['cost_rate'] ?? 0,
                        'cost_amount' => (string) ($cycleOption['cost_amount'] ?? '0.00'),
                        'upstream_amount' => (string) ($cycleOption['upstream_amount'] ?? ''),
                        'discount_amount' => number_format($discountAmount, 2, '.', ''),
                    ], fn ($value) => ! in_array($value, ['', null], true)),
                    'coupon_snapshot' => $couponPayload,
                    'status' => OrderStatus::PENDING,
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                ]);

                // order.amount 已是券后应付额，显式传入避免 createFromOrder 再减一次券。
                $invoice = $this->invoiceService->createFromOrder($createdOrder, $payableAmount);
                throw_if(
                    ! empty($context['auto_renew']) && round((float) ($invoice->amount ?? 0), 2) <= 0,
                    new BusinessException('自动续费金额异常，已拦截本次续费')
                );

                return [
                    'order' => $createdOrder->setRelation('invoice', $invoice)->load([
                        'invoice.product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires',
                        'invoice.service',
                    ]),
                    'cancel' => [],
                ];
            });

            if ($txResult['cancel'] !== []) {
                $invoicesToCancel = $txResult['cancel'];

                continue;
            }

            $order = $txResult['order'];
            break;
        }

        if (! $order instanceof Order) {
            throw new BusinessException('续费订单更新过于频繁，请稍后重试');
        }

        $invoice = $order->invoice;
        $discountAmount = round((float) ($invoice->discount ?? $order->discount ?? 0), 2);
        // 订单金额即应付价，兜底直取；不再按旧「目录价 − 折扣」语义二次扣减折扣
        $payableAmount = round((float) ($invoice->amount ?? $order->amount), 2);

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.order.create', [
            'category' => 'renew',
            'summary' => '创建续费订单',
            'billing_cycle' => $cycle,
            'billing_cycle_label' => $this->resolveBillingCycleLabel($cycle),
            'amount' => number_format($payableAmount, 2, '.', ''),
            'discount' => number_format($discountAmount, 2, '.', ''),
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'invoice_id' => (int) ($invoice instanceof Invoice ? $invoice->id : 0),
            'invoice_no' => (string) ($invoice instanceof Invoice ? $invoice->invoice_no : ''),
            'reused_order' => false,
        ], $context);

        return $order;
    }

    private function cancelReplacedInvoice(Invoice $invoice, array $context): void
    {
        try {
            app(CheckoutService::class)->cancel($invoice, $context);
        } catch (BusinessException $exception) {
            $current = Invoice::query()->findOrFail($invoice->id);
            if (in_array((int) $current->status, [InvoiceStatus::CANCELLED, InvoiceStatus::REFUNDED], true)) {
                return;
            }

            if ((int) $current->status === InvoiceStatus::PAID) {
                throw new BusinessException('已有续费账单完成支付，请刷新实例状态后重试');
            }

            throw $exception;
        }
    }

    /**
     * 查询已支付但尚未履约完成的续费订单，供自动续费在扣款前复用，避免重复建单重复扣款。
     */
    public function findPaidUnfulfilledRenewOrder(User $user, Service $service, string $billingCycle): ?Order
    {
        $blockingPaidInvoice = $this->findBlockingPaidRenewInvoice($user, $service, trim($billingCycle));

        if ($blockingPaidInvoice instanceof Invoice && $blockingPaidInvoice->order instanceof Order) {
            return $blockingPaidInvoice->order->loadMissing(['invoice', 'invoice.service']);
        }

        return null;
    }

    public function updateAutoRenewForUser(User $user, int $serviceId, int $autoRenew, array $context = []): array
    {
        $service = $this->findUserService($user, $serviceId);
        $service = $this->healServiceProductMapping($service);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $effectiveProductModel = $effectiveProduct instanceof Product ? $effectiveProduct : null;
        $enabled = $autoRenew === 1 ? 1 : 0;

        // 免费或一次性商品仅允许关闭（兼容历史脏数据），禁止开启自动续费。
        throw_if(
            $enabled === 1 && $this->isNonRenewableService($service, $effectiveProductModel),
            new BusinessException('免费或一次性商品不支持自动续费')
        );

        $provisionData = $this->serviceProvisionData($service);
        $provisionData['initiative_renew'] = $enabled;

        $service->forceFill([
            'auto_renew' => $enabled,
            'provision_data' => $provisionData,
        ])->save();
        $this->serviceBindingWriter()->syncServiceState($service, $effectiveProductModel, $provisionData);

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.renew.auto_update', [
            'category' => 'renew',
            'summary' => $enabled === 1 ? '开启自动续费' : '关闭自动续费',
            'auto_renew' => $enabled,
            'auto_renew_label' => $enabled === 1 ? '已开启' : '已关闭',
            'host_id' => $this->resolveUpstreamHostId($service),
        ], $context);

        return [
            'service_id' => (int) $service->id,
            'auto_renew' => $enabled,
        ];
    }

    public function processPaidRenewOrder(Order $order): ?Service
    {
        $order->loadMissing(['invoice', 'service.product.supplier', 'product.supplier']);

        if ($order->invoice instanceof Invoice) {
            return $this->processPaidRenewInvoice($order->invoice);
        }

        return null;
    }

    /**
     * 基于账单处理已支付续费（无订单场景的过渡桥接）
     */
    public function processPaidRenewInvoice(Invoice $invoice): ?Service
    {
        try {
            return Cache::lock("lock:renew:invoice:{$invoice->id}", 300)
                ->block(3, fn () => $this->processPaidRenewInvoiceLocked($invoice));
        } catch (LockTimeoutException) {
            Log::info('[服务续费·账单] 同一账单正在处理，跳过本次重复履约', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
            ]);

            return $invoice->fresh(['service.product.supplier'])?->service;
        }
    }

    private function processPaidRenewInvoiceLocked(Invoice $invoice): ?Service
    {
        $invoice = $invoice->fresh();
        if (! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID || $invoice->requiresPaymentReconciliation()) {
            return null;
        }

        $invoice->loadMissing(['service.product.supplier', 'order.service.product.supplier', 'order.product.supplier']);

        $serviceId = (int) ($invoice->service_id ?? 0);
        if ($serviceId <= 0 && $invoice->order?->service) {
            $serviceId = (int) $invoice->order->service->id;
        }

        if ($serviceId <= 0) {
            Log::warning('[服务续费] 账单无关联服务，无法续费', ['invoice_id' => $invoice->id]);

            return null;
        }

        try {
            return Cache::lock("lock:renew:service:{$serviceId}", 300)
                ->block(10, fn () => $this->processPaidRenewInvoiceWithServiceLock($invoice, $serviceId));
        } catch (LockTimeoutException) {
            Log::info('[服务续费·账单] 同一服务正在续费处理中，跳过本次并发履约', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'service_id' => $serviceId,
            ]);

            $freshService = $invoice->fresh(['service.product.supplier'])?->service;

            return $freshService instanceof Service ? $freshService : null;
        }
    }

    private function processPaidRenewInvoiceWithServiceLock(Invoice $invoice, int $serviceId): ?Service
    {
        $invoice = $invoice->fresh(['service.product.supplier', 'order.service.product.supplier', 'order.product.supplier']) ?? $invoice;
        $service = Service::with(['product.supplier'])->find($serviceId);
        if (! $service instanceof Service) {
            return null;
        }

        // 先判断当前账单是否已经履约完成，必须在「是否存在更新账单」检查之前拦截：
        // 否则在用户后续再次续费后重放/重试旧账单时，会把早已履约成功的旧账单误判为 superseded 并自动退款。
        if ($this->isRenewInvoiceFulfilled($invoice, $service)) {
            return $service->fresh(['product.supplier']) ?? $service;
        }

        if ((int) $invoice->status !== InvoiceStatus::PAID) {
            return $service->fresh(['product.supplier']) ?? $service;
        }

        $this->assertNoRefundHoldForRenewInvoice($invoice);

        if ($this->hasDirectRenewCheckpoint($invoice) && $this->resolveDirectRenewalTarget($service) === null) {
            $message = '上游续费结果待核实：实例绑定或直扣续费能力异常，已停止本地续费';
            $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_FAILED, [
                'renew_error' => $message,
            ]);
            Log::warning('[服务续费·账单] 直扣续费检查点存在但无法继续核实，禁止本地履约', [
                'invoice_id' => (int) $invoice->id,
                'service_id' => (int) $service->id,
                'message' => $message,
            ]);

            return $service->fresh(['product.supplier']) ?? $service;
        }

        $attemptSnapshot = $this->renewAttemptForInvoice($service, $invoice);
        $directRenewal = $this->providerResolver->resolveForService($service)->supports(ProvidesDirectInvoiceRenewal::class);
        $newerPaidInvoice = $directRenewal ? null : $this->findNewerPaidRenewInvoice($invoice, $service);
        if ($newerPaidInvoice instanceof Invoice) {
            Log::warning('[服务续费·账单] 已有较新的已支付续费账单，跳过旧账单处理', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'service_id' => (int) $service->id,
                'superseded_by_invoice_id' => (int) $newerPaidInvoice->id,
                'superseded_by_invoice_no' => (string) ($newerPaidInvoice->invoice_no ?? ''),
            ]);

            // 已提交或可能提交的续费须先对账，避免在上游已经扣款的情况下自动退款。
            if ($attemptSnapshot === [] && $this->resolveInvoiceUpstreamRenewId($service, $invoice) <= 0) {
                $this->autoRefundSupersededRenewInvoice($invoice);
            }

            return $service->fresh(['product.supplier']) ?? $service;
        }

        $service = $this->healServiceProductMapping($service);
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $billingCycle = (string) ($invoice->billing_cycle ?? $service->billing_cycle);

        // 尝试上游续费
        if ($this->supportsUpstreamRenew($service, $effectiveProduct)) {
            $boundSupplier = $this->pluginBindingResolver()->supplierForService($service)
                ?? ($effectiveProduct instanceof Product
                    ? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct)
                    : null);
            $supplier = $this->supplierWithRuntimeCredentials($boundSupplier);
            $hostId = $this->resolveUpstreamHostId($service);

            if ($supplier instanceof Supplier && $hostId !== null) {
                if (! $this->matchesRenewAttempt($attemptSnapshot, $supplier, $hostId, $billingCycle)) {
                    Log::warning('[服务续费·恢复] 原尝试与当前供应商、实例或周期不一致', ['invoice_id' => (int) $invoice->id]);

                    return $service;
                }
                // 上游账单号归属本续费单时一律走恢复路径：本地履约记账一旦被覆盖，
                // 只看 renew_invoice_id 会漏判「上游已收单」，重复提交上游续费会二次扣供应商余额。
                $hasCurrentUpstreamRenewInvoice = $this->resolveInvoiceUpstreamRenewId($service, $invoice) > 0;

                try {
                    if ($hasCurrentUpstreamRenewInvoice) {
                        throw new BusinessException('检测到当前续费账单已创建上游账单，正在恢复支付状态');
                    }

                    $renewal = $directRenewal
                        ? $this->providerResolver->resolveForService($service)->require(ProvidesDirectInvoiceRenewal::class)
                        : $this->resolveRenewalCapability($service, $effectiveProduct);
                    if ($renewal instanceof ProvidesDirectInvoiceRenewal) {
                        return $this->processDirectRenewal($renewal, $supplier, $service, $invoice, (string) $hostId, $billingCycle);
                    }
                    throw_if(! is_int($hostId), new BusinessException(self::UPSTREAM_RENEW_UNAVAILABLE));
                    $this->assertNoStaleRenewInflight($service, $invoice, $billingCycle);
                    $expectedAmount = null;
                    if ($renewal instanceof ProvidesRenewalQuote) {
                        try {
                            $expectedAmount = $renewal->renewalQuotes($supplier, $hostId)[$billingCycle] ?? null;
                        } catch (\Throwable $quoteException) {
                            // 报价拿不到或格式异常时不得继续采购，统一按未确认处理并落审计。
                            Log::warning('[服务续费] 上游续费报价失败，已停止采购', [
                                'invoice_id' => (int) $invoice->id,
                                'service_id' => (int) $service->id,
                                'host_id' => $hostId,
                                'billing_cycle' => $billingCycle,
                                'message' => $quoteException->getMessage(),
                                'exception' => $quoteException::class,
                            ]);
                            $expectedAmount = null;
                        }
                        $limits = $this->renewalCostLimits($service, $effectiveProduct instanceof Product ? $effectiveProduct : null);
                        $original = $invoice->config_snapshot['original_renew_amount']
                            ?? Money::parseOrZero($invoice->amount)->add(Money::parseOrZero($invoice->discount))->toYuanString();
                        if (! $this->withinRenewalLimit($limits, $billingCycle, $original, $expectedAmount)) {
                            $this->blockUpstreamRenewalPurchase($invoice, $expectedAmount === null
                                ? '上游续费周期或金额未确认' : '上游续费报价异常或超过采购上限', [
                                    'billing_cycle' => $billingCycle,
                                    'quote_amount' => $expectedAmount,
                                    'limit_amount' => $limits === null ? $original : ($limits[$billingCycle] ?? null),
                                ]);
                        }
                    }

                    $previousExpiresRaw = trim((string) ($service->expires_at ?? ''));
                    $previousExpiresAt = $previousExpiresRaw !== ''
                        ? Carbon::parse($previousExpiresRaw)->format('Y-m-d H:i:s')
                        : null;
                    $attempt = [
                        'invoice_id' => (int) $invoice->id,
                        'billing_cycle' => $billingCycle,
                        'supplier_id' => (int) $supplier->id,
                        'upstream_host_id' => $hostId,
                        'previous_expires_at' => $previousExpiresAt,
                        'status' => 'pending_submit',
                        'upstream_invoice_id' => 0,
                        'started_at' => now()->toDateTimeString(),
                    ];
                    $service = $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                        'upstream_invoice_id' => null,
                        'renew_recovery_context' => [],
                        'renew_inflight' => $attempt,
                        'last_renew_attempt_at' => $attempt['started_at'],
                        'renew_error' => null,
                    ]);
                    $checkpoint = function (int $upstreamId, array $recoveryContext) use (&$service, $invoice, $attempt): void {
                        $service = $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                            'upstream_invoice_id' => $upstreamId,
                            'renew_recovery_context' => $recoveryContext,
                            'renew_inflight' => array_replace($attempt, [
                                'status' => 'submitted',
                                'upstream_invoice_id' => $upstreamId,
                            ]),
                        ]);
                    };
                    $paymentCompleted = true;
                    $upstreamFundError = '';
                    // 走通用 renewHost+fund 链路的上游必须返回真实账单号，不允许无账单型结果
                    $renewCompletedWithoutInvoice = false;

                    if ($renewal instanceof ProvidesInvoiceRenewal) {
                        if ($renewal instanceof ProvidesCheckpointedInvoiceRenewal) {
                            $renewResult = $renewal->renewServiceInvoiceWithCheckpoint($supplier, $hostId, $billingCycle, $checkpoint);
                        } elseif ($renewal instanceof ProvidesRenewalQuote) {
                            $previousExpiry = $service->expires_at !== null
                                ? Carbon::parse($service->expires_at)->getTimestamp()
                                : null;
                            $renewResult = $renewal->renewServiceInvoice($supplier, $hostId, $billingCycle, $expectedAmount, (string) $invoice->invoice_no, $previousExpiry);
                        } else {
                            $renewResult = $renewal->renewServiceInvoice($supplier, $hostId, $billingCycle);
                        }
                        $upstreamInvoiceId = (int) ($renewResult['upstream_invoice_id'] ?? 0);
                        $hostDetail = is_array($renewResult['host_detail'] ?? null) ? $renewResult['host_detail'] : [];
                        $paymentCompleted = (bool) ($renewResult['payment_completed'] ?? true);
                        $upstreamFundError = trim((string) ($renewResult['fund_error'] ?? ''));
                        $renewRecoveryContext = is_array($renewResult['recovery_context'] ?? null)
                            ? $renewResult['recovery_context']
                            : [];
                        // 无账单型上游的续费动作即「恢复访问」，上游不产生账单号，
                        // 插件显式声明 renew_completed_without_invoice 表示上游续费已完成。
                        $renewCompletedWithoutInvoice = (bool) ($renewResult['renew_completed_without_invoice'] ?? false);

                        // 尽力对账：上游实扣金额与本地应收不一致时记 warning（不阻断续费）。
                        $this->reconcileRenewUpstreamAmount($invoice, $renewResult);

                        if (! $renewal instanceof ProvidesCheckpointedInvoiceRenewal) {
                            $checkpoint($upstreamInvoiceId, $renewRecoveryContext);
                        }
                    } else {
                        $jwt = $renewal->login($supplier);
                        $renewResponse = $renewal->renewHost($supplier, $hostId, $billingCycle);
                        $this->assertUpstreamSuccess($renewResponse, [200], '提交上游续费', $this->resolveProviderKeyForService($service, $effectiveProduct));
                        $renewPayload = $this->extractPayload($renewResponse);
                        $upstreamInvoiceId = (int) ($renewPayload['invoiceid'] ?? $renewResponse['invoiceid'] ?? 0);

                        throw_if($upstreamInvoiceId <= 0, new BusinessException('上游未返回续费账单 ID'));

                        $checkpoint($upstreamInvoiceId, []);

                        $fundResponse = $renewal->post($supplier, "/v1/invoices/{$upstreamInvoiceId}/fund", [], $jwt);
                        $this->assertUpstreamSuccess($fundResponse, [200, 1001], '使用供应商余额支付续费账单', $this->resolveProviderKeyForService($service, $effectiveProduct));

                        $hostDetail = [];
                        try {
                            $detailResponse = $renewal->get($supplier, "/v1/hosts/{$hostId}", $jwt);
                            $this->assertUpstreamSuccess($detailResponse, [200], '读取上游续费结果', $this->resolveProviderKeyForService($service, $effectiveProduct));
                            $detailPayload = $this->extractPayload($detailResponse);
                            $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                        } catch (\Throwable $detailException) {
                            Log::warning('[服务续费·账单] 上游已完成续费，但读取实例详情失败，已按本地结果回写', [
                                'invoice_id' => $invoice->id,
                                'invoice_no' => $invoice->invoice_no ?? '',
                                'service_id' => $service->id,
                                'host_id' => $hostId,
                                'upstream_invoice_id' => $upstreamInvoiceId,
                                'message' => $detailException->getMessage(),
                                'exception' => $detailException::class,
                            ]);
                        }
                    }

                    // 无账单型上游（renew_completed_without_invoice）上游续费已实际完成，
                    // 不再因 upstream_invoice_id=0 命中硬校验而把成功续费记为失败、中止同账单重试；
                    // 其余上游仍强制要求返回真实上游账单号。
                    throw_if(
                        $upstreamInvoiceId <= 0 && ! $renewCompletedWithoutInvoice,
                        new BusinessException('上游未返回续费账单 ID')
                    );

                    throw_if(
                        ! $paymentCompleted,
                        new BusinessException($upstreamFundError !== ''
                            ? $upstreamFundError
                            : '上游续费账单未支付完成，请检查供应商余额')
                    );

                    $nextExpiresAt = $this->resolveInvoiceRenewedExpiry($renewal, $invoice, $service, $billingCycle, $hostDetail);
                    $provisionData = $this->serviceProvisionData($service);
                    $provisionData['upstream_invoice_id'] = $upstreamInvoiceId;
                    $provisionData['upstream_status'] = (string) ($hostDetail['domainstatus'] ?? ($provisionData['upstream_status'] ?? ''));
                    $provisionData['initiative_renew'] = (int) $service->auto_renew;
                    $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                    $provisionData['last_renew_billing_cycle'] = $billingCycle;
                    $provisionData['last_renew_invoice_id'] = (int) $invoice->id;
                    $provisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                    $provisionData['last_renew_source'] = 'upstream';
                    $provisionData['renew_error'] = null;
                    $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                    $provisionData['renew_invoice_id'] = (int) $invoice->id;

                    return $this->finalizeRenewInvoiceSuccess($service, $invoice, $provisionData, $nextExpiresAt);
                } catch (\Throwable $exception) {
                    if ($exception instanceof RefundHoldException) {
                        throw $exception;
                    }

                    // 恢复：检查上游续费账单是否已生成或已支付（fund 后崩溃保护）
                    $currentService = $service->fresh(['product.supplier']) ?? $service;
                    $currentProvisionData = $this->serviceProvisionData($currentService);
                    $existingUpstreamInvoiceId = $this->resolveInvoiceUpstreamRenewId($currentService, $invoice);
                    $recoveryError = '';

                    if (
                        $existingUpstreamInvoiceId > 0
                        && is_int($hostId)
                    ) {
                        try {
                            $renewal = $this->resolveRenewalCapability($currentService, $effectiveProduct);

                            // 恢复路径分两级：带上下文的驱动可做更精确的上游对账；
                            // 只实现基础恢复的驱动退回 recoverRenewInvoice。
                            if ($renewal instanceof ProvidesContextualRenewalRecovery) {
                                $recovery = $renewal->recoverRenewInvoiceWithContext(
                                    $supplier,
                                    $hostId,
                                    $existingUpstreamInvoiceId,
                                    $this->renewRecoveryContext($currentService, $invoice),
                                );
                            } elseif ($renewal instanceof ProvidesRenewalRecovery) {
                                $recovery = $renewal->recoverRenewInvoice($supplier, $hostId, $existingUpstreamInvoiceId);
                            } else {
                                $recovery = null;
                            }

                            if ($recovery !== null) {
                                $recoveryErrorMessage = trim((string) ($recovery['fund_error'] ?? ''));
                                throw_if(
                                    ($recovery['payment_completed'] ?? true) !== true,
                                    new BusinessException($recoveryErrorMessage !== ''
                                        ? $recoveryErrorMessage
                                        : '上游续费账单仍未支付完成，请检查供应商余额')
                                );

                                $recoveryHostDetail = is_array($recovery['host_detail'] ?? null) ? $recovery['host_detail'] : [];
                                $recoveredExpiresAt = $this->resolveInvoiceRenewedExpiry($renewal, $invoice, $currentService, $billingCycle, $recoveryHostDetail);
                                $currentProvisionData['upstream_status'] = (string) ($recoveryHostDetail['domainstatus'] ?? '');
                                $currentProvisionData['renew_error'] = null;
                                $currentProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                                $currentProvisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                                $currentProvisionData['last_renew_billing_cycle'] = $billingCycle;
                                $currentProvisionData['last_renew_invoice_id'] = (int) $invoice->id;
                                $currentProvisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                                $currentProvisionData['last_renew_source'] = 'upstream';
                                $currentProvisionData['renew_invoice_id'] = (int) $invoice->id;

                                Log::info('[服务续费·恢复] 上游续费恢复成功，本地完成履约', [
                                    'invoice_id' => $invoice->id,
                                    'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                ]);

                                return $this->finalizeRenewInvoiceSuccess($currentService, $invoice, $currentProvisionData, $recoveredExpiresAt);
                            }

                            $recoveryJwt = $renewal->login($supplier);

                            // 查询上游账单状态：上游把支付状态放在 data.invoices.status，
                            // data.status / 顶层 status 是业务码（200/1001 这类数字），按它读
                            // 会让已付账单永远不被识别，恢复链路只能走失败兜底。这里按
                            // invoices.status → invoice.status → 顶层（非数字）的顺序取，
                            // 数字业务码一律不算支付状态，缺失时留空走失败兜底。
                            $invoiceResponse = $renewal->get($supplier, "/v1/invoices/{$existingUpstreamInvoiceId}", $recoveryJwt);
                            $invoicePayload = $this->extractPayload($invoiceResponse);
                            $upstreamStatus = '';
                            foreach ([
                                $invoicePayload['invoices']['status'] ?? null,
                                $invoicePayload['invoice']['status'] ?? null,
                                $invoicePayload['status'] ?? null,
                            ] as $statusCandidate) {
                                $statusCandidate = is_string($statusCandidate) ? trim($statusCandidate) : '';
                                if ($statusCandidate !== '' && ! is_numeric($statusCandidate)) {
                                    $upstreamStatus = $statusCandidate;
                                    break;
                                }
                            }
                            $normalizedUpstreamStatus = mb_strtolower($upstreamStatus);

                            if ($normalizedUpstreamStatus === 'paid') {
                                // 上游已支付→本地完成履约
                                $recoveryHostDetail = [];
                                try {
                                    $detailResponse = $renewal->get($supplier, "/v1/hosts/{$hostId}", $recoveryJwt);
                                    $detailPayload = $this->extractPayload($detailResponse);
                                    $recoveryHostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                                } catch (\Throwable $recoveryDetailException) {
                                    Log::warning('[服务续费·恢复] 上游已支付续费，读取实例详情失败', [
                                        'invoice_id' => $invoice->id,
                                        'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                        'host_id' => $hostId,
                                        'message' => $recoveryDetailException->getMessage(),
                                    ]);
                                }

                                $recoveredExpiresAt = $this->resolveRenewedExpiry($currentService, $billingCycle, $recoveryHostDetail);
                                $currentProvisionData['upstream_status'] = (string) ($recoveryHostDetail['domainstatus'] ?? '');
                                $currentProvisionData['renew_error'] = null;
                                $currentProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                                $currentProvisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                                $currentProvisionData['last_renew_billing_cycle'] = $billingCycle;
                                $currentProvisionData['last_renew_invoice_id'] = (int) $invoice->id;
                                $currentProvisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                                $currentProvisionData['last_renew_source'] = 'upstream';
                                $currentProvisionData['renew_invoice_id'] = (int) $invoice->id;

                                Log::info('[服务续费·恢复] 上游续费已支付，本地完成履约', [
                                    'invoice_id' => $invoice->id,
                                    'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                ]);

                                return $this->finalizeRenewInvoiceSuccess($currentService, $invoice, $currentProvisionData, $recoveredExpiresAt);
                            }

                            if ($normalizedUpstreamStatus === 'unpaid') {
                                // 上游账单未支付→重试余额支付
                                $fundResponse = $renewal->post($supplier, "/v1/invoices/{$existingUpstreamInvoiceId}/fund", [], $recoveryJwt);
                                $this->assertUpstreamSuccess($fundResponse, [200, 1001], '恢复：重试供应商余额支付续费账单', $this->resolveProviderKeyForService($currentService, $effectiveProduct));

                                $recoveryHostDetail = [];
                                try {
                                    $detailResponse = $renewal->get($supplier, "/v1/hosts/{$hostId}", $recoveryJwt);
                                    $detailPayload = $this->extractPayload($detailResponse);
                                    $recoveryHostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                                } catch (\Throwable $recoveryDetailException) {
                                    Log::warning('[服务续费·恢复] fund 重试成功，读取实例详情失败', [
                                        'invoice_id' => $invoice->id,
                                        'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                        'host_id' => $hostId,
                                        'message' => $recoveryDetailException->getMessage(),
                                    ]);
                                }

                                $recoveredExpiresAt = $this->resolveRenewedExpiry($currentService, $billingCycle, $recoveryHostDetail);
                                $currentProvisionData['upstream_status'] = (string) ($recoveryHostDetail['domainstatus'] ?? '');
                                $currentProvisionData['renew_error'] = null;
                                $currentProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
                                $currentProvisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
                                $currentProvisionData['last_renew_billing_cycle'] = $billingCycle;
                                $currentProvisionData['last_renew_invoice_id'] = (int) $invoice->id;
                                $currentProvisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
                                $currentProvisionData['last_renew_source'] = 'upstream';
                                $currentProvisionData['renew_invoice_id'] = (int) $invoice->id;

                                Log::info('[服务续费·恢复] 上游续费 fund 重试成功，本地完成履约', [
                                    'invoice_id' => $invoice->id,
                                    'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                ]);

                                return $this->finalizeRenewInvoiceSuccess($currentService, $invoice, $currentProvisionData, $recoveredExpiresAt);
                            }
                        } catch (\Throwable $recoveryException) {
                            $recoveryError = $recoveryException instanceof BusinessException
                                ? $recoveryException->getMessage()
                                : '上游续费恢复失败，请稍后重试';
                            Log::warning('[服务续费·恢复] 上游续费恢复尝试失败', [
                                'invoice_id' => $invoice->id,
                                'upstream_invoice_id' => $existingUpstreamInvoiceId,
                                'host_id' => $hostId,
                                'message' => $recoveryException->getMessage(),
                                'exception' => $recoveryException::class,
                            ]);
                        }
                    }

                    $message = $recoveryError !== ''
                        ? $recoveryError
                        : ($exception instanceof BusinessException
                            ? $exception->getMessage()
                            : '上游续费失败，请联系管理员处理');

                    if ($directRenewal) {
                        $this->syncInvoiceRenewFulfillmentSnapshot($invoice->fresh() ?? $invoice, self::RENEW_FULFILLMENT_FAILED, [
                            'renew_error' => $message,
                        ]);
                        Log::error('[服务续费·账单] 直扣续费未完成', [
                            'invoice_id' => $invoice->id, 'service_id' => $service->id, 'host_id' => $hostId, 'message' => $message,
                        ]);

                        return $currentService;
                    }

                    if ($exception instanceof ProvisionRetryNotAllowedException && ($renewal ?? null) instanceof ProvidesRenewalQuote) {
                        // 预检失败时保留原服务的账单归属，防止把上一笔已支付账单当成本次续费。
                        $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_FAILED, [
                            'renew_error' => $message,
                            'last_renew_attempt_at' => now()->toDateTimeString(),
                        ]);
                        throw $exception;
                    }

                    $failure = [
                        'renew_error' => $message,
                        'last_renew_attempt_at' => now()->format('Y-m-d H:i:s'),
                    ];
                    if ($existingUpstreamInvoiceId > 0) {
                        $failure['upstream_invoice_id'] = $existingUpstreamInvoiceId;
                    }
                    $service = $this->markRenewFulfillment($currentService, $invoice, self::RENEW_FULFILLMENT_FAILED, $failure);
                    $failureProvisionData = $this->serviceProvisionData($service);
                    $this->recordRenewInvoiceAttempt($service, $effectiveProduct, $invoice, $failureProvisionData, 'failed', $message, [
                        'upstream_host_id' => $hostId,
                        'upstream_invoice_id' => (int) ($failureProvisionData['upstream_invoice_id'] ?? 0) > 0
                            ? (int) $failureProvisionData['upstream_invoice_id']
                            : null,
                    ]);

                    Log::error('[服务续费·账单] 上游续费失败', [
                        'invoice_id' => $invoice->id,
                        'invoice_no' => $invoice->invoice_no ?? '',
                        'service_id' => $service->id,
                        'host_id' => $hostId,
                        'message' => $message,
                        'exception' => $exception::class,
                    ]);

                    return $service->fresh(['product.supplier']) ?? $service;
                }
            }
        }

        // 不支持上游续费或条件不满足时，走本地续费
        return $this->completeLocalRenewByInvoice($service, $invoice, $billingCycle);
    }

    /**
     * 无上游账单的直扣续费：按账单持久化提交检查点与上游确认的到期时间。
     *
     * 结果不明时不再重复扣费，也不虚构上游账单号；下一次续费会因检查点被阻断，
     * 退款守卫同样读取 direct_renew_checkpoint 拒绝未核实退款。
     */
    private function processDirectRenewal(
        ProvidesDirectInvoiceRenewal $renewal,
        Supplier $supplier,
        Service $service,
        Invoice $invoice,
        string $hostId,
        string $cycle
    ): Service {
        // 锁定同一实例的续费，即使出现两张不同的已付账单，也不在结果不明时再次扣费。
        return Cache::lock("lock:renew:direct:{$service->id}", 60)->block(5, function () use ($renewal, $supplier, $service, $invoice, $hostId, $cycle): Service {
            $service = $service->fresh() ?? $service;
            $invoice = $invoice->fresh() ?? $invoice;
            if ($this->isRenewInvoiceFulfilled($invoice, $service)) {
                return $service;
            }
            $this->assertNoRefundHoldForRenewInvoice($invoice);
            throw_if((int) $invoice->status !== InvoiceStatus::PAID
                || ! in_array((int) $service->status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true),
                new BusinessException('当前账单或实例状态不允许向上游续费'));
            $boundSupplier = $this->pluginBindingResolver()->supplierForService($service)
                ?? ($service->product instanceof Product ? $this->pluginBindingResolver()->supplierForProduct($service->product) : null);
            throw_if((string) $this->resolveUpstreamHostId($service) !== $hostId
                || (int) $boundSupplier?->id !== (int) $supplier->id,
                new BusinessException('实例上游绑定已变化，请核对续费账单后处理'));
            throw_if(! in_array($cycle, $renewal->directRenewalCycles(), true), new BusinessException('当前上游不支持此续费周期'));

            $inflight = $this->findDirectRenewalInFlight($service);
            throw_if($inflight !== null && (int) $inflight->id !== (int) $invoice->id,
                new BusinessException('已有上游续费结果待核实，已停止再次提交，请核对供应商扣费记录'));
            $checkpoint = (array) ($invoice->config_snapshot['direct_renew_checkpoint'] ?? []);
            $nextDueAt = null;
            if ($checkpoint !== []) {
                throw_if((int) ($checkpoint['invoice_id'] ?? 0) !== (int) $invoice->id
                    || ($checkpoint['host_id'] ?? '') !== $hostId
                    || (int) ($checkpoint['supplier_id'] ?? 0) !== (int) $supplier->id
                    || ! is_int($checkpoint['next_due_at'] ?? null),
                    new BusinessException('已有上游续费结果待核实，已停止再次提交，请核对供应商扣费记录'));
                $nextDueAt = $checkpoint['next_due_at'];
            }
            if ($nextDueAt === null) {
                throw_if((int) $invoice->product_id !== (int) $service->product_id,
                    new BusinessException('实例规格与续费账单不符，请先核对账单'));
                $renewal->validateRenewal($supplier, $service, $hostId, $cycle);
                $previousDueAt = $service->expires_at !== null
                    ? Carbon::parse($service->expires_at)->getTimestamp()
                    : 0;
                $checkpoint = ['invoice_id' => (int) $invoice->id, 'host_id' => $hostId, 'supplier_id' => (int) $supplier->id];
                // 在持 Invoice 行锁事务内原子核验付款状态、退款 hold 与未决原路退款，再落库直扣检查点。
                DB::transaction(function () use ($invoice, $checkpoint): void {
                    $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail((int) $invoice->id);
                    throw_if((int) $lockedInvoice->status !== InvoiceStatus::PAID || $lockedInvoice->requiresPaymentReconciliation(),
                        new RefundHoldException('续费账单状态已变化，暂不能向上游续费'));
                    $this->assertNoRefundHoldForRenewInvoice($lockedInvoice, lockForUpdate: true);
                    $this->syncInvoiceRenewFulfillmentSnapshot($lockedInvoice, self::RENEW_FULFILLMENT_PROCESSING, ['direct_renew_checkpoint' => $checkpoint, 'renew_error' => null]);
                    $invoice->setAttribute('config_snapshot', $lockedInvoice->config_snapshot);
                    $invoice->syncOriginalAttribute('config_snapshot');
                }, 3);
                $result = $renewal->renewInstance($supplier, $hostId, $cycle);
                $nextDueAt = $result['next_due_at'];
                throw_if($nextDueAt <= max($previousDueAt, now()->timestamp),
                    new BusinessException('上游未确认到期时间延长，请先核对扣费记录'));
                $checkpoint['next_due_at'] = $nextDueAt;
                $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_PROCESSING, ['direct_renew_checkpoint' => $checkpoint]);
            }

            $service = $service->fresh() ?? $service;
            $data = $this->serviceProvisionData($service);
            unset($data['upstream_invoice_id']);
            // 续费响应只证明到期时间，不推断虚拟机的电源状态。
            $data['upstream_status'] = '';
            $data['last_renewed_at'] = now()->toDateTimeString();
            $data['last_renew_billing_cycle'] = $cycle;
            $data['last_renew_invoice_id'] = (int) $invoice->id;
            $data['last_renew_invoice_no'] = (string) $invoice->invoice_no;
            $data['last_renew_source'] = 'upstream';
            $data['renew_error'] = null;

            return $this->finalizeRenewInvoiceSuccess($service, $invoice, $data, Carbon::createFromTimestamp($nextDueAt, config('app.timezone')));
        });
    }

    /**
     * 人工复核上游扣费与到期时间后推进已停住的直扣续费账单。
     *
     * 这是 direct_renew_checkpoint 的唯一人工清点入口：必须显式给出上游确认的
     * 新到期时间和核对说明，不能由本地按月价推算，也不会再次调用上游扣费。
     */
    public function confirmDirectRenewalManually(Invoice $invoice, int $nextDueAt, string $reason, ?int $operatorId = null): Service
    {
        $reason = trim($reason);
        throw_if($reason === '', new BusinessException('人工确认直扣续费必须填写上游核实说明'));

        return Cache::lock("lock:renew:direct:{$invoice->service_id}", 60)->block(5, function () use ($invoice, $nextDueAt, $reason, $operatorId): Service {
            $invoice = $invoice->fresh();
            throw_if(! $invoice instanceof Invoice || (int) $invoice->status !== InvoiceStatus::PAID,
                new BusinessException('当前账单状态不允许人工确认续费'));
            $service = Service::with(['product.supplier'])->find((int) $invoice->service_id);
            throw_if(! $service instanceof Service, new BusinessException('续费账单未关联服务'));
            if ($this->isRenewInvoiceFulfilled($invoice, $service)) {
                return $service->fresh(['product.supplier']) ?? $service;
            }

            $checkpoint = is_array($invoice->config_snapshot['direct_renew_checkpoint'] ?? null)
                ? (array) $invoice->config_snapshot['direct_renew_checkpoint']
                : [];
            throw_if($checkpoint === [], new BusinessException('该账单没有待核实的直扣续费检查点'));
            throw_if((int) ($checkpoint['invoice_id'] ?? 0) !== (int) $invoice->id,
                new BusinessException('直扣续费检查点与账单不一致，禁止人工清点'));
            $previousDueAt = $service->expires_at !== null
                ? Carbon::parse($service->expires_at)->getTimestamp()
                : 0;
            throw_if($nextDueAt <= max($previousDueAt, now()->timestamp),
                new BusinessException('人工确认的上游到期时间未晚于当前到期时间'));

            $checkpoint['next_due_at'] = $nextDueAt;
            $checkpoint['manual_confirmed_at'] = now()->toDateTimeString();
            $checkpoint['manual_confirmed_reason'] = $reason;
            $checkpoint['manual_confirmed_by'] = $operatorId;
            $this->syncInvoiceRenewFulfillmentSnapshot($invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                'direct_renew_checkpoint' => $checkpoint,
                'renew_error' => null,
            ]);

            $data = $this->serviceProvisionData($service);
            unset($data['upstream_invoice_id']);
            $data['upstream_status'] = '';
            $data['last_renewed_at'] = now()->toDateTimeString();
            $data['last_renew_billing_cycle'] = (string) $invoice->billing_cycle;
            $data['last_renew_invoice_id'] = (int) $invoice->id;
            $data['last_renew_invoice_no'] = (string) $invoice->invoice_no;
            $data['last_renew_source'] = 'upstream';
            $data['renew_error'] = null;

            Log::warning('[服务续费·人工确认] 管理员核实上游后清点直扣续费检查点', [
                'invoice_id' => (int) $invoice->id,
                'service_id' => (int) $service->id,
                'operator_id' => $operatorId,
                'reason' => $reason,
                'next_due_at' => $nextDueAt,
            ]);

            return $this->finalizeRenewInvoiceSuccess(
                $service,
                $invoice,
                $data,
                Carbon::createFromTimestamp($nextDueAt, config('app.timezone'))
            );
        });
    }

    private function hasDirectRenewCheckpoint(Invoice $invoice): bool
    {
        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $checkpoint = $snapshot['direct_renew_checkpoint'] ?? null;

        return is_array($checkpoint) && (int) ($checkpoint['invoice_id'] ?? 0) > 0;
    }

    /**
     * 仅在服务绑定、供应商和直扣续费能力都完整且实例标识为字符串时允许继续核实。
     *
     * @return array{0: string, 1: Supplier}|null
     */
    private function resolveDirectRenewalTarget(Service $service): ?array
    {
        $provider = $this->providerResolver->resolveForService($service);
        if (! $provider->supports(ProvidesDirectInvoiceRenewal::class)) {
            return null;
        }
        $bindings = $this->pluginBindingResolver();
        $boundHostId = $bindings->upstreamServiceIdForService($service);
        $supplierId = $bindings->supplierIdForService($service);
        if (! is_string($boundHostId) || trim($boundHostId) === '' || $supplierId === null) {
            return null;
        }
        $supplier = Supplier::query()->find($supplierId);
        if (! $supplier instanceof Supplier) {
            return null;
        }

        return [$boundHostId, $this->supplierWithRuntimeCredentials($supplier)];
    }

    private function findDirectRenewalInFlight(Service $service): ?Invoice
    {
        return Invoice::query()
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('status', InvoiceStatus::PAID)
            ->whereNotNull('config_snapshot->direct_renew_checkpoint->invoice_id')
            ->oldest('id')
            ->first();
    }

    private function completeLocalRenewByInvoice(Service $service, Invoice $invoice, string $billingCycle): Service
    {
        $provisionData = $this->serviceProvisionData($service);
        $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
        $provisionData['last_renew_billing_cycle'] = $billingCycle;
        $provisionData['last_renew_invoice_id'] = (int) $invoice->id;
        $provisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
        $provisionData['last_renew_source'] = 'local_invoice';
        $provisionData['renew_error'] = null;
        $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
        $provisionData['renew_invoice_id'] = (int) $invoice->id;

        return $this->finalizeRenewInvoiceSuccess($service, $invoice, $provisionData, null);
    }

    private function finalizeRenewInvoiceSuccess(Service $service, Invoice $invoice, array $provisionData, ?Carbon $nextExpiresAt): Service
    {
        // 写回服务金额的是本次续费基准原价，不是折后应付额：把折后价当原价，
        // 下一轮续费会在折后价上再打一次代理折扣（优惠仅作用于本次账单）。
        $renewBaseAmount = Service::resolveRenewBaseAmount(
            $invoice->amount,
            $invoice->discount ?? 0,
            [],
            is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : []
        );

        [$nextExpiresAt, $previousStatus, $persistedProvisionData, $shouldRestoreAccess, $allowUpstreamUnsuspend] = DB::transaction(function () use ($service, $invoice, $provisionData, $nextExpiresAt, $renewBaseAmount): array {
            // 锁内 fresh 行是唯一保存模型：保留并发写入的连接凭据、人工状态标记、
            // 自动续费开关和其它续费标记，只合并本次续费允许覆盖的字段。
            $current = Service::query()->lockForUpdate()->findOrFail((int) $service->id);
            $lockedInvoice = Invoice::query()->lockForUpdate()->with('order')->findOrFail((int) $invoice->id);
            if (($provisionData['last_renew_source'] ?? null) === 'local_invoice') {
                throw_if((int) $lockedInvoice->status !== InvoiceStatus::PAID || $lockedInvoice->requiresPaymentReconciliation(),
                    new RefundHoldException('续费账单状态已变化，暂不能完成本地续费'));
                $this->assertNoRefundHoldForRenewInvoice($lockedInvoice, lockForUpdate: true);
            }
            $previousStatus = (int) $current->status;
            $previousProvisionData = is_array($current->provision_data ?? null) ? $current->provision_data : [];
            $previousSuspendedOrigin = strtolower(trim((string) ($previousProvisionData['suspended_origin'] ?? '')));
            $previousSuspendedReason = trim((string) ($current->suspended_reason ?? ''));
            $canRestoreSuspended = $previousStatus === ServiceStatus::EXPIRED
                || ($previousStatus === ServiceStatus::SUSPENDED
                    && $this->calculateRenewPricingAction()->canRestoreSuspendedOnRenew($previousSuspendedReason, $previousSuspendedOrigin));

            $manualOverride = ManualServiceStatusOverride::forService($current);
            $resolvedStatus = ManualServiceStatusOverride::resolveStatus(
                $manualOverride,
                $this->resolveRenewedStatus($previousStatus, $previousSuspendedReason, $previousSuspendedOrigin)
            );

            // 本地续费按锁内最新到期时间顺延；上游续费仍以上游确认的到期结果为准。
            if (($provisionData['last_renew_source'] ?? null) === 'local_invoice') {
                $nextExpiresAt = $this->resolveRenewedExpiry(
                    $current,
                    (string) ($provisionData['last_renew_billing_cycle'] ?? $lockedInvoice->billing_cycle)
                );
            }

            $mergedProvisionData = $current->provision_data;
            $renewSource = (string) ($provisionData['last_renew_source'] ?? '');
            $allowedKeys = self::RENEW_PROVISION_DATA_KEYS;
            if ($renewSource !== 'upstream') {
                $allowedKeys = array_values(array_diff($allowedKeys, ['upstream_invoice_id', 'upstream_status']));
            }
            if ($renewSource !== 'local') {
                $allowedKeys = array_values(array_diff($allowedKeys, ['last_renew_order_id', 'last_renew_order_no']));
            }
            foreach ($allowedKeys as $key) {
                if (array_key_exists($key, $provisionData)) {
                    $mergedProvisionData[$key] = $provisionData[$key];
                }
            }
            if ($renewSource === 'upstream' || array_key_exists('initiative_renew', $mergedProvisionData)) {
                $mergedProvisionData['initiative_renew'] = (int) $current->auto_renew;
            }
            $mergedProvisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
            $mergedProvisionData['renew_invoice_id'] = (int) $lockedInvoice->id;
            $mergedProvisionData['renew_invoice_no'] = (string) $lockedInvoice->invoice_no;
            if (array_key_exists('direct_renew_checkpoint', (array) ($lockedInvoice->config_snapshot ?? []))) {
                $mergedProvisionData['direct_renew_checkpoint'] = null;
            }
            if ($canRestoreSuspended || $previousStatus === ServiceStatus::ACTIVE) {
                unset(
                    $mergedProvisionData[self::EXPIRED_SUSPENDED_AT_KEY],
                    $mergedProvisionData['expiry_suspend_requested'],
                    $mergedProvisionData['expiry_suspend_confirmed_at']
                );
            }
            $inflightInvoiceId = (int) data_get($mergedProvisionData, 'renew_inflight.invoice_id', 0);
            if ($inflightInvoiceId === 0 || $inflightInvoiceId === (int) $lockedInvoice->id) {
                unset($mergedProvisionData['renew_inflight']);
            }

            $resolvedSuspendedReason = $manualOverride !== null
                ? ($manualOverride['suspended_reason'] ?? null)
                : ($canRestoreSuspended && $resolvedStatus === ServiceStatus::ACTIVE ? null : $current->suspended_reason);

            $current->forceFill([
                'product_id' => (int) ($lockedInvoice->product_id ?: $current->product_id),
                'invoice_id' => (int) $lockedInvoice->id,
                'billing_cycle' => (string) ($lockedInvoice->billing_cycle ?? $current->billing_cycle),
                // 服务金额记录续费原价，优惠仅作用于本次账单，不能改变后续续费定价。
                'amount' => $renewBaseAmount,
                'expires_at' => $nextExpiresAt,
                'status' => $resolvedStatus,
                'provision_data' => $mergedProvisionData,
                'suspended_reason' => $resolvedSuspendedReason,
            ])->save();

            // 在同一事务内清除 fulfillment_pending 并暂存续费交付通知，避免续费成功但待履约标记残留引发重复调度。
            $snapshot = array_merge((array) $lockedInvoice->config_snapshot, [
                self::RENEW_FULFILLMENT_STATUS_KEY => self::RENEW_FULFILLMENT_SUCCEEDED,
                'renew_invoice_id' => (int) $lockedInvoice->id,
                'renew_invoice_no' => (string) $lockedInvoice->invoice_no,
                'renew_error' => null,
                'fulfillment_pending' => false,
                'fulfillment_cleared_at' => now()->toDateTimeString(),
                ...(array_key_exists('direct_renew_checkpoint', (array) ($lockedInvoice->config_snapshot ?? [])) ? ['direct_renew_checkpoint' => null] : []),
            ]);
            $snapshot = app(ServiceDeliveryNotification::class)->stage($lockedInvoice, $current, 'renewal', $snapshot);
            $lockedInvoice->forceFill(['config_snapshot' => $snapshot])->save();
            $invoice->setAttribute('config_snapshot', $snapshot);
            $invoice->syncOriginalAttribute('config_snapshot');

            // 续费账单的影子订单履约成功后需一并完结，否则订单列表永远停留在"已付款"。
            // 只处理已付款的订单：历史遗留的未付订单可能挂在同一张账单上，不得被连带完结。
            $renewOrder = $lockedInvoice->order_id
                ? Order::query()->lockForUpdate()->find((int) $lockedInvoice->order_id)
                : null;
            if ($renewOrder instanceof Order && (int) $renewOrder->status === OrderStatus::PAID) {
                $renewOrder->forceFill([
                    'service_id' => (int) $current->id,
                    'status' => OrderStatus::COMPLETED,
                ])->save();
            }

            return [
                $nextExpiresAt,
                $previousStatus,
                $mergedProvisionData,
                $manualOverride === null && $canRestoreSuspended && $resolvedStatus === ServiceStatus::ACTIVE,
                $manualOverride === null && $resolvedStatus === ServiceStatus::ACTIVE && ($canRestoreSuspended || ($previousStatus === ServiceStatus::ACTIVE && $previousSuspendedOrigin !== 'admin')),
            ];
        }, 3);

        $updatedService = $service->fresh(['product.supplier']) ?? $service;
        $this->serviceBindingWriter()->syncServiceState($updatedService, $updatedService->product, $persistedProvisionData);
        $this->recordRenewInvoiceAttempt($updatedService, $updatedService->product, $invoice, $persistedProvisionData, 'success', null, [
            'expires_at' => $nextExpiresAt?->format('Y-m-d H:i:s'),
            'service_status' => (int) $updatedService->status,
        ]);

        // 旁路通知魔方财务下游续费结果（未登记回推目标时自动跳过）
        PushServiceToZjmfDownstreamJob::dispatch(
            (int) $updatedService->id,
            ZjmfDownstreamPushService::TYPE_RENEW
        );

        // 仅在没有人工状态覆盖时才自动恢复访问；人工暂停/取消必须由管理员显式解除。
        if ($shouldRestoreAccess) {
            $this->sendUnsuspendNotificationIfNeeded($updatedService, $previousStatus);
        }
        if ($allowUpstreamUnsuspend) {
            $this->unsuspendUpstreamAfterRenew($updatedService, $previousStatus);
        }

        return $updatedService;
    }

    private function isNonRenewableService(Service $service, ?Product $effectiveProduct): bool
    {
        return $this->calculateRenewPricingAction()->isNonRenewableService($service, $effectiveProduct);
    }

    private function buildRenewConfig(User $user, Service $service): array
    {
        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        $effectiveProductModel = $effectiveProduct instanceof Product ? $effectiveProduct : null;
        $hostId = $this->resolveUpstreamHostId($service);
        $defaultCycle = trim((string) $service->billing_cycle);
        if ($this->isNonRenewableService($service, $effectiveProductModel)) {
            return [
                'cycles' => [],
                'default_cycle' => '',
                'supports_upstream' => false,
                'upstream_cycles_unavailable' => false,
                'legacy_payment_floor' => false,
                'host_id' => $hostId,
                'upstream_blocked' => false,
            ];
        }

        if ($this->findDirectRenewalInFlight($service) !== null) {
            return [
                'cycles' => [],
                'default_cycle' => $defaultCycle,
                'supports_upstream' => false,
                'upstream_cycles_unavailable' => false,
                'legacy_payment_floor' => false,
                'host_id' => $hostId,
                'upstream_blocked' => true,
            ];
        }

        $supportsUpstream = $this->supportsUpstreamRenew($service, $effectiveProductModel);
        $provider = $this->providerResolver->resolveForService($service);
        $renewSupplier = $this->pluginBindingResolver()->supplierForService($service)
            ?? ($effectiveProductModel instanceof Product
                ? $this->pluginBindingResolver()->supplierForProduct($effectiveProductModel)
                : null);
        $supportsUpstream = $supportsUpstream && $renewSupplier instanceof Supplier;
        if ($supportsUpstream && $provider->supports(ProvidesDirectInvoiceRenewal::class) && is_string($hostId)
            && (! in_array((int) $service->status, [ServiceStatus::ACTIVE, ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true)
                || ! empty($service->provision_data['direct_upgrade_pending']))) {
            return [
                'cycles' => [],
                'default_cycle' => $defaultCycle,
                'supports_upstream' => false,
                'upstream_cycles_unavailable' => false,
                'legacy_payment_floor' => false,
                'host_id' => $hostId,
                'upstream_blocked' => true,
            ];
        }

        $usesDirectOrQuotedFilter = false;
        if ($supportsUpstream && $hostId !== null) {
            if ($provider->supports(ProvidesDirectInvoiceRenewal::class)) {
                $usesDirectOrQuotedFilter = true;
            } elseif (is_int($hostId)) {
                try {
                    $usesDirectOrQuotedFilter = $this->resolveRenewalCapability($service, $effectiveProductModel) instanceof ProvidesRenewalQuote;
                } catch (\Throwable) {
                    $usesDirectOrQuotedFilter = false;
                }
            }
        }

        $config = $this->calculateRenewPricingAction()->buildRenewConfig(
            $user,
            $service,
            $effectiveProductModel,
            is_int($hostId) ? $hostId : 0,
            $supportsUpstream && ! $usesDirectOrQuotedFilter && is_int($hostId),
        );

        if ($usesDirectOrQuotedFilter) {
            $cycles = $this->filterCyclesByUpstreamRenewable(
                $service,
                $effectiveProductModel,
                $supportsUpstream,
                $hostId,
                $config['cycles'],
            );
            $resolvedDefault = $config['default_cycle'];
            if (! collect($cycles)->contains(static fn (array $item): bool => (string) ($item['billing_cycle'] ?? '') === $resolvedDefault)) {
                $resolvedDefault = (string) ($cycles[0]['billing_cycle'] ?? '');
            }
            $config['cycles'] = $cycles;
            $config['default_cycle'] = $resolvedDefault;
            $config['supports_upstream'] = $supportsUpstream;
        }

        $config['host_id'] = $hostId;
        $config['upstream_blocked'] = false;

        return $config;
    }

    /**
     * 直扣续费与上游续费报价场景的周期过滤（ProvidesDirectInvoiceRenewal / ProvidesRenewalQuote）。
     *
     * @param  list<array<string, mixed>>  $cycles
     * @return list<array<string, mixed>>
     */
    private function filterCyclesByUpstreamRenewable(
        Service $service,
        ?Product $effectiveProduct,
        bool $supportsUpstream,
        int|string|null $hostId,
        array $cycles,
    ): array {
        if (! $supportsUpstream || $hostId === null || $cycles === []) {
            return $cycles;
        }

        $supplier = $this->supplierWithRuntimeCredentials(
            $this->pluginBindingResolver()->supplierForService($service)
                ?? ($effectiveProduct instanceof Product
                    ? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct)
                    : null),
        );
        if (! $supplier instanceof Supplier) {
            return $cycles;
        }

        try {
            $provider = $this->providerResolver->resolveForService($service);
            $renewal = $provider->supports(ProvidesDirectInvoiceRenewal::class)
                ? $provider->require(ProvidesDirectInvoiceRenewal::class)
                : $this->resolveRenewalCapability($service, $effectiveProduct);
        } catch (\Throwable) {
            return is_string($hostId) ? [] : $cycles;
        }

        if ($renewal instanceof ProvidesDirectInvoiceRenewal) {
            $allowed = $renewal->directRenewalCycles();

            return array_values(array_filter($cycles, fn (array $item): bool => in_array((string) $item['billing_cycle'], $allowed, true)));
        }

        if (! is_int($hostId)) {
            return $cycles;
        }

        if ($renewal instanceof ProvidesRenewalQuote) {
            try {
                $quotes = $renewal->renewalQuotes($supplier, $hostId);
            } catch (\Throwable $quoteException) {
                Log::warning('[服务续费] 上游续费报价失败，隐藏全部续费周期', [
                    'service_id' => (int) $service->id,
                    'host_id' => $hostId,
                    'message' => $quoteException->getMessage(),
                    'exception' => $quoteException::class,
                ]);
                $quotes = [];
            }
            $limits = $this->renewalCostLimits($service, $effectiveProduct);

            return array_values(array_filter($cycles, fn (array $item): bool => $this->withinRenewalLimit(
                $limits, (string) $item['billing_cycle'], $item['original_amount'] ?? null, $quotes[$item['billing_cycle']] ?? null,
            )));
        }

        return $cycles;
    }

    private function assertLegacyPromoPayable(array $renewConfig, float $baseAmount, float $payableAmount): void
    {
        $this->calculateRenewPricingAction()->assertLegacyPromoPayable($renewConfig, $baseAmount, $payableAmount);
    }

    private function resolveRenewedExpiry(Service $service, string $billingCycle, array $hostDetail = []): Carbon
    {
        return $this->calculateRenewPricingAction()->resolveRenewedExpiry($service, $billingCycle, $hostDetail);
    }

    private function resolveInvoiceRenewedExpiry(object $renewal, Invoice $invoice, Service $service, string $billingCycle, array $hostDetail): Carbon
    {
        if (! $renewal instanceof ProvidesCheckpointedInvoiceRenewal) {
            return $this->resolveRenewedExpiry($service, $billingCycle, $hostDetail);
        }

        $upstreamDue = $this->resolveUpstreamDueDate($hostDetail['nextduedate'] ?? null);
        $previous = $this->renewAttemptForInvoice($service, $invoice)['previous_expires_at'] ?? null;
        throw_if(
            ! $upstreamDue instanceof Carbon || ($previous !== null && $upstreamDue->lte(Carbon::parse($previous))),
            new BusinessException('供应商已收款，原实例的续费到期日尚未确认')
        );

        return $upstreamDue;
    }

    private function resolveUpstreamDueDate(mixed $nextDueDate): ?Carbon
    {
        return $this->calculateRenewPricingAction()->resolveUpstreamDueDate($nextDueDate);
    }

    private function resolveRenewedStatus(int $status, ?string $suspendedReason = null, ?string $suspendedOrigin = null): int
    {
        return $this->calculateRenewPricingAction()->resolveRenewedStatus($status, $suspendedReason, $suspendedOrigin)->value;
    }

    private function unsuspendUpstreamAfterRenew(Service $updatedService, int $previousStatus): void
    {
        $provisionData = is_array($updatedService->provision_data ?? null) ? $updatedService->provision_data : [];
        $suspendedOrigin = strtolower(trim((string) ($provisionData['suspended_origin'] ?? '')));
        if ((int) $updatedService->status !== ServiceStatus::ACTIVE
            || in_array($previousStatus, [ServiceStatus::PENDING, ServiceStatus::CANCELLED], true)
            || $suspendedOrigin === 'admin') {
            return;
        }

        $pendingSuspend = data_get($updatedService->provision_data, ServiceLifecycleAutomationService::EXPIRED_SUSPEND_PENDING_KEY);
        if ((in_array($previousStatus, [ServiceStatus::EXPIRED, ServiceStatus::SUSPENDED], true) || $pendingSuspend !== null)
            && $this->suspensionService()->tryUnsuspendUpstream($updatedService, true) && $pendingSuspend !== null) {
            DB::transaction(function () use ($updatedService, $pendingSuspend): void {
                $current = Service::query()->lockForUpdate()->findOrFail($updatedService->id);
                $data = (array) $current->provision_data;
                if (($data[ServiceLifecycleAutomationService::EXPIRED_SUSPEND_PENDING_KEY] ?? null) === $pendingSuspend) {
                    unset($data[ServiceLifecycleAutomationService::EXPIRED_SUSPEND_PENDING_KEY]);
                    $current->forceFill(['provision_data' => $data])->save();
                }
            });
        }
    }

    public function isRenewInvoiceFulfilled(Invoice $invoice, ?Service $service = null): bool
    {
        $configSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $invoiceFulfillmentStatus = (string) ($configSnapshot[self::RENEW_FULFILLMENT_STATUS_KEY] ?? '');

        if ($invoiceFulfillmentStatus === self::RENEW_FULFILLMENT_SUCCEEDED) {
            return true;
        }

        $invoice->loadMissing('order');
        if ($invoice->order instanceof Order && (int) $invoice->order->status === OrderStatus::COMPLETED) {
            return true;
        }

        $service ??= $invoice->service instanceof Service
            ? $invoice->service
            : Service::query()->find((int) ($invoice->service_id ?? 0));

        if (! $service instanceof Service) {
            return false;
        }

        if ($invoice->requiresPaymentReconciliation()) {
            return false;
        }

        $provisionData = $this->serviceProvisionData($service);
        if (($configSnapshot['legacy']['renewal_completed'] ?? null) === true) {
            return (int) $invoice->service_id === (int) $service->id
                && (int) $invoice->user_id === (int) $service->user_id;
        }

        $serviceTracksThisInvoice = (int) ($provisionData['renew_invoice_id'] ?? 0) === (int) $invoice->id;
        $fulfillmentStatus = $serviceTracksThisInvoice
            ? (string) ($provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] ?? $invoiceFulfillmentStatus)
            : $invoiceFulfillmentStatus;

        // 履约明确失败的续费不算「已完成」：用户付了钱但服务没续上，
        // 此时若按已完成拦截续费，用户就永久无法再续。
        if ($fulfillmentStatus === self::RENEW_FULFILLMENT_FAILED) {
            return false;
        }

        if ((int) ($provisionData['last_renew_invoice_id'] ?? 0) === (int) $invoice->id) {
            return true;
        }

        return $serviceTracksThisInvoice
            && $fulfillmentStatus === self::RENEW_FULFILLMENT_SUCCEEDED;
    }

    /**
     * 拦截"同一续费周期已被已履约账单覆盖"的重复续费，防止自动续费与手动续费对同一周期双扣。
     *
     * 判定口径：以最近一次已履约的同周期续费账单的支付时间推算其覆盖到期点，
     * 只有当该覆盖到期点**晚于服务当前到期时间**时才拦截——即这笔已收款尚未
     * 反映到 `expires_at` 上（自动续费已扣款但履约in-flight，此时用户再手动续费
     * 就是对同一周期二次收费）。
     *
     * 覆盖到期点已落在当前到期时间之内，说明该笔续费已完整体现为续费后的有效期，
     * 用户此时续费买的是下一周期（含提前续多期），属合法续费不得拦截。
     * 服务已过期（续费属于恢复动作）同样不受影响。
     *
     * 履约已成功但 `expires_at` 仍短于覆盖到期点时，视为数据漂移而非"正在续费"：
     * 用户已经付过款、这笔覆盖期本就该生效，此时拦住不放会让用户永久无法续费
     * （无任何自愈入口）。因此先把到期时间补齐到覆盖点再放行，并留日志便于追查漂移来源。
     */
    private function assertNoFulfilledRenewForCycle(Service $service, string $cycle): void
    {
        // 未知周期与不产生续期的周期（一次性/免费）不参与拦截
        if ((BillingCycle::months($cycle) ?? 0) <= 0) {
            return;
        }

        if ($service->expires_at === null || ! Carbon::parse($service->expires_at)->isFuture()) {
            return;
        }

        $latestPaid = Invoice::query()
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('billing_cycle', trim($cycle))
            ->where('status', InvoiceStatus::PAID)
            ->latest('id')
            ->first();

        if (! $latestPaid instanceof Invoice || ! $this->isRenewInvoiceFulfilled($latestPaid, $service)) {
            return;
        }
        if (data_get($latestPaid->config_snapshot, 'legacy.renewal_completed') === true) {
            return;
        }

        $fulfilledAt = $latestPaid->paid_at ?? $latestPaid->updated_at;
        if ($fulfilledAt === null) {
            return;
        }

        // 已履约续费账单的覆盖到期点：按同一周期从支付时间推进，与服务续费后的
        // expires_at 口径一致（BillingCycle::advance）。
        $coveredUntil = BillingCycle::advance(Carbon::parse($fulfilledAt), $cycle);
        if (! $coveredUntil instanceof Carbon || ! $coveredUntil->gt(Carbon::parse($service->expires_at))) {
            return;
        }

        $provisionData = $this->serviceProvisionData($service);
        $configSnapshot = is_array($latestPaid->config_snapshot ?? null) ? $latestPaid->config_snapshot : [];
        $fulfillmentStatus = (string) ($provisionData[self::RENEW_FULFILLMENT_STATUS_KEY]
            ?? $configSnapshot[self::RENEW_FULFILLMENT_STATUS_KEY]
            ?? '');

        // 上游续费的到期时间以上游到期日为准：续费履约已按上游结果回写到期时间，
        // 本地估算（支付时间 + 周期）只在真正缺口（到期时间缺失或已过期）时用来补齐。
        // 拿本地估算覆盖上游口径会凭空多给或少给周期——上游给多久就生效多久。
        $expiresAtCoveredByUpstream = (string) ($provisionData['last_renew_source'] ?? '') === 'upstream'
            && $service->expires_at->isFuture();

        // 履约已确认成功：到期时间没跟上是漂移，补齐后放行，避免用户被永久拦死
        if ($fulfillmentStatus === self::RENEW_FULFILLMENT_SUCCEEDED) {
            if (! $expiresAtCoveredByUpstream) {
                $service->forceFill(['expires_at' => $coveredUntil])->save();

                Log::warning('[服务续费] 已履约续费的到期时间落后于覆盖期，已自动补齐', [
                    'service_id' => $service->id,
                    'invoice_id' => $latestPaid->id,
                    'invoice_no' => $latestPaid->invoice_no ?? '',
                    'billing_cycle' => $cycle,
                    'expires_at_before' => (string) $service->getOriginal('expires_at'),
                    'expires_at_after' => $coveredUntil->toDateTimeString(),
                ]);
            }

            return;
        }

        Log::warning('[服务续费] 拦截同周期重复续费：已有已收款未完整体现到期的账单', [
            'service_id' => $service->id,
            'invoice_id' => $latestPaid->id,
            'invoice_no' => $latestPaid->invoice_no ?? '',
            'billing_cycle' => $cycle,
            'fulfillment_status' => $fulfillmentStatus,
            'covered_until' => $coveredUntil->toDateTimeString(),
            'expires_at' => (string) $service->expires_at,
        ]);

        // 诊断信息只进日志：用户侧文案保持简洁，前端按原文案提示即可
        throw new BusinessException('当前续费周期已完成，请勿重复续费');
    }

    private function findBlockingPaidRenewInvoice(User $user, Service $service, string $cycle): ?Invoice
    {
        $latestPaidInvoice = $this->latestPaidRenewInvoice($user, $service, $cycle);

        if (! $latestPaidInvoice instanceof Invoice) {
            return null;
        }

        // 已支付但本地缺履约记录：先与上游对账补齐履约（上游已收款则按上游结果补记），
        // 补齐后本次续费放行；补不齐（上游不可达、上游账单号未知）才继续拦截。
        // 否则一笔早已履约的续费会把用户永久挡在同周期续费之外，且没有任何自愈入口。
        if (! $this->isRenewInvoiceFulfilled($latestPaidInvoice, $service)) {
            $this->reconcileUnfulfilledRenewInvoice($service, $latestPaidInvoice);
            $service->refresh();
        }

        return $this->isRenewInvoiceFulfilled($latestPaidInvoice, $service)
            ? null
            : $latestPaidInvoice;
    }

    private function latestPaidRenewInvoice(User $user, Service $service, string $cycle): ?Invoice
    {
        // 防双扣拦截不区分券选择：带券 A 的已付账单对换券 B / 去券请求同样生效，
        // 否则换券请求会绕过同周期防重造成并存扣款。
        return Invoice::query()
            ->where('user_id', $user->id)
            ->where('service_id', $service->id)
            ->where('type', OrderType::RENEW)
            ->where('billing_cycle', $cycle)
            ->where('status', InvoiceStatus::PAID)
            ->latest('id')
            ->first();
    }

    private function assertServiceStatusAllowsRenew(Service $service): void
    {
        $status = (int) $service->status;

        throw_if($status === ServiceStatus::CANCELLED, new BusinessException('服务已取消，无法续费'));
        throw_if($status === ServiceStatus::PENDING, new BusinessException('服务尚未开通，无法续费'));

        if ($status === ServiceStatus::SUSPENDED) {
            $provisionData = $this->serviceProvisionData($service);
            $suspendedOrigin = strtolower(trim((string) ($provisionData['suspended_origin'] ?? '')));
            $suspendedReason = trim((string) ($service->suspended_reason ?? ''));

            throw_if($suspendedOrigin === 'admin', new BusinessException('服务已被管理员暂停，无法续费，请联系客服处理'));
            throw_if(
                $suspendedReason !== Service::SUSPENDED_REASON_EXPIRED,
                new BusinessException('当前暂停状态不支持续费，请联系客服处理')
            );
        }
    }

    private function assertRenewStillAvailable(User $user, Service $service, string $cycle): void
    {
        $this->assertServiceStatusAllowsRenew($service);
        $latest = $this->latestPaidRenewInvoice($user, $service, $cycle);
        throw_if($latest instanceof Invoice && ! $this->isRenewInvoiceFulfilled($latest, $service),
            new BusinessException('已有续费账单完成支付，请刷新实例状态后重试'));
        $this->assertNoFulfilledRenewForCycle($service, $cycle);
    }

    /**
     * 取「属于本续费单」的上游续费账单号。
     *
     * 归属判定同时看本地履约记账与续费单快照：本地记账（renew_invoice_id）在后续写入中
     * 可能被覆盖丢失，只认本地字段会漏判「上游已经收单」的事实，进而重复提交上游续费，
     * 造成二次扣供应商余额。快照里的 renew_inflight.upstream_invoice_id 是同一笔上游账单
     * 的旁证，两者一致时视为已提交上游。
     */
    private function resolveInvoiceUpstreamRenewId(Service $service, Invoice $invoice): int
    {
        $inflight = $this->renewAttemptForInvoice($service, $invoice);
        if ((int) ($inflight['upstream_invoice_id'] ?? 0) > 0) {
            return (int) $inflight['upstream_invoice_id'];
        }

        $provisionData = $this->serviceProvisionData($service);
        $legacyUpstreamId = (int) ($provisionData['upstream_invoice_id'] ?? 0);
        $legacySnapshotId = (int) ($invoice->config_snapshot['renew_inflight']['upstream_invoice_id'] ?? 0);

        return (int) ($provisionData['renew_invoice_id'] ?? 0) === (int) $invoice->id
            || $legacySnapshotId === $legacyUpstreamId
            ? $legacyUpstreamId
            : 0;
    }

    private function renewAttemptForInvoice(Service $service, Invoice $invoice): array
    {
        foreach ([$invoice->config_snapshot, $this->serviceProvisionData($service)] as $snapshot) {
            $inflight = $snapshot['renew_inflight'] ?? [];
            if ((int) ($inflight['invoice_id'] ?? 0) === (int) $invoice->id) {
                return $inflight;
            }
        }

        return [];
    }

    private function renewRecoveryContext(Service $service, Invoice $invoice): array
    {
        $snapshot = (array) $invoice->config_snapshot;
        if ((int) ($snapshot['renew_invoice_id'] ?? 0) === (int) $invoice->id) {
            return (array) ($snapshot['renew_recovery_context'] ?? []);
        }

        $provisionData = $this->serviceProvisionData($service);

        return (int) ($provisionData['renew_invoice_id'] ?? 0) === (int) $invoice->id
            ? (array) ($provisionData['renew_recovery_context'] ?? [])
            : [];
    }

    private function matchesRenewAttempt(array $attempt, Supplier $supplier, int|string $hostId, string $billingCycle): bool
    {
        return (int) ($attempt['supplier_id'] ?? $supplier->id) === (int) $supplier->id
            && (string) ($attempt['upstream_host_id'] ?? $hostId) === (string) $hostId
            && (string) ($attempt['billing_cycle'] ?? $billingCycle) === $billingCycle;
    }

    /**
     * 已支付但本地无履约记录的续费账单：与上游对账并补齐本地履约。
     *
     * 场景：上游续费已付款成功，但本地履约记账在后续写入中被覆盖，导致「已支付未履约」
     * 判定永远为真。此处按上游账单号查一次支付状态：已支付则按上游结果补齐本地履约
     * （到期时间取上游 nextduedate，与上游口径一致），用户即可正常续下一周期。
     * 上游不可达或账单号未知时返回 false，保留原有拦截，避免在不确定状态下放行并重复扣款。
     */
    private function reconcileUnfulfilledRenewInvoice(Service $service, Invoice $invoice): bool
    {
        if ($invoice->requiresPaymentReconciliation()) {
            return false;
        }

        $upstreamInvoiceId = $this->resolveInvoiceUpstreamRenewId($service, $invoice);
        if ($upstreamInvoiceId <= 0) {
            return false;
        }

        $effectiveProduct = $this->resolveEffectiveProduct($service) ?? $service->product;
        if (! $effectiveProduct instanceof Product) {
            return false;
        }

        $boundSupplier = $this->pluginBindingResolver()->supplierForService($service)
            ?? $this->pluginBindingResolver()->supplierForProduct($effectiveProduct);
        $supplier = $boundSupplier instanceof Supplier
            ? $this->supplierWithRuntimeCredentials($boundSupplier)
            : null;
        $hostId = $this->resolveUpstreamHostId($service);
        if (! $supplier instanceof Supplier || ! is_int($hostId)) {
            return false;
        }

        $billingCycle = (string) ($invoice->billing_cycle ?? $service->billing_cycle);
        if (! $this->matchesRenewAttempt($this->renewAttemptForInvoice($service, $invoice), $supplier, $hostId, $billingCycle)) {
            return false;
        }

        try {
            $renewal = $this->resolveRenewalCapability($service, $effectiveProduct);
            $provisionData = $this->serviceProvisionData($service);

            if ($renewal instanceof ProvidesContextualRenewalRecovery) {
                $recovery = $renewal->recoverRenewInvoiceWithContext(
                    $supplier,
                    $hostId,
                    $upstreamInvoiceId,
                    $this->renewRecoveryContext($service, $invoice)
                );
            } elseif ($renewal instanceof ProvidesRenewalRecovery) {
                $recovery = $renewal->recoverRenewInvoice($supplier, $hostId, $upstreamInvoiceId);
            } else {
                $recovery = null;
            }

            if (! is_array($recovery) || ($recovery['payment_completed'] ?? true) !== true) {
                return false;
            }

            $hostDetail = is_array($recovery['host_detail'] ?? null) ? $recovery['host_detail'] : [];
            $nextExpiresAt = $this->resolveInvoiceRenewedExpiry($renewal, $invoice, $service, $billingCycle, $hostDetail);

            $provisionData['upstream_status'] = (string) ($hostDetail['domainstatus'] ?? ($provisionData['upstream_status'] ?? ''));
            $provisionData['upstream_invoice_id'] = $upstreamInvoiceId;
            $provisionData['renew_error'] = null;
            $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] = self::RENEW_FULFILLMENT_SUCCEEDED;
            $provisionData['last_renewed_at'] = now()->format('Y-m-d H:i:s');
            $provisionData['last_renew_billing_cycle'] = $billingCycle;
            $provisionData['last_renew_invoice_id'] = (int) $invoice->id;
            $provisionData['last_renew_invoice_no'] = (string) $invoice->invoice_no;
            $provisionData['last_renew_source'] = 'upstream';
            $provisionData['renew_invoice_id'] = (int) $invoice->id;

            $this->finalizeRenewInvoiceSuccess($service, $invoice, $provisionData, $nextExpiresAt);

            Log::info('[服务续费·对账] 已支付续费缺履约记录，已按上游结果补齐履约', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $upstreamInvoiceId,
                'expires_at' => $nextExpiresAt->format('Y-m-d H:i:s'),
            ]);

            return true;
        } catch (\Throwable $exception) {
            Log::warning('[服务续费·对账] 补齐履约失败，保留续费拦截', [
                'invoice_id' => (int) $invoice->id,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $upstreamInvoiceId,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function findNewerPaidRenewInvoice(Invoice $invoice, ?Service $service = null): ?Invoice
    {
        $serviceId = (int) $invoice->service_id;
        if ($serviceId <= 0 && $service instanceof Service) {
            $serviceId = (int) $service->id;
        }

        if ($serviceId <= 0) {
            return null;
        }

        return Invoice::query()
            ->where('user_id', (int) $invoice->user_id)
            ->where('service_id', $serviceId)
            ->where('type', OrderType::RENEW)
            ->where('status', InvoiceStatus::PAID)
            ->where('id', '>', (int) $invoice->id)
            ->latest('id')
            ->first();
    }

    /**
     * 旧续费账单被更新的已支付账单取代时自动退余额；失败时标记 requires_refund 供人工处理。
     */
    private function autoRefundSupersededRenewInvoice(Invoice $invoice): void
    {
        try {
            $user = $invoice->user ?? User::query()->find((int) $invoice->user_id);

            throw_if(! $user instanceof User, new BusinessException('续费账单用户不存在，无法自动退款'));

            // 方法内延迟解析 PaymentService，避免构造器循环依赖（PaymentService 依赖本服务）
            app(PaymentService::class)->refundInvoiceToBalance($user, $invoice, [], [
                'actor_type' => 'system',
                'operator' => 'auto_refund',
                'actor_name' => '续费账单被更新账单取代自动退款',
                'source' => 'renew_superseded_auto_refund',
                'trace_id' => 'auto_refund:renew:'.$invoice->id,
            ]);

            Log::info('[服务续费·账单] 旧账单已被更新账单取代，自动退款完成', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
            ]);
        } catch (\Throwable $exception) {
            Log::error('[服务续费·账单] 旧账单自动退款失败，需人工处理', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            $configSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
            $invoice->forceFill([
                'config_snapshot' => array_merge($configSnapshot, ['requires_refund' => true]),
            ])->save();
        }
    }

    /**
     * 读取实例/商品绑定的分周期采购上限（provision_policy_json.product_config.max_cycle_costs）。
     *
     * 未配置时返回 null，由 withinRenewalLimit 回退到本地折扣前续费原价作为允许上限；
     * 已配置但缺少周期或格式异常时返回空表/异常值，不能放宽到本地售价。
     *
     * @return array<string, mixed>|null
     */
    private function renewalCostLimits(Service $service, ?Product $product): ?array
    {
        $config = [];
        $productBindingId = (int) DB::table('service_upstream_bindings')
            ->where('service_id', (int) $service->id)
            ->orderByDesc('id')
            ->value('product_upstream_binding_id');
        if ($productBindingId > 0) {
            $config = $this->productBindingPolicyConfig(
                DB::table('product_upstream_bindings')->where('id', $productBindingId)->value('provision_policy_json'),
            );
        }

        if (! array_key_exists('max_cycle_costs', $config) && $product instanceof Product) {
            $config = $this->productBindingPolicyConfig(
                DB::table('product_upstream_bindings')
                    ->where('product_id', (int) $product->id)
                    ->orderByDesc('status')
                    ->orderByDesc('id')
                    ->value('provision_policy_json'),
            );
        }

        // 已配置价表但周期缺失或格式异常时，不能放宽到本地售价。
        return array_key_exists('max_cycle_costs', $config)
            ? (is_array($config['max_cycle_costs']) ? $config['max_cycle_costs'] : [])
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function productBindingPolicyConfig(mixed $policy): array
    {
        $decoded = is_string($policy) && $policy !== '' ? json_decode($policy, true) : $policy;
        if (! is_array($decoded)) {
            return [];
        }

        $config = $decoded['product_config'] ?? [];

        return is_array($config) ? $config : [];
    }

    /**
     * 续费采购金额校验：报价与允许上限都必须是指定格式的有效正数，且报价不得超过上限。
     */
    private function withinRenewalLimit(?array $limits, string $cycle, mixed $original, mixed $quote): bool
    {
        $limit = $limits === null ? $original : ($limits[$cycle] ?? null);
        foreach ([$quote, $limit] as $amount) {
            if (! is_numeric($amount) || ! preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/', (string) $amount)) {
                return false;
            }
        }

        $quoteMoney = Money::parseOrZero($quote);
        $limitMoney = Money::parseOrZero($limit);

        return $quoteMoney->isPositive() && ! $quoteMoney->greaterThan($limitMoney);
    }

    private function blockUpstreamRenewalPurchase(Invoice $invoice, string $reason, array $context = []): never
    {
        $detail = [
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) ($invoice->invoice_no ?? ''),
            'reason' => $reason,
        ] + $context;
        Log::warning('[服务续费] 采购保护已拦截', $detail);
        $this->operationLogService->write(null, 'system', 'upstream.purchase.blocked', 'invoice', (int) $invoice->id, $detail);

        throw new ProvisionRetryNotAllowedException('采购保护已拦截：'.$reason.'，请人工核对上游账单');
    }

    /**
     * 续费幂等屏障：调用上游续费前检查是否残留上次中断的 inflight 标记。
     *
     * - submitted + 已知上游账单 ID：写回 upstream_invoice_id 并抛异常，让恢复路径接管支付。
     * - submitted + 未知账单 ID：中止自动重试（上游可能已扣款但本地无账单号），转人工核实，
     *   避免崩溃/超时窗口内重复提交 /host/renew 造成二次扣供应商余额。
     * - pending_submit：调用前落库、进程中断后无法区分「调用前崩溃」与「上游已受理、结果未落库」，
     *   保守中止自动重试（宁可人工核实也不重复提交上游），避免二次扣供应商余额。
     */
    private function assertNoStaleRenewInflight(Service $service, Invoice $invoice, string $billingCycle): void
    {
        $inflight = $this->renewAttemptForInvoice($service, $invoice);
        if ($inflight === []) {
            return;
        }

        $status = (string) ($inflight['status'] ?? '');
        $inflightUpstreamId = (int) ($inflight['upstream_invoice_id'] ?? 0);

        if ($status === 'submitted' && $inflightUpstreamId > 0) {
            $this->markRenewFulfillment($service, $invoice, self::RENEW_FULFILLMENT_PROCESSING, [
                'upstream_invoice_id' => $inflightUpstreamId,
            ]);
            throw new BusinessException('检测到上次续费已创建上游账单，正在恢复支付状态');
        }

        if ($status === 'submitted') {
            throw new BusinessException('上次续费已在上游创建账单但账单号未确认，已中止自动重试，请人工核实');
        }

        if ($status === 'pending_submit') {
            // pending_submit 在调用上游前落库，进程中断后无法区分「调用前崩溃」与
            // 「上游已受理、结果未落库」。保守中止重试，宁可人工核实也不重复提交
            // /host/renew（上游重复创建账单会二次扣供应商余额）。
            throw new BusinessException('上次续费可能已提交上游但结果未确认，已中止自动重试，请人工核实供应商账单');
        }

        Log::info('[服务续费·幂等] 检测到未提交完成的续费尝试，允许重新发起', [
            'invoice_id' => (int) $invoice->id,
            'billing_cycle' => $billingCycle,
            'inflight_status' => $status,
        ]);
    }

    /**
     * 尽力对账：本地续费应收金额与上游实扣金额不一致时记 warning 日志。
     * 上游金额字段契约不确定，提取不到则静默跳过；差异 > 0.01 元视为不一致，仅告警不阻断。
     */
    /**
     * 尽力对账：上游实扣金额与本地口径不一致时告警（不阻断续费）。
     *
     * 对账口径按账单是否带代理折扣分两种：
     *  - 带代理折扣（config_snapshot.agent_discount_amount > 0）：代理折扣是本地让利，
     *    上游按原价实扣供应商余额，基准应为 original_renew_amount；差异为折扣差的
     *    情形不打告警（预期），与原价仍不一致才告警（真异常，如上游调价）。
     *  - 无代理折扣：沿用历史口径，与本地应收（折后 + 优惠券抵扣）比对。
     */
    private function reconcileRenewUpstreamAmount(Invoice $invoice, array $renewResult): void
    {
        $upstreamAmount = trim((string) ($renewResult['upstream_amount'] ?? ''));
        if ($upstreamAmount === '') {
            return;
        }

        $snapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $agentDiscountAmount = (float) ($snapshot['agent_discount_amount'] ?? 0);
        $originalAmount = (float) ($snapshot['original_renew_amount'] ?? 0);
        $localAmount = round((float) $invoice->amount + (float) ($invoice->discount ?? 0), 2);
        $upstream = round((float) $upstreamAmount, 2);

        if ($agentDiscountAmount > 0 && $originalAmount > 0) {
            if (abs($upstream - $originalAmount) <= 0.01) {
                return;
            }

            Log::warning('[服务续费·对账] 上游实扣金额与本地原价不一致（已剔除代理折扣差）', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'local_original_amount' => $originalAmount,
                'local_discounted_amount' => $localAmount,
                'agent_discount_amount' => $agentDiscountAmount,
                'upstream_amount' => $upstream,
            ]);

            return;
        }

        if (abs($upstream - $localAmount) > 0.01) {
            Log::warning('[服务续费·对账] 上游实扣金额与本地应收不一致', [
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) ($invoice->invoice_no ?? ''),
                'local_amount' => $localAmount,
                'upstream_amount' => $upstream,
            ]);
        }
    }

    private function markRenewFulfillment(Service $service, Invoice $invoice, string $status, array $payload = []): Service
    {
        $statusPayload = array_merge([
            self::RENEW_FULFILLMENT_STATUS_KEY => $status,
            'renew_invoice_id' => (int) $invoice->id,
            'renew_invoice_no' => (string) $invoice->invoice_no,
        ], $payload);

        $mergedProvisionData = DB::transaction(function () use ($service, $invoice, $status, $statusPayload): array {
            $lockedService = Service::query()->lockForUpdate()->findOrFail((int) $service->id);
            $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail((int) $invoice->id);
            if ($status === self::RENEW_FULFILLMENT_PROCESSING) {
                throw_if((int) $lockedInvoice->status !== InvoiceStatus::PAID || $lockedInvoice->requiresPaymentReconciliation(),
                    new RefundHoldException('续费账单状态已变化，暂不能向上游续费'));
                $this->assertNoRefundHoldForRenewInvoice($lockedInvoice, lockForUpdate: true);
            }
            if (($statusPayload['renew_inflight']['status'] ?? '') === 'pending_submit') {
                throw_if(
                    $this->renewAttemptForInvoice($lockedService, $lockedInvoice) !== []
                        || $this->resolveInvoiceUpstreamRenewId($lockedService, $lockedInvoice) > 0
                        || (int) $lockedInvoice->status !== InvoiceStatus::PAID,
                    new BusinessException('本地续费单已变更，须核对原尝试后再处理')
                );
            }

            $merged = array_merge($this->serviceProvisionData($lockedService), $statusPayload);
            $lockedService->forceFill([
                'provision_data' => $merged,
            ])->save();

            $this->syncInvoiceRenewFulfillmentSnapshot($lockedInvoice, $status, $statusPayload);
            $invoice->setAttribute('config_snapshot', $lockedInvoice->config_snapshot);

            return $merged;
        }, 3);

        $updatedService = $service->fresh(['product.supplier']) ?? $service;
        $this->serviceBindingWriter()->syncServiceState($updatedService, $updatedService->product, $mergedProvisionData);

        return $updatedService;
    }

    private function assertNoRefundHoldForRenewInvoice(Invoice $invoice, bool $lockForUpdate = false): void
    {
        $holdService = app(ServiceRefundHoldService::class);
        $hasHold = $holdService->activeHoldForInvoice((int) $invoice->id) !== null
            || ((int) ($invoice->order_id ?? 0) > 0 && $holdService->activeHoldForOrder((int) $invoice->order_id) !== null);
        if ($hasHold) {
            throw new RefundHoldException('该续费账单存在退款处理中，暂不能续费；请等待退款完成或人工核对后再试');
        }

        $payments = Payment::query()
            ->where('invoice_id', (int) $invoice->id)
            ->when($lockForUpdate, static fn ($query) => $query->lockForUpdate())
            ->get();
        foreach ($payments as $payment) {
            if (in_array((string) data_get($payment->callback_raw, 'original_refund.state', ''), ['processing', 'unknown'], true)) {
                throw new RefundHoldException('该续费账单存在待核对的原路退款，暂不能续费；请等待核对后再试');
            }
        }
    }

    private function syncInvoiceRenewFulfillmentSnapshot(Invoice $invoice, string $status, array $payload = []): void
    {
        $configSnapshot = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
        $invoice->forceFill([
            'config_snapshot' => array_merge($configSnapshot, [
                self::RENEW_FULFILLMENT_STATUS_KEY => $status,
            ], $payload),
        ])->save();
    }

    private function recordRenewInvoiceAttempt(
        Service $service,
        ?Product $product,
        Invoice $invoice,
        array $provisionData,
        string $attemptStatus,
        ?string $errorMessage = null,
        array $responseMeta = []
    ): void {
        $this->serviceBindingWriter()->recordProvisionAttempt(
            $service,
            $product,
            $provisionData,
            $attemptStatus,
            $errorMessage,
            $this->filterAttemptMeta([
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'billing_cycle' => (string) ($invoice->billing_cycle ?? ''),
                'source' => (string) ($provisionData['last_renew_source'] ?? ''),
                'trace_id' => (string) ($invoice->trace_id ?? ''),
                'auto_renew' => (int) ($provisionData['initiative_renew'] ?? 0),
            ]),
            $this->filterAttemptMeta(array_merge([
                'renew_invoice_id' => $provisionData['renew_invoice_id'] ?? null,
                'renew_invoice_no' => $provisionData['renew_invoice_no'] ?? null,
                'upstream_invoice_id' => $provisionData['upstream_invoice_id'] ?? null,
                'last_renewed_at' => $provisionData['last_renewed_at'] ?? null,
                'renew_fulfillment_status' => $provisionData[self::RENEW_FULFILLMENT_STATUS_KEY] ?? null,
            ], $responseMeta)),
            self::RENEW_ATTEMPT_ACTION
        );
    }

    private function filterAttemptMeta(array $payload): array
    {
        return array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    private function supportsUpstreamRenew(Service $service, ?Product $product = null): bool
    {
        $id = $this->resolveUpstreamHostId($service);
        if ($id === null) {
            return false;
        }
        $provider = $this->providerResolver->resolveForService($service);

        return (is_int($id) || $provider->supports(ProvidesDirectInvoiceRenewal::class))
            && $provider->supports(ProvidesRenewal::class);
    }

    private function resolveEffectiveProduct(Service $service): ?Product
    {
        $boundProductId = (int) (($this->pluginBindingResolver()->productIdForService($service) ?? 0) ?: 0);
        if ($boundProductId > 0) {
            $boundProduct = Product::query()->with('supplier')->find($boundProductId);
            if ($boundProduct instanceof Product) {
                return $boundProduct;
            }
        }

        $currentProduct = $service->product;
        $provisionData = $this->serviceProvisionData($service);
        $supplierId = (int) (
            ($this->pluginBindingResolver()->supplierIdForService($service) ?? 0)
            ?: ($currentProduct instanceof Product ? ($this->pluginBindingResolver()->supplierIdForProduct($currentProduct) ?? 0) : 0)
        );
        $upstreamProductId = (string) (
            $this->pluginBindingResolver()->upstreamProductIdForService($service)
            ?? ($currentProduct instanceof Product ? $this->pluginBindingResolver()->upstreamProductIdForProduct($currentProduct) : null)
            ?? ($provisionData['upstream_product_id'] ?? '')
        );

        if ($supplierId <= 0 || trim($upstreamProductId) === '') {
            return $currentProduct;
        }

        $boundProductId = $this->pluginBindingResolver()->productIdForSupplierAndUpstreamProduct($supplierId, $upstreamProductId);
        if ($boundProductId !== null) {
            $boundProduct = Product::query()
                ->with('supplier')
                ->whereKey($boundProductId)
                ->where('status', 1)
                ->first();

            if ($boundProduct instanceof Product) {
                return $boundProduct;
            }
        }

        return $currentProduct;
    }

    private function healServiceProductMapping(Service $service): Service
    {
        $matchedProduct = $this->resolveEffectiveProduct($service);

        if (! $matchedProduct instanceof Product || (int) $matchedProduct->id === (int) $service->product_id) {
            return $service;
        }

        $service->forceFill([
            'product_id' => (int) $matchedProduct->id,
        ])->save();

        $service->setRelation('product', $matchedProduct);

        return $service;
    }

    private function resolveUpstreamHostId(Service $service): int|string|null
    {
        $boundHostId = UpstreamInstanceId::normalize($this->pluginBindingResolver()->upstreamServiceIdForService($service));
        if ($boundHostId !== null) {
            return $boundHostId;
        }

        // 绑定投影与 provision_data 口径不一致时，绑定缺失的服务会被误判为「无上游实例」
        // 而静默降级为纯本地续费——本地顺延到期而上游主机不续费，会造成「上游到期停机、
        // 本地仍显示已开通」的状态背离。此处增加 provision_data['upstream_host_id'] 兜底，
        // 保证绑定缺失的服务仍按上游服务续费。
        $provisionData = $this->serviceProvisionData($service);

        return UpstreamInstanceId::normalize($provisionData['upstream_host_id'] ?? null);
    }

    private function resolveProviderKeyForService(Service $service, ?Product $product = null): string
    {
        if ($product instanceof Product) {
            $productKey = $this->providerResolver->resolveForProduct($product)->key();
            if ($productKey !== null && trim($productKey) !== '') {
                return trim($productKey);
            }
        }

        $serviceKey = $this->providerResolver->resolveForService($service)->key();

        return $serviceKey !== null ? trim($serviceKey) : '';
    }

    private function findUserService(User $user, int $serviceId): Service
    {
        return Service::query()
            ->with(['product.supplier', 'order'])
            ->where('user_id', $user->id)
            ->findOrFail($serviceId);
    }

    private function resolveBillingCycleLabel(string $billingCycle, string $fallback = ''): string
    {
        if ($fallback !== '') {
            return $fallback;
        }

        return BillingCycle::label($billingCycle, $billingCycle);
    }

    private function calculateRenewPricingAction(): CalculateServiceRenewPricingAction
    {
        return $this->calculateRenewPricingAction ??= new CalculateServiceRenewPricingAction(
            $this->providerResolver,
            $this->pluginBindingResolver(),
            $this->agentDiscountService ??= new AgentDiscountService,
        );
    }

    private function previewRenewAction(): PreviewServiceRenewAction
    {
        return $this->previewRenewAction ??= new PreviewServiceRenewAction(
            $this->couponService,
            $this->calculateRenewPricingAction(),
        );
    }

    private function pluginBindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= new PluginBindingResolver;
    }

    private function supplierWithRuntimeCredentials(?Supplier $supplier): ?Supplier
    {
        return $supplier instanceof Supplier
            ? $this->pluginBindingResolver()->supplierWithRuntimeCredentials($supplier)
            : null;
    }

    private function serviceBindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->serviceBindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }

    private function suspensionService(): ServiceSuspensionService
    {
        return $this->suspensionService ??= app(ServiceSuspensionService::class);
    }

    private function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->pluginBindingResolver()->serviceProvisionProjection($service, $includeSecrets);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $includeSecrets
            ? $provisionData
            : $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    private function extractPayload(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private function assertUpstreamSuccess(array $response, array $allowedStatuses, string $action, string $providerKey = ''): void
    {
        $status = (int) ($response['status'] ?? $response['code'] ?? $response['status_code'] ?? 200);
        if (in_array($status, $allowedStatuses, true)) {
            return;
        }

        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[上游续费] 返回失败', [
            'action' => $action,
            'status' => $status,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        throw new BusinessException(app(ProviderErrorMapper::class)->toUserMessage($providerKey, $action, $message));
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

    private function sendUnsuspendNotificationIfNeeded(Service $service, int $previousStatus): void
    {
        $config = $this->settingService->getAutomationConfig();
        if (! $config['expire_unsuspend_notify_enabled']) {
            return;
        }

        if (! in_array($previousStatus, [ServiceStatus::SUSPENDED, ServiceStatus::EXPIRED], true) || (int) $service->status !== ServiceStatus::ACTIVE) {
            return;
        }

        $service->loadMissing('user:id,email,nickname');
        $email = trim((string) ($service->user->email ?? ''));
        if ($email === '') {
            return;
        }

        try {
            $this->notificationService->sendTemplateEmail($email, NotificationService::TEMPLATE_SERVICE_RESTORED, [
                'display_name' => (string) ($service->user->display_name ?? '客户'),
                'service_name' => (string) $service->name,
                'expires_at' => $service->expires_at?->format('Y-m-d H:i:s') ?? '-',
            ]);
        } catch (\Throwable $exception) {
            Log::warning('[服务续费] 恢复通知发送失败', [
                'service_id' => $service->id,
                'email' => $email,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
