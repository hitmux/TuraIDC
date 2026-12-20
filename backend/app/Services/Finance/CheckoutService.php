<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\PaymentStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\User;
use App\Services\Order\Concerns\HandlesOrderCalculation;
use App\Services\ProductCatalog\ProductCatalogService;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductFullPathResolver;
use App\Services\System\OperationLogService;
use App\Services\System\SettingService;
use App\Support\Money;
use App\Support\OrderInvoiceNoGenerator;
use App\Support\StockReservation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 账单购买结算服务（Invoice-first Checkout）
 * 直接创建 Invoice，Order 仅作为内部开通投影，不对用户展示为交易主模型。
 */
class CheckoutService
{
    use HandlesOrderCalculation;

    // RANGE_TYPES / OS_TYPES / BILLING_CYCLE_MONTHS / TYPE_FIELD_MAP 已移入 HandlesOrderCalculation Trait

    public function __construct(
        private InvoiceService $invoiceService,
        private PaymentService $paymentService,
        private ProductCatalogService $productCatalogService,
        private CheckoutSecurityService $checkoutSecurityService,
        private CouponService $couponService,
        private OperationLogService $operationLogService,
        private AdminOrderNotificationService $adminOrderNotificationService,
        private ?AgentDiscountService $agentDiscountService = null,
        private ?ProductDisplayNameResolver $productDisplayNameResolver = null,
    ) {}

