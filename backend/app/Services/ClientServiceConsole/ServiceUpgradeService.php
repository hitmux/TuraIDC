<?php

declare(strict_types=1);

namespace App\Services\ClientServiceConsole;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Exceptions\UpstreamStockShortageException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Services\ProductCatalog\ProductSyncService;
use App\Services\System\OperationLogService;
use App\Support\OrderInvoiceNoGenerator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ServiceUpgradeService
{
    private const ORDER_KIND = 'host_upgrade';

    private const UPGRADE_ATTEMPT_ACTION = 'upgrade';

    private readonly PluginBindingResolver $bindingResolver;

    public function __construct(
        private readonly ServiceDetailService $detailService,
        private readonly InvoiceService $invoiceService,
        private readonly OperationLogService $operationLogService,
        ?PluginBindingResolver $bindingResolver = null,
        private ?ServiceUpstreamBindingWriter $serviceBindingWriter = null,
    ) {
        $this->bindingResolver = $bindingResolver ?? new PluginBindingResolver;
    }

    public function previewForUser(User $user, int $serviceId): array
    {
        $service = $this->detailService->findUserService($user, $serviceId, ['product.supplier']);
        $this->assertNotTrialService($service);
        [$catalog, $supplier, $hostId, $jwt] = $this->detailService->resolveUpstreamContext($service);

        $response = $catalog->getHostUpgradeOptions($supplier, $hostId, $jwt);
        $this->detailService->assertSuccess($response, '读取产品升降级选项');
        $payload = $this->detailService->extractPayload($response);

        return [
            'service_id' => (int) $service->id,
            'service_name' => (string) $service->name,
            'upstream_host_id' => $hostId,
            'options' => $payload,
        ];
    }

    public function quoteForUser(User $user, int $serviceId, array $selection): array
    {
        $service = $this->detailService->findUserService($user, $serviceId, ['product.supplier']);
        $this->assertNotTrialService($service);
        [$catalog, $supplier, $hostId, $jwt] = $this->detailService->resolveUpstreamContext($service);

        $productId = (int) ($selection['product_id'] ?? 0);
        $billingCycle = trim((string) ($selection['billing_cycle'] ?? ''));
        throw_if($productId <= 0, new BusinessException('请选择目标商品', 42200));
        throw_if($billingCycle === '', new BusinessException('请选择目标周期', 42200));

        $response = $catalog->previewHostUpgrade($supplier, $hostId, $productId, $billingCycle, $jwt);
        $this->detailService->assertSuccess($response, '预览产品升降级');
        $payload = $this->detailService->extractPayload($response);

        return [
            'service_id' => (int) $service->id,
            'service_name' => (string) $service->name,
            'upstream_host_id' => $hostId,
            'product_id' => $productId,
            'billing_cycle' => $billingCycle,
            'quote' => $payload,
        ];
    }

    public function createInvoiceForUser(User $user, int $serviceId, array $selection, array $context = []): Invoice
    {
        $service = $this->detailService->findUserService($user, $serviceId, ['product.supplier', 'product']);
        $this->assertNotTrialService($service);
        $product = $service->product;
        if (! $product instanceof Product) {
            throw new BusinessException('服务关联商品不存在，无法创建升降级账单');
        }

        throw_if((int) $service->status !== ServiceStatus::ACTIVE, new BusinessException('仅已开通状态的实例支持产品升降级', 42200));

        $quote = $this->quoteForUser($user, $serviceId, $selection);
        $quotePayload = is_array($quote['quote'] ?? null) ? $quote['quote'] : [];
        if (! array_key_exists('amount_total', $quotePayload) || ! is_numeric($quotePayload['amount_total'])) {
            throw new BusinessException('上游未返回有效的升降级报价金额，请稍后重试', 42200);
        }
        $rawAmount = (float) $quotePayload['amount_total'];
        // 差价是负数意味着目标配置更便宜：上游不退差价，账面上也不该出现负金额账单
        // （负金额会被支付链路算成「无需支付」并直接置为已付，等于白送一次降配）
        throw_if($rawAmount < 0, new BusinessException('目标配置低于当前配置，升级不支持退还差价；降级请联系客服处理'));
        $amount = number_format($rawAmount, 2, '.', '');
        throw_if((float) $amount <= 0, new BusinessException('升降级差价必须至少为 0.01 元'));
        $productId = (int) $quote['product_id'];
        $billingCycle = (string) $quote['billing_cycle'];
        $promoCode = trim((string) ($selection['promo_code'] ?? ''));

        $invoice = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $result = DB::transaction(function () use ($user, $service, $product, $context, $quote, $quotePayload, $productId, $billingCycle, $promoCode, $amount): array {
                $lockedService = Service::query()->lockForUpdate()->find((int) $service->id);
                if (! $lockedService instanceof Service) {
                    throw new BusinessException('服务不存在，无法创建升降级账单', 40400);
                }
                $this->assertNotTrialService($lockedService);
                throw_if((int) $lockedService->status !== ServiceStatus::ACTIVE, new BusinessException('仅已开通状态的实例支持产品升降级', 42200));

                $this->assertNoPaidUnfulfilledUpgradeInvoice($lockedService);

                $existingInvoice = Invoice::query()
                    ->where('user_id', (int) $user->id)
                    ->where('service_id', (int) $lockedService->id)
                    ->where('type', OrderType::UPGRADE)
                    ->where('status', InvoiceStatus::UNPAID)
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();

                if ($existingInvoice instanceof Invoice) {
                    $sameKind = (string) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.kind', '') === self::ORDER_KIND;
                    $sameProduct = (int) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.product_id', 0) === $productId;
                    $sameCycle = (string) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.billing_cycle', '') === $billingCycle;
                    $samePromo = (string) data_get($existingInvoice->config_pricing_snapshot ?? [], 'meta.promo_code', '') === $promoCode;
                    $sameAmount = round((float) ($existingInvoice->amount ?? 0), 2) === round((float) $amount, 2);

                    if ($sameKind && $sameProduct && $sameCycle && $samePromo && $sameAmount) {
                        $existingInvoice->loadMissing('order');
                        if (! $existingInvoice->order instanceof Order) {
                            $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($product);
                            $productSpecDisplay = (string) ($existingInvoice->product_spec_snapshot ?: ($displayPayload['product_spec_display'] ?? ''));
                            $this->createHostUpgradeOrderForInvoice($existingInvoice, $lockedService, $product, $productSpecDisplay);
                        }

                        return [
                            'action' => 'ready',
                            'invoice' => $existingInvoice->fresh(['product', 'service', 'order'])
                                ?? $existingInvoice->loadMissing(['product', 'service', 'order']),
                        ];
                    }

                    return [
                        'action' => 'cancel',
                        'invoice_id' => (int) $existingInvoice->id,
                    ];
                }

                $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($product);
                $productSpecDisplay = (string) $displayPayload['product_spec_display'];

                $created = Invoice::query()->create([
                    'invoice_no' => Invoice::generateInvoiceNo(),
                    'user_id' => (int) $lockedService->user_id,
                    'product_id' => (int) $product->id,
                    'product_spec_snapshot' => $productSpecDisplay,
                    'product_type_snapshot' => (string) $product->product_type,
                    'service_id' => (int) $lockedService->id,
                    'type' => OrderType::UPGRADE,
                    'amount' => $amount,
                    'discount' => '0.00',
                    'paid_amount' => '0.00',
                    'billing_cycle' => $billingCycle,
                    'quantity' => 1,
                    'config_snapshot' => [
                        'upgrade_product_id' => $productId,
                        'billing_cycle' => $billingCycle,
                    ],
                    'config_pricing_snapshot' => [
                        'base_amount' => '0.00',
                        'config_amount' => $amount,
                        'setup_fee' => '0.00',
                        'items' => [[
                            'field' => 'upgrade_product_id',
                            'label' => '升降级商品',
                            'value_label' => (string) ($quotePayload['name'] ?? $productId),
                            'amount' => $amount,
                        ]],
                        'meta' => [
                            'kind' => self::ORDER_KIND,
                            'mode' => 'host_upgrade',
                            'product_id' => $productId,
                            'billing_cycle' => $billingCycle,
                            'promo_code' => $promoCode,
                            'upstream_host_id' => (int) ($quote['upstream_host_id'] ?? 0),
                            'quote' => $quotePayload,
                        ],
                    ],
                    'status' => InvoiceStatus::UNPAID,
                    'due_date' => now()->addDays(7),
                    'trace_id' => (string) ($context['trace_id'] ?? ''),
                ]);

                $this->invoiceService->syncProjection($created);
                $this->createHostUpgradeOrderForInvoice($created, $lockedService, $product, $productSpecDisplay);

                return [
                    'action' => 'ready',
                    'invoice' => $created->load(['product', 'service', 'order']),
                ];
            });

            if ($result['action'] === 'ready') {
                $invoice = $result['invoice'];
                break;
            }

            $cancelInvoiceId = (int) $result['invoice_id'];
            if ($cancelInvoiceId > 0) {
                $toCancel = Invoice::query()->find($cancelInvoiceId);
                if ($toCancel instanceof Invoice && (int) $toCancel->status === InvoiceStatus::UNPAID) {
                    app(CheckoutService::class)->cancel($toCancel, array_merge($context, [
                        'actor_type' => (string) ($context['actor_type'] ?? 'system'),
                        'actor_user_id' => (int) ($context['actor_user_id'] ?? $user->id),
                        'actor_name' => (string) ($context['actor_name'] ?? ($user->email ?? 'system')),
                        'reason' => 'host_upgrade_invoice_replaced',
                    ]));
                }
            }
        }

        if (! $invoice instanceof Invoice) {
            throw new BusinessException('升降级账单状态正在变更，请稍后重试', 40900);
        }

        $this->operationLogService->writeServiceConsoleLog($service, 'service.console.host_upgrade.invoice.create', [
            'category' => 'upgrade',
            'summary' => '创建产品升降级账单',
            'amount' => $amount,
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) $invoice->invoice_no,
            'order_id' => (int) ($invoice->order_id ?? 0),
            'target_product_id' => $productId,
            'billing_cycle' => $billingCycle,
            'promo_code' => $promoCode,
        ], $context);

        return $invoice;
    }

    /**
     * 为历史或异常缺失内部 Order 的主机升降级账单恢复履约投影。
     *
     * 正常创建路径在同一事务内已创建 Order；此方法只承担旧未付账单
     * 或支付回调竞争窗口的保护，不能把 invoice-only 语义扩展到其他账单类型。
     */
    public function ensureHostUpgradeOrderForInvoice(Invoice $invoice): ?Order
    {
        if ((string) data_get($invoice->config_pricing_snapshot ?? [], 'meta.kind', '') !== self::ORDER_KIND) {
            return null;
        }

        $invoice->loadMissing(['order', 'service', 'product']);
        if ($invoice->order instanceof Order) {
            return $invoice->order;
        }

        if (! in_array((int) $invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::PAID], true)) {
            return null;
        }

        $service = $invoice->service;
        if (! $service instanceof Service) {
            $this->logMissingHostUpgradeOrderContext($invoice);

            return null;
        }

        $product = $invoice->product;
        if (! $product instanceof Product) {
            $product = $service->product;
        }

        if (! $product instanceof Product) {
            $this->logMissingHostUpgradeOrderContext($invoice);

            return null;
        }

        return DB::transaction(function () use ($invoice, $service, $product): ?Order {
            $lockedInvoice = Invoice::query()
                ->lockForUpdate()
                ->with('order')
                ->find((int) $invoice->id);

            if (! $lockedInvoice instanceof Invoice) {
                return null;
            }

            if ($lockedInvoice->order instanceof Order) {
                return $lockedInvoice->order;
            }

            if ((string) data_get($lockedInvoice->config_pricing_snapshot ?? [], 'meta.kind', '') !== self::ORDER_KIND
                || ! in_array((int) $lockedInvoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::PAID], true)) {
                return null;
            }

            $displayPayload = (new ProductDisplayNameResolver)->resolveForProduct($product);
            $productSpecDisplay = (string) ($lockedInvoice->product_spec_snapshot
                ?: $displayPayload['product_spec_display']);

            return $this->createHostUpgradeOrderForInvoice($lockedInvoice, $service, $product, $productSpecDisplay);
        });
    }

    private function createHostUpgradeOrderForInvoice(
        Invoice $invoice,
        Service $service,
        Product $product,
        string $productSpecDisplay,
    ): Order {
        $orderNo = OrderInvoiceNoGenerator::deriveOrderNoFromInvoiceNo((string) $invoice->invoice_no)
            ?? Order::generateOrderNo();

        $order = Order::query()->create([
            'order_no' => $orderNo,
            'projection_type' => Order::PROJECTION_TYPE_PROVISIONING,
            'user_id' => (int) $invoice->user_id,
            'product_id' => (int) $product->id,
            'product_spec_snapshot' => $productSpecDisplay,
            'product_type_snapshot' => (string) $product->product_type,
            'service_id' => (int) $service->id,
            'type' => OrderType::UPGRADE,
            'amount' => (string) $invoice->amount,
            'discount' => (string) ($invoice->discount ?? '0.00'),
            'paid_amount' => (string) ($invoice->paid_amount ?? '0.00'),
            'billing_cycle' => (string) ($invoice->billing_cycle ?: 'one_time'),
            'quantity' => 1,
            'config_snapshot' => (array) ($invoice->config_snapshot ?? []),
            'config_pricing_snapshot' => (array) ($invoice->config_pricing_snapshot ?? []),
            'coupon_snapshot' => (array) ($invoice->coupon_snapshot ?? []),
            'status' => (int) $invoice->status === InvoiceStatus::PAID ? OrderStatus::PAID : OrderStatus::PENDING,
            'paid_at' => $invoice->paid_at,
            'trace_id' => (string) ($invoice->trace_id ?? ''),
        ]);

        $invoice->forceFill(['order_id' => (int) $order->id])->save();

        return $order;
    }

    private function logMissingHostUpgradeOrderContext(Invoice $invoice): void
    {
        Log::error('[产品升降级] 无法恢复履约订单，账单缺少服务或商品', [
            'invoice_id' => (int) $invoice->id,
            'invoice_no' => (string) $invoice->invoice_no,
            'service_id' => (int) ($invoice->service_id ?? 0),
            'product_id' => (int) ($invoice->product_id ?? 0),
            'trace_id' => (string) ($invoice->trace_id ?? ''),
        ]);
    }

    public function processPaidUpgradeOrder(Order $order): ?Service
    {
        try {
            return Cache::lock("lock:host-upgrade:order:{$order->id}", 300)
                ->block(3, fn () => $this->processPaidUpgradeOrderLocked($order));
        } catch (LockTimeoutException) {
            // 不能返回服务快照当「已履约」：调用方 PaymentService::provisionPaidOrder
            // 拿到返回值后无条件 return true，等于把实际没执行的升级标成完成，
            // 还会清掉 fulfillment_pending，管理员再也看不到待处理。
            // 抛普通业务异常交给队列退避重试；重试时对方若已完成，
            // processPaidUpgradeOrderLocked 里的「订单已完成即幂等边界」会直接返回，
            // 不会重复升降级。
            Log::warning('[产品升降级] 同一订单正被其他进程处理，交给队列重试', [
                'order_id' => (int) $order->id,
                'order_no' => (string) ($order->order_no ?? ''),
            ]);

            throw new BusinessException('该订单的升降级正在其他进程执行，稍后重试');
        }
    }

    private function processPaidUpgradeOrderLocked(Order $order): ?Service
    {
        // 锁内首先刷新订单最新状态：等锁期间另一进程可能已将订单标记为 COMPLETED，
        // 必须基于 DB 最新状态判断幂等边界，避免重复向上游提交升降级。
        if ($order->exists && (int) $order->getKey() > 0) {
            $order->refresh();
        }
        $order->loadMissing(['service.product.supplier']);
        $service = $order->service;
        if (! $service instanceof Service) {
            return null;
        }

        // 已完成的订单是上游操作的幂等边界，不能因重复回调或任务重放再次升降级。
        if ((int) $order->status === OrderStatus::COMPLETED) {
            return $service->fresh(['product.supplier', 'order']) ?? $service;
        }

        throw_if(! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true),
            new BusinessException('订单状态已变化，暂不能履约'));

        $meta = (array) data_get($order->config_pricing_snapshot ?? [], 'meta', []);
        $productId = (int) ($meta['product_id'] ?? 0);
        $billingCycle = trim((string) ($meta['billing_cycle'] ?? ''));
        $promoCode = trim((string) ($meta['promo_code'] ?? ''));

        throw_if($productId <= 0, new BusinessException('升降级订单缺少目标商品', 42200));
        throw_if($billingCycle === '', new BusinessException('升降级订单缺少目标周期', 42200));

        $attemptRequestMeta = $this->upgradeAttemptRequestMeta($order, $productId, $billingCycle, $promoCode);
        $this->assertNoInflightUpgradeAttempt($service);

        $resolvedHostId = 0;
        $invoiceId = 0;

        try {
            [$catalog, $supplier, $hostId, $jwt] = $this->detailService->resolveUpstreamContext($service);
            $resolvedHostId = (int) $hostId;

            if (is_callable([$catalog, 'purchaseHostUpgrade'])) {
                $this->persistUpgradeInflight($service, $order, $productId, $billingCycle);
                $purchaseResult = $catalog->purchaseHostUpgrade(
                    $supplier,
                    $hostId,
                    $productId,
                    $billingCycle,
                    $promoCode,
                    $jwt
                );
                $invoiceId = (int) ($purchaseResult['upstream_invoice_id'] ?? 0);
                if ($invoiceId > 0) {
                    $this->checkpointUpgradeUpstreamInvoice($service, $order, $invoiceId, $productId, $billingCycle);
                }
                $hostDetail = is_array($purchaseResult['host_detail'] ?? null) ? $purchaseResult['host_detail'] : [];
            } else {
                $previewResponse = $catalog->previewHostUpgrade($supplier, $hostId, $productId, $billingCycle, $jwt);
                $this->detailService->assertSuccess($previewResponse, '提交产品升降级预览');

                if ($promoCode !== '') {
                    $promoResponse = $catalog->applyHostUpgradePromoCode($supplier, $hostId, $promoCode, $jwt);
                    $this->detailService->assertSuccess($promoResponse, '应用产品升降级优惠码');
                }

                $this->persistUpgradeInflight($service, $order, $productId, $billingCycle);

                $checkoutResponse = $catalog->checkoutHostUpgrade($supplier, $hostId, $jwt);
                $this->detailService->assertSuccess($checkoutResponse, '生成产品升降级账单');
                $checkoutPayload = $this->detailService->extractPayload($checkoutResponse);
                $invoiceId = (int) ($checkoutPayload['invoiceid'] ?? $checkoutResponse['invoiceid'] ?? 0);
                throw_if($invoiceId <= 0, new BusinessException('上游未返回产品升降级账单 ID', 42200));

                $this->checkpointUpgradeUpstreamInvoice($service, $order, $invoiceId, $productId, $billingCycle);

                $fundResponse = $catalog->post($supplier, "/v1/invoices/{$invoiceId}/fund", [], $jwt);
                $this->detailService->assertSuccess($fundResponse, '使用供应商余额支付产品升降级账单');

                $detailResponse = $catalog->getHostDetail($supplier, $hostId, $jwt);
                $this->detailService->assertSuccess($detailResponse, '读取产品升降级结果');
                $detailPayload = $this->detailService->extractPayload($detailResponse);
                $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
            }
            $provisionData = DB::transaction(function () use ($service, $order, $hostDetail, $invoiceId, $productId, $billingCycle): array {
                // 统一锁序 Order -> Service，防止长耗时上游往返后使用过期内存对象覆盖订单状态。
                $currentOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                $locked = Service::query()->lockForUpdate()->find((int) $service->id) ?? $service;
                $provisionData = $this->serviceProvisionData($locked);
                ServiceChangeRecovery::assertCheckpointOwner($provisionData, 'upgrade_inflight', $currentOrder);
                if ($hostDetail !== []) {
                    $this->detailService->syncServiceFromRemote($locked, $hostDetail);
                    $locked->refresh();
                    $provisionData = $this->serviceProvisionData($locked);
                }
                $localInvoiceId = (int) (Invoice::query()->where('order_id', (int) $currentOrder->id)->value('id') ?? 0);
                unset($provisionData['upgrade_inflight'], $provisionData['upgrade_error']);
                $provisionData['last_upgrade_kind'] = self::ORDER_KIND;
                $provisionData['last_upgrade_order_id'] = (int) $currentOrder->id;
                $provisionData['last_upgrade_invoice_id'] = $invoiceId;
                if ($localInvoiceId > 0) {
                    $provisionData['last_upgrade_local_invoice_id'] = $localInvoiceId;
                }
                $provisionData['last_upgrade_product_id'] = $productId;
                $provisionData['last_upgrade_billing_cycle'] = $billingCycle;
                $provisionData['last_upgraded_at'] = now()->format('Y-m-d H:i:s');

                $locked->forceFill(['provision_data' => $provisionData])->save();
                $currentOrder->forceFill(['status' => OrderStatus::COMPLETED])->save();

                return $provisionData;
            });
            $order->refresh();
            $service->refresh();
            $this->serviceBindingWriter()->syncServiceState($service, $service->product, $provisionData);
            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $service->product,
                $provisionData,
                'success',
                null,
                $attemptRequestMeta,
                $this->filterAttemptMeta([
                    'upstream_host_id' => $resolvedHostId > 0 ? $resolvedHostId : null,
                    'upstream_invoice_id' => $invoiceId > 0 ? $invoiceId : null,
                    'last_upgraded_at' => $provisionData['last_upgraded_at'] ?? null,
                ]),
                self::UPGRADE_ATTEMPT_ACTION
            );

            $this->operationLogService->writeServiceConsoleLog($service, 'service.console.host_upgrade.purchase', [
                'category' => 'upgrade',
                'summary' => '产品升降级已完成',
                'amount' => (string) number_format((float) ($order->amount ?? 0), 2, '.', ''),
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'target_product_id' => $productId,
                'billing_cycle' => $billingCycle,
                'promo_code' => $promoCode,
            ], [
                'actor_type' => 'system',
                'actor_user_id' => 0,
                'actor_name' => 'system',
            ]);

            return $service->fresh(['product.supplier', 'order']) ?? $service;
        } catch (\Throwable $exception) {
            $this->calibrateTargetStockForUpgrade($order, $exception);

            $provisionData = DB::transaction(function () use ($service, $order, $exception): array {
                $currentOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                if (! in_array((int) $currentOrder->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true)) {
                    throw $exception;
                }
                $locked = Service::query()->lockForUpdate()->find((int) $service->id) ?? $service;
                $provisionData = $this->serviceProvisionData($locked);
                $provisionData['upgrade_error'] = $exception instanceof BusinessException ? $exception->getMessage() : '产品升降级失败，请联系管理员处理';
                $provisionData['last_upgrade_attempt_at'] = now()->format('Y-m-d H:i:s');
                $provisionData['last_upgrade_kind'] = self::ORDER_KIND;

                $locked->forceFill(['provision_data' => $provisionData])->save();
                $currentOrder->forceFill(['status' => OrderStatus::PROCESSING])->save();

                return $provisionData;
            });
            $service->refresh();
            $checkpointInvoiceId = max($invoiceId, (int) data_get($provisionData, 'upgrade_inflight.upstream_invoice_id', 0));
            $this->serviceBindingWriter()->syncServiceState($service, $service->product, $provisionData);
            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $service->product,
                $provisionData,
                'failed',
                (string) ($provisionData['upgrade_error'] ?? ''),
                $attemptRequestMeta,
                $this->filterAttemptMeta([
                    'upstream_host_id' => $resolvedHostId > 0 ? $resolvedHostId : null,
                    'upstream_invoice_id' => $checkpointInvoiceId > 0 ? $checkpointInvoiceId : null,
                ]),
                self::UPGRADE_ATTEMPT_ACTION
            );

            Log::error('[产品升降级] 上游执行失败', [
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $checkpointInvoiceId > 0 ? $checkpointInvoiceId : null,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            // 上游升降级失败必须上抛受控异常，避免调用方误判为履约成功并清除 fulfillment_pending。
            $upgradeError = trim((string) $provisionData['upgrade_error']);

            throw $exception instanceof BusinessException
                ? $exception
                : new BusinessException($upgradeError !== '' ? $upgradeError : '产品升降级失败，请联系管理员处理', 50000);
        }
    }

    /**
     * 升级被上游以「库存不足/已下架」类文案拒绝后的库存校准，与开通链路同款：
     * 快照归零 + 售罄覆盖，阻断假快照继续招单、用户付款后卡升级。
     *
     * 必须校准「目标商品」而不是订单上的商品：升级单的 product_id 是服务当前的
     * 旧商品（账单从当前服务复制而来），目标商品只存在于
     * config_pricing_snapshot.meta.product_id。归零错商品会错杀仍在售的旧商品库存。
     */
    private function calibrateTargetStockForUpgrade(Order $order, \Throwable $exception): void
    {
        if (! $exception instanceof UpstreamStockShortageException) {
            return;
        }

        $targetProductId = (int) data_get($order->config_pricing_snapshot ?? [], 'meta.product_id', 0);

        // meta 缺失时静默跳过：能进入上游购买路径的履约请求已由前置校验保证 meta 有效，
        // 这里的守卫只是防止老数据把无关商品误归零。
        if ($targetProductId <= 0) {
            return;
        }

        app(ProductSyncService::class)->markUpstreamStockShortage($targetProductId);
    }

    private function serviceBindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->serviceBindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceProvisionData(Service $service): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindingResolver->serviceProvisionProjection($service);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $this->bindingResolver->sanitizeServiceProvisionData($provisionData);
    }

    /**
     * @return array<string, mixed>
     */
    private function upgradeAttemptRequestMeta(Order $order, int $productId, string $billingCycle, string $promoCode): array
    {
        return $this->filterAttemptMeta([
            'order_id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'kind' => self::ORDER_KIND,
            'target_product_id' => $productId,
            'billing_cycle' => $billingCycle,
            'promo_code' => $promoCode,
            'trace_id' => (string) ($order->trace_id ?? ''),
        ]);
    }

    private function assertNoPaidUnfulfilledUpgradeInvoice(Service $service): void
    {
        $paidInvoices = Invoice::query()
            ->where('service_id', (int) $service->id)
            ->where('type', OrderType::UPGRADE)
            ->where('status', InvoiceStatus::PAID)
            ->with('order')
            ->get();

        $provisionData = $this->serviceProvisionData($service);
        $lastCompletedLocalInvoiceId = (int) data_get($provisionData, 'last_upgrade_local_invoice_id', 0);

        foreach ($paidInvoices as $paidInvoice) {
            $kind = (string) data_get($paidInvoice->config_pricing_snapshot ?? [], 'meta.kind', '');
            if ($kind !== '' && $kind !== self::ORDER_KIND) {
                continue;
            }

            $order = $paidInvoice->order;
            if ($order instanceof Order) {
                if (in_array((int) $order->status, [OrderStatus::COMPLETED, OrderStatus::CANCELLED, OrderStatus::REFUNDED], true)) {
                    continue;
                }

                throw new BusinessException('当前实例存在已支付待履约的升降级账单，请等待处理完成后再试', 42200);
            }

            // 仅按本地账单 ID 或账单自身履约清除标记放行，避免将本地 invoices.id 与上游 last_upgrade_invoice_id 跨命名空间比对。
            $snapshot = is_array($paidInvoice->config_snapshot ?? null) ? $paidInvoice->config_snapshot : [];
            if (($lastCompletedLocalInvoiceId > 0 && (int) $paidInvoice->id === $lastCompletedLocalInvoiceId)
                || ($snapshot['fulfillment_pending'] ?? null) === false
                || ! empty($snapshot['fulfillment_cleared_at'])) {
                continue;
            }

            throw new BusinessException('当前实例存在已支付待履约的升降级账单，请等待处理完成后再试', 42200);
        }
    }

    private function assertNoInflightUpgradeAttempt(Service $service): void
    {
        $existingInflight = DB::transaction(function () use ($service): ?array {
            $locked = Service::query()->lockForUpdate()->find((int) $service->id) ?? $service;
            $provisionData = $this->serviceProvisionData($locked);
            $inflight = $provisionData['upgrade_inflight'] ?? null;

            return is_array($inflight) && $inflight !== [] ? $inflight : null;
        });

        if ($existingInflight === null) {
            return;
        }

        $inflightOrderId = (int) ($existingInflight['order_id'] ?? 0);
        $inflightInvoiceId = (int) ($existingInflight['upstream_invoice_id'] ?? 0);
        $startedAt = trim((string) ($existingInflight['started_at'] ?? ''));

        throw new ProvisionRetryNotAllowedException(sprintf(
            '该服务存在未完结的升降级上游结算尝试（order_id=%d%s%s），禁止自动重试扣款，请人工核实上游后处理',
            $inflightOrderId,
            $inflightInvoiceId > 0 ? ', upstream_invoice_id='.$inflightInvoiceId : '',
            $startedAt !== '' ? ', started_at='.$startedAt : ''
        ));
    }

    private function persistUpgradeInflight(Service $service, Order $order, int $productId, string $billingCycle): void
    {
        DB::transaction(function () use ($service, $order, $productId, $billingCycle): void {
            ServiceChangeRecovery::lockPaidOrderForSubmission($order);
            $locked = Service::query()->lockForUpdate()->find((int) $service->id) ?? $service;
            $provisionData = $this->serviceProvisionData($locked);
            throw_if(! empty($provisionData['upgrade_inflight']) || ! empty($provisionData['traffic_inflight']),
                new ProvisionRetryNotAllowedException('当前实例已有服务变更待核对'));

            $provisionData['upgrade_inflight'] = [
                'order_id' => (int) $order->id,
                'target_product_id' => $productId,
                'billing_cycle' => $billingCycle,
                'started_at' => now()->format('Y-m-d H:i:s'),
                'upstream_invoice_id' => 0,
            ];

            $locked->forceFill(['provision_data' => $provisionData])->save();
        });
    }

    private function checkpointUpgradeUpstreamInvoice(Service $service, Order $order, int $invoiceId, int $productId, string $billingCycle): void
    {
        DB::transaction(function () use ($service, $order, $invoiceId, $productId, $billingCycle): void {
            $locked = Service::query()->lockForUpdate()->find((int) $service->id) ?? $service;
            $provisionData = $this->serviceProvisionData($locked);
            ServiceChangeRecovery::assertCheckpointOwner($provisionData, 'upgrade_inflight', $order);
            $existing = is_array($provisionData['upgrade_inflight'] ?? null) ? $provisionData['upgrade_inflight'] : [];
            $provisionData['upgrade_inflight'] = array_merge($existing, [
                'order_id' => (int) $order->id,
                'target_product_id' => $productId,
                'billing_cycle' => $billingCycle,
                'started_at' => (string) ($existing['started_at'] ?? now()->format('Y-m-d H:i:s')),
                'upstream_invoice_id' => $invoiceId,
                'invoice_created_at' => now()->format('Y-m-d H:i:s'),
            ]);

            $locked->forceFill(['provision_data' => $provisionData])->save();
        });
    }

    /**
     * 试用服务禁止升降级，必须先完成转正续费。
     */
    private function assertNotTrialService(Service $service): void
    {
        throw_if(
            BillingCycle::normalize((string) ($service->billing_cycle ?? '')) === BillingCycle::ON_TRIAL,
            new BusinessException('试用服务不支持升降级，请先完成转正续费', 42200, 422)
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function filterAttemptMeta(array $payload): array
    {
        return array_filter($payload, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }
}