    /**
     * 创建新购账单
     */
    public function create(int $userId, array $data, array $context = []): Invoice
    {
        $productId = (int) ($data['product_id'] ?? 0);
        $billingCycle = trim((string) ($data['billing_cycle'] ?? ''));
        $quantity = max((int) ($data['quantity'] ?? 1), 1);
        $rawConfig = (array) ($data['config'] ?? []);
        $quoteToken = trim((string) ($data['quote_token'] ?? ''));
        $userCouponId = (int) ($data['user_coupon_id'] ?? 0);
        $idempotencyKey = trim((string) ($context['idempotency_key'] ?? ''));
        $startedAt = microtime(true);

        throw_if($productId <= 0, new BusinessException('商品信息错误'));
        throw_if($billingCycle === '', new BusinessException('计费周期不能为空'));
        throw_if($quantity !== 1, new BusinessException('当前暂不支持一次购买多个服务实例，请分次下单'));
        throw_if($quoteToken === '', new BusinessException('报价凭证已失效，请刷新配置后重试'));
        throw_if($idempotencyKey === '', new BusinessException('请求缺少幂等标识，请刷新页面后重试'));

        $lockKey = 'lock:invoice:create:'.$userId.':'.sha1($idempotencyKey);

        try {
            $invoice = Cache::lock($lockKey, 20)->block(5, function () use (
                $userId,
                $productId,
                $billingCycle,
                $quantity,
                $rawConfig,
                $quoteToken,
                $userCouponId,
                $idempotencyKey,
                $context
            ) {
                $idempotentInvoiceId = $this->checkoutSecurityService->resolveIdempotentInvoiceId($userId, $idempotencyKey)
                    ?: (int) Invoice::query()->where('user_id', $userId)->where('idempotency_key', $idempotencyKey)->value('id');
                if ($idempotentInvoiceId) {
                    $existing = $this->freshCheckoutInvoice($idempotentInvoiceId);
                    if ($existing) {
                        return $existing;
                    }
                }

                // 远端报价和库存读取都必须在本地预留事务之前完成。
                $preflight = $this->inspectBeforeCheckout($productId, $billingCycle, $quantity, $rawConfig);

                return DB::transaction(function () use (
                    $userId,
                    $productId,
                    $billingCycle,
                    $quantity,
                    $quoteToken,
                    $userCouponId,
                    $idempotencyKey,
                    $context,
                    $preflight,
                ) {
                    // 统一锁序：User -> Supplier -> Product -> Coupon -> UserCoupon，避免与取消/付款链路发生 AB-BA 死锁
                    $user = User::query()->lockForUpdate()->findOrFail($userId);
                    $supplierId = (int) ($preflight['binding']['supplier_id'] ?? 0);
                    if ($supplierId > 0) {
                        // 同供应商的多个本地商品可能共享同一份上游库存。只在本地预留阶段互斥。
                        $supplier = Supplier::query()->lockForUpdate()->find($supplierId);
                        throw_if(! $supplier instanceof Supplier || (int) $supplier->status !== 1,
                            new BusinessException('商品的上游供应商不可用，请稍后重试', 50301, 503));
                    }
                    $product = Product::query()->lockForUpdate()->findOrFail($productId);
                    throw_if($product->status !== 1, new BusinessException('产品已下架'));
                    throw_if(
                        $this->checkoutBindingIdentity(StockReservation::lockUpstreamBinding($product), lock: true) !== $preflight['binding'],
                        new BusinessException('商品的上游绑定已变更，请稍后重试', 50301, 503)
                    );
                    throw_if($this->checkoutPricingIdentity($product) !== $preflight['pricing'],
                        new BusinessException('商品价格或选配已更新，请刷新配置后重试'));
                    $product->loadMissing('supplier');
                    // 上游实时库存校验已移到事务外（见 inspectStockBeforeCheckout）。
                    // 它走 strict 模式：不读缓存、直接打上游面板，并把结果回写 products.stock。
                    // 原来在这里执行 = 持着 products 行锁做一次网络往返（最坏 60 秒），
                    // 同一商品的其他用户全部阻塞在这把行锁上，超过
                    // innodb_lock_wait_timeout（默认 50 秒）直接 SQLSTATE 1205 → 下单 500。
                    $this->assertPurchaseRequires($product, $userId);

                    $normalizedConfig = $preflight['config'];
                    $fingerprint = $this->checkoutSecurityService->buildCheckoutFingerprint(
                        $product->id, $billingCycle, $quantity, $normalizedConfig, $userCouponId
                    );

                    $recentInvoiceId = $this->checkoutSecurityService->resolveFingerprintInvoiceId($userId, $fingerprint);
                    if ($recentInvoiceId) {
                        $recent = $this->freshCheckoutInvoice($recentInvoiceId);
                        if ($recent instanceof Invoice && $this->isReusableByFingerprint($recent)) {
                            $this->checkoutSecurityService->rememberCreatedInvoice($userId, $idempotencyKey, $fingerprint, (int) $recent->id);

                            return $recent;
                        }
                    }

                    // DB 层幂等兜底：volatile 缓存映射只有 15 分钟 TTL，驱逐/重启后同一幂等键的
                    // 重试仍必须复用既有账单，不能重复建单扣费。invoices 上有
                    // (user_id, idempotency_key) 唯一索引兜住并发极端场景：后到者撞索引回滚，
                    // 重试即命中这里。幂等键仅在开放 API 下单时非空。
                    if ($idempotencyKey !== '') {
                        $idempotentInvoiceId = (int) (Invoice::query()
                            ->where('user_id', $userId)
                            ->where('idempotency_key', $idempotencyKey)
                            ->value('id') ?? 0);
                        if ($idempotentInvoiceId > 0) {
                            $idempotentInvoice = $this->freshCheckoutInvoice($idempotentInvoiceId);
                            if ($idempotentInvoice) {
                                $this->checkoutSecurityService->rememberCreatedInvoice($userId, $idempotencyKey, $fingerprint, $idempotentInvoiceId);

                                return $idempotentInvoice;
                            }
                        }
                    }

                    $quote = $preflight['quote'];
                    $originalAmount = (float) ($quote['total_amount'] ?? 0);
                    $agentPricing = ($this->agentDiscountService ?? new AgentDiscountService)->apply($product, $user, $originalAmount);
                    $amount = (float) $agentPricing['discounted_amount'];
                    $agentPricing['agent_amount'] = $amount;
                    $quote['original_total_amount'] = $this->formatAmount($originalAmount);
                    $quote['discount_kind'] = (string) ($agentPricing['discount_kind'] ?? '');
                    $quote['agent_discount_rate'] = $this->formatAmount($agentPricing['discount_rate']);
                    $quote['agent_discount_amount'] = $this->formatAmount($agentPricing['discount_amount']);
                    $quote['agent_amount'] = $this->formatAmount($amount);
                    $quote['cost_amount'] = $this->formatAmount($agentPricing['cost_amount']);
                    $quote['agent_group_id'] = $agentPricing['agent_group_id'];
                    $quote['agent_group_name'] = $agentPricing['agent_group_name'];
                    $quote['customer_group_id'] = $agentPricing['customer_group_id'] ?? null;
                    $quote['customer_group_name'] = $agentPricing['customer_group_name'] ?? null;
                    $quote['product_discount_group_id'] = $agentPricing['product_discount_group_id'];
                    $quote['cost_rate'] = $this->formatAmount($agentPricing['cost_rate']);
                    $configPricingSnapshot = $preflight['pricing_snapshot'];
                    $displayNamePayload = $this->resolveProductDisplayNameResolver()->resolveForProduct($product, $normalizedConfig);
                    $productDisplayName = $this->resolveCheckoutProductDisplayName($displayNamePayload);
                    $invoiceConfigSnapshot = $this->withProductDisplaySnapshot($product, $normalizedConfig, $productDisplayName);
                    // 预扣库存并把实际预扣量写入快照：取消/退款侧（StockReservation::restore）
                    // 按该记录精确回补，避免对未预扣订单（库存 0 或 -1 无上限）误加库存
                    if (is_int($preflight['remote_stock']) && $preflight['remote_stock'] >= 0 && $supplierId > 0) {
                        $aliasIds = ProductUpstreamBinding::query()
                            ->where('upstream_product_id', $preflight['binding']['upstream_product_id'])
                            ->whereHas('supplierPluginBinding', fn ($query) => $query->where('supplier_id', $supplierId))
                            ->distinct()
                            ->pluck('product_id')
                            ->map(fn ($id): int => (int) $id)
                            ->all();
                        $reserved = array_sum(StockReservation::openQuantities($aliasIds));
                        throw_if($quantity > $preflight['remote_stock'] - $reserved, new BusinessException('该商品库存不足，无法继续下单'));
                    }
                    $invoiceConfigSnapshot['stock_reserved'] = StockReservation::reserve($product, $quantity);
                    $invoiceConfigSnapshot['stock_unlimited_at_reserve'] = (int) $product->stock === -1;
                    throw_if($amount <= 0, new BusinessException('无效的计费周期'));

                    $couponPayload = $this->couponService->reserveOwnedCouponForInvoice(
                        $userCouponId, $userId, $product, $billingCycle, $amount, InvoiceType::NEW_PURCHASE
                    );
                    $discountAmount = (float) ($couponPayload['discount_amount'] ?? 0);
                    $payableAmount = self::payableAmount($amount, $discountAmount, (float) $agentPricing['cost_amount']);

                    $this->checkoutSecurityService->assertQuoteToken(
                        $quoteToken, $product->id, $billingCycle, $quantity, $normalizedConfig,
                        $this->formatAmount($amount), $this->formatAmount($payableAmount),
                        $couponPayload['user_coupon_id'] ?? $userCouponId,
                        $agentPricing,
                        $userId
                    );

                    $invoice = Invoice::query()->create([
                        'invoice_no' => Invoice::generateInvoiceNo(),
                        'user_id' => $userId,
                        'product_id' => $product->id,
                        'product_spec_snapshot' => $productDisplayName,
                        'product_type_snapshot' => (string) $product->product_type,
                        'coupon_id' => $couponPayload['id'] ?? null,
                        'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
                        'coupon_code' => $couponPayload['code'] ?? null,
                        'type' => InvoiceType::NEW_PURCHASE,
                        'amount' => $payableAmount,
                        'discount' => $discountAmount,
                        'billing_cycle' => $billingCycle,
                        'quantity' => $quantity,
                        'config_snapshot' => $invoiceConfigSnapshot,
                        'config_pricing_snapshot' => $configPricingSnapshot,
                        'coupon_snapshot' => $couponPayload,
                        'status' => InvoiceStatus::UNPAID,
                        'due_date' => now()->addDays(7),
                        'trace_id' => (string) ($context['trace_id'] ?? ''),
                        'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    ]);
                    $this->invoiceService->syncProjection($invoice);

                    // 创建 shadow Order 记录：不对用户展示，仅供上游开通链路使用。
                    // Invoice 是用户侧唯一业务凭证；Order 是内部基础设施。
                    $this->createShadowOrderForInvoice(
                        $invoice,
                        $userId,
                        $product,
                        $billingCycle,
                        $quantity,
                        $invoiceConfigSnapshot,
                        $configPricingSnapshot,
                        $productDisplayName,
                        $amount,
                        $discountAmount,
                        $payableAmount,
                        $couponPayload
                    );

                    // 库存预扣已由 StockReservation::reserve 完成并写入快照（见上方）
                    $this->checkoutSecurityService->rememberCreatedInvoice(
                        $userId, $idempotencyKey, $fingerprint, (int) $invoice->id
                    );

                    $this->operationLogService->write(
                        userId: $userId,
                        userType: 'client',
                        action: 'invoice.create',
                        module: 'invoice',
                        targetId: (int) $invoice->id,
                        detail: [
                            'invoice_no' => (string) $invoice->invoice_no,
                            'product_id' => (int) $product->id,
                            'product_name' => $productDisplayName,
                            'product_full_path' => (string) ($invoiceConfigSnapshot['product_full_path'] ?? ''),
                            'billing_cycle' => $billingCycle,
                            'quantity' => $quantity,
                            'amount' => $this->formatAmount($amount),
                            'discount' => $this->formatAmount($discountAmount),
                            'coupon_code' => (string) ($couponPayload['code'] ?? ''),
                            'quote_token_hash' => substr(hash('sha256', $quoteToken), 0, 16),
                            'idempotency_key_hash' => substr(hash('sha256', $idempotencyKey), 0, 16),
                            'trace_id' => (string) ($context['trace_id'] ?? ''),
                        ],
                        ipAddress: (string) ($context['ip_address'] ?? ''),
                    );

                    return $invoice->load('product');
                }, 3);
            });

            if ($invoice instanceof Invoice && $invoice->wasRecentlyCreated) {
                // 使用 invoice-only 通知通道
                $this->adminOrderNotificationService->notifyInvoicePaidAfterResponse($invoice);
            }

            $this->safeLog('info', '[购买链路] 下单耗时', [
                'result' => $invoice->wasRecentlyCreated ? 'created' : 'reused',
                'user_id' => $userId,
                'product_id' => $productId,
                'invoice_id' => (int) $invoice->id,
                'invoice_no' => (string) $invoice->invoice_no,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            return $invoice;
        } catch (LockTimeoutException) {
            throw new BusinessException('订单正在处理中，请勿重复提交');
        } catch (QueryException $exception) {
            // 幂等键撞唯一索引：上面按键查到账单但它已作废（freshCheckoutInvoice 返回 null），
            // 于是仍拿同一个 idempotency_key 插入，撞 invoices_user_idempotency_key_unique。
            // 事务已回滚，这里按 (user_id, idempotency_key) 再查一次，避免把可恢复冲突变成 500。
            if ($this->isIdempotencyKeyConflict($exception)) {
                return $this->reuseInvoiceOnIdempotencyKeyConflict($userId, $idempotencyKey);
            }

            throw $exception;
        }
    }

    public static function payableAmount(float $subtotal, float $discount, float $cost): float
    {
        $payable = max(Money::subtract($subtotal, $discount), 0.0);
        throw_if($payable < Money::round($cost), new BusinessException('当前优惠无法与此商品价格叠加'));

        return $payable;
    }

    /**
     * 取消账单（未支付的用户端取消）
     */
    public function cancel(Invoice $invoice, array $context = []): Invoice
    {
        $lockKey = "lock:pay:invoice:{$invoice->id}";

        try {
            $updatedInvoice = Cache::lock($lockKey, 20)->block(5, function () use ($invoice, $context) {
                return DB::transaction(function () use ($invoice, $context) {
                    // 统一锁序：Invoice -> Order -> Payment -> User -> Product -> Coupon/UserCoupon
                    $lockedInvoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                    throw_if(
                        ! in_array((int) $lockedInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true),
                        new BusinessException('当前账单状态不支持取消')
                    );

                    throw_if(
                        $lockedInvoice->requiresPaymentReconciliation(),
                        new BusinessException('历史交易仍在对账，暂不能取消账单')
                    );

                    $linkedOrder = $lockedInvoice->order_id
                        ? Order::query()->lockForUpdate()->find((int) $lockedInvoice->order_id)
                        : null;

                    $pendingPayments = Payment::query()
                        ->where('invoice_id', $lockedInvoice->id)
                        ->where('status', PaymentStatus::PENDING)
                        ->lockForUpdate()
                        ->get();

                    foreach ($pendingPayments as $pending) {
                        if ($this->paymentService->restoreReservedMixBalance($pending, [
                            'trace_id' => (string) ($context['trace_id'] ?? ''),
                            'closed_reason' => 'invoice_cancelled',
                        ])) {
                            continue;
                        }

                        $callbackRaw = (array) ($pending->callback_raw ?? []);
                        $callbackRaw['closed_reason'] = 'invoice_cancelled';
                        $callbackRaw['closed_by'] = (string) ($context['actor_type'] ?? 'system');
                        $callbackRaw['trace_id'] = (string) ($context['trace_id'] ?? '');

                        $pending->forceFill([
                            'status' => PaymentStatus::FAILED,
                            'callback_raw' => $callbackRaw,
                        ])->save();
                        $this->paymentService->syncProjection($pending);
                    }

                    $lockedInvoice->forceFill(['status' => InvoiceStatus::CANCELLED])->save();

                    $wasInFlight = false;
                    if ($linkedOrder instanceof Order && (int) $linkedOrder->status === OrderStatus::PENDING) {
                        $wasInFlight = StockReservation::countsAsOpen($linkedOrder, (int) $lockedInvoice->product_id);
                        $linkedOrder->forceFill(['status' => OrderStatus::CANCELLED])->save();
                    }

                    // 新购账单取消时按快照精确回补库存（先 Product 后 Coupon/UserCoupon）
                    if (in_array((string) $lockedInvoice->type, [InvoiceType::NEW_PURCHASE, 'normal'], true) && $lockedInvoice->product_id) {
                        $product = Product::query()->lockForUpdate()->find($lockedInvoice->product_id);
                        if ($product instanceof Product) {
                            StockReservation::restore($product, $lockedInvoice->config_snapshot, (int) ($lockedInvoice->quantity ?? 1), $wasInFlight);
                        }
                    }

                    $this->couponService->releaseInvoiceCoupon($lockedInvoice);

                    return $lockedInvoice->fresh(['user:id,email,nickname', 'product', 'service']) ?? $lockedInvoice;
                }, 3);
            });
        } catch (LockTimeoutException) {
            throw new BusinessException('账单正在处理中，请稍后重试');
        }

        $actorType = trim((string) ($context['actor_type'] ?? 'system')) ?: 'system';
        $actorUserId = isset($context['actor_user_id']) ? (int) ($context['actor_user_id'] ?? 0) : 0;
        if ($actorType === 'client' && $actorUserId <= 0) {
            $actorUserId = (int) $updatedInvoice->user_id;
        }

        $this->operationLogService->write(
            userId: $actorUserId > 0 ? $actorUserId : null,
            userType: $actorType,
            action: 'invoice.cancel',
            module: 'invoice',
            targetId: (int) $updatedInvoice->id,
            detail: [
                'invoice_no' => (string) $updatedInvoice->invoice_no,
                'invoice_type' => (string) $updatedInvoice->type,
                'product_id' => (int) ($updatedInvoice->product_id ?? 0),
                'actor_name' => (string) ($context['actor_name'] ?? ''),
                'reason' => (string) ($context['reason'] ?? ''),
                'trace_id' => (string) ($context['trace_id'] ?? ''),
            ],
            ipAddress: ($context['ip_address'] ?? null) ? (string) $context['ip_address'] : null,
        );

        return $updatedInvoice;
    }

    public function cancelExpiredUnpaidInvoice(Invoice $invoice, array $context = []): Invoice
    {
        $freshInvoice = $invoice->fresh() ?? $invoice;

        if (! in_array((int) $freshInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return $freshInvoice;
        }

        if (! $this->checkoutSecurityService->invoiceAutoCancellationExpired($freshInvoice)) {
            return $freshInvoice;
        }

        return $this->cancel($freshInvoice, array_merge([
            'actor_type' => 'system',
            'actor_name' => 'payment-window-expired',
            'reason' => 'payment_window_expired',
        ], $context));
    }

    public function cancelExpiredUnpaidInvoicesForUser(int $userId, array $context = []): int
    {
        if (! app(SettingService::class)->pendingOrderCleanupEnabled()) {
            return 0;
        }

        $threshold = now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds());
        $invoices = Invoice::query()
            ->where('user_id', $userId)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
            ->where('created_at', '<=', $threshold)
            ->get();

        $count = 0;

        foreach ($invoices as $invoice) {
            $updated = $this->cancelExpiredUnpaidInvoice($invoice, $context);
            if ((int) $updated->status === InvoiceStatus::CANCELLED) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 为账单创建影子 Order 记录：仅内部使用，不对用户展示。
     * 目的是让原本依赖 Order 的上游开通链路、优惠券统计、退款等逻辑继续工作。
     *
     * @param  array<string,mixed>  $couponPayload
     * @param  array<string,mixed>  $configSnapshot
     * @param  array<string,mixed>  $configPricingSnapshot
     */
    private function createShadowOrderForInvoice(
        Invoice $invoice,
        int $userId,
        Product $product,
        string $billingCycle,
        int $quantity,
        array $configSnapshot,
        array $configPricingSnapshot,
        string $productDisplayName,
        float $amount,
        float $discountAmount,
        float $payableAmount,
        ?array $couponPayload,
    ): Order {
        $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $invoice->invoice_no)
            ?? Order::generateOrderNo();

        $order = Order::query()->create([
            'order_no' => $orderNo,
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => $userId,
            'product_id' => $product->id,
            'product_spec_snapshot' => $productDisplayName,
            'product_type_snapshot' => (string) $product->product_type,
            'type' => OrderType::NEW,
            'coupon_id' => $couponPayload['id'] ?? null,
            'user_coupon_id' => $couponPayload['user_coupon_id'] ?? null,
            'coupon_code' => $couponPayload['code'] ?? null,
            'amount' => $payableAmount,
            'discount' => $discountAmount,
            'paid_amount' => 0,
            'billing_cycle' => $billingCycle,
            'quantity' => $quantity,
            'config_snapshot' => $configSnapshot,
            'config_pricing_snapshot' => $configPricingSnapshot,
            'coupon_snapshot' => $couponPayload,
            'status' => OrderStatus::PENDING,
        ]);

        // 双向绑定
        $invoice->forceFill(['order_id' => $order->id])->save();

        return $order;
    }

    /**
     * @param  array<string, mixed>  $displayNamePayload
     */
    private function resolveCheckoutProductDisplayName(array $displayNamePayload): string
    {
        foreach (['combined_display_name', 'product_spec_display', 'product_display_name'] as $key) {
            $value = trim((string) ($displayNamePayload[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function inspectBeforeCheckout(int $productId, string $billingCycle, int $quantity, array $rawConfig): array
    {
        $product = Product::query()->with('supplier')->find($productId);

        if (! $product instanceof Product) {
            throw new BusinessException('产品不存在或已下架');
        }

        throw_if($product->status !== 1, new BusinessException('产品已下架'));

        $binding = StockReservation::upstreamBinding($product);
        $binding?->loadMissing('supplierPluginBinding.supplier');
        $identity = $this->checkoutBindingIdentity($binding);
        if ($binding !== null) {
            $supplierBinding = $binding->supplierPluginBinding;
            $supplier = $supplierBinding instanceof SupplierPluginBinding ? $supplierBinding->supplier : null;
            throw_if(
                $identity['status'] !== 1 || $identity['supplier_status'] !== 1
                    || $identity['provider_key'] !== $identity['supplier_provider_key']
                    || ! $supplier instanceof Supplier
                    || (int) $supplier->status !== 1,
                new BusinessException('商品缺少可用的上游绑定，请联系管理员', 50301, 503));
            $product->setRelation('upstreamBindings', new Collection([$binding]));
        }

        // 同一次上游选配报价用于应收计算与账单明细。
        $pricing = $this->checkoutPricingIdentity($product);
        $config = $this->normalizeConfig($product, $rawConfig);
        $baseAmount = (float) $product->getPriceByBillingCycle($billingCycle);
        $upstreamQuote = $this->resolveUpstreamConfigQuote($product, $config, $billingCycle);
        $quote = $this->composeQuote($product, $billingCycle, $config, $quantity, $baseAmount, $upstreamQuote);
        $pricingSnapshot = $this->composeConfigPricingSnapshot($product, $billingCycle, $config, $quantity, $upstreamQuote);
        $this->productCatalogService->assertProductCanBeProvisioned($product, $quantity);

        return [
            'binding' => $identity,
            'pricing' => $pricing,
            'config' => $config,
            'quote' => $quote,
            'pricing_snapshot' => $pricingSnapshot,
            'remote_stock' => $product->getAttribute('checked_remote_stock'),
        ];
    }

    private function checkoutPricingIdentity(Product $product): array
    {
        return [
            $product->getRawOriginal('pricing'),
            $product->getRawOriginal('config_options'),
            $product->getRawOriginal('setup_fee'),
        ];
    }

    private function checkoutBindingIdentity(?ProductUpstreamBinding $binding, bool $lock = false): ?array
    {
        if ($binding === null) {
            return null;
        }

        $supplierBinding = $lock
            ? $binding->supplierPluginBinding()->lockForUpdate()->first()
            : $binding->supplierPluginBinding;
        $supplierBinding = $supplierBinding instanceof SupplierPluginBinding ? $supplierBinding : null;

        return [
            'id' => (int) $binding->id,
            'status' => (int) $binding->status,
            'provider_key' => (string) $binding->provider_key,
            'upstream_product_id' => (string) $binding->upstream_product_id,
            'supplier_binding_id' => (int) $binding->supplier_plugin_binding_id,
            'supplier_id' => (int) ($supplierBinding !== null ? $supplierBinding->supplier_id : 0),
            'supplier_status' => (int) ($supplierBinding !== null ? $supplierBinding->status : 0),
            'supplier_provider_key' => (string) ($supplierBinding !== null ? $supplierBinding->provider_key : ''),
            'supplier_base_url' => (string) ($supplierBinding !== null ? $supplierBinding->base_url : ''),
            'supplier_account_name' => (string) ($supplierBinding !== null ? $supplierBinding->account_name : ''),
        ];
    }

    /**
     * 商品级附加要求：只有配了 purchase_requires 的商品才成立，与账户级策略是叠加关系（两者都要满足）。
     * 账户级要求（实名 / 手机号 / 邮箱是否强制）见 App\Services\Auth\AccountPolicyService，
     * 由下单入口统一断言，这里不要重复实现。
     */
    private function assertPurchaseRequires(Product $product, int $userId): void
    {
        $requires = (array) ($product->purchase_requires ?? []);

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        if (! empty($requires['require_verification'])) {
            throw_if(
                ! $user->hasCompletedVerification(),
                new BusinessException('该商品需要实名认证后才能购买，请先完成实名认证', 40301)
            );
        }

        if (! empty($requires['require_phone'])) {
            throw_if(
                empty(trim((string) ($user->phone ?? ''))),
                new BusinessException('该商品需要绑定手机号后才能购买，请先添加手机号', 40302)
            );
        }
    }

    private function freshCheckoutInvoice(int $invoiceId): ?Invoice
    {
        return Invoice::query()
            ->with(['product:id,product_type,service_type_code,product_group_id,config_options,purchase_requires', 'service'])
            ->where('status', '!=', InvoiceStatus::CANCELLED)
            ->find($invoiceId);
    }

    /**
     * 指纹去重只复用「仍可支付」的账单：未付/逾期且支付窗口未过期。
     * 已支付、已退款、已取消的账单代表一次已经完成的交易，复用会把旧账单当作新下单结果
     * 返回，用户会以为自己又买了一台，实际没有新服务。
     */
    private function isReusableByFingerprint(Invoice $invoice): bool
    {
        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return false;
        }

        return ! $this->checkoutSecurityService->isPaymentSessionExpired($invoice);
    }

    private function isIdempotencyKeyConflict(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'invoices_user_idempotency_key_unique')) {
            return true;
        }

        // SQLite 等驱动只给列名：UNIQUE constraint failed: invoices.user_id, invoices.idempotency_key
        return str_contains($message, 'invoices')
            && str_contains($message, 'idempotency_key')
            && str_contains(strtolower($message), 'unique');
    }

    private function reuseInvoiceOnIdempotencyKeyConflict(int $userId, string $idempotencyKey): Invoice
    {
        $conflictInvoiceId = (int) (Invoice::query()
            ->where('user_id', $userId)
            ->where('idempotency_key', $idempotencyKey)
            ->value('id') ?? 0);

        $conflictInvoice = $conflictInvoiceId > 0 ? $this->freshCheckoutInvoice($conflictInvoiceId) : null;
        if ($conflictInvoice instanceof Invoice) {
            $this->safeLog('warning', '[购买链路] 幂等键冲突后复用既有账单', [
                'user_id' => $userId,
                'invoice_id' => (int) $conflictInvoice->id,
                'idempotency_key_hash' => substr(hash('sha256', $idempotencyKey), 0, 16),
            ]);

            return $conflictInvoice;
        }

        // 同键账单已作废（或查不到）：不能继续用这个键建单，给用户明确的重下单指引。
        throw new BusinessException('该次下单已作废，请重新下单');
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function resolveProductDisplayNameResolver(): ProductDisplayNameResolver
    {
        return $this->productDisplayNameResolver ??= new ProductDisplayNameResolver;
    }

    private function withProductDisplaySnapshot(Product $product, array $configSnapshot, string $productDisplayName): array
    {
        return array_merge(
            $configSnapshot,
            (new ProductFullPathResolver($this->resolveProductDisplayNameResolver()))
                ->snapshotForProduct($product, $productDisplayName, $configSnapshot)
        );
    }

    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (\Throwable) {
        }
    }
}
