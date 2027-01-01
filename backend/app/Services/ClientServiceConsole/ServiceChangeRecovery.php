<?php

declare(strict_types=1);

namespace App\Services\ClientServiceConsole;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Service;
use App\Services\Finance\InvoiceRefundResourceGuard;
use App\Support\SecretLogData;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ServiceChangeRecovery
{
    private const CHECKPOINTS = ['host_upgrade' => 'upgrade_inflight', 'traffic_package' => 'traffic_inflight'];

    public function __construct(private readonly ServiceDetailService $details) {}

    public static function kind(Order $order): string
    {
        return (string) data_get($order->config_pricing_snapshot, 'meta.kind', '');
    }

    public function inspect(?int $orderId): array
    {
        $query = Service::query()->select(['id', 'provision_data']);
        $query->where(function ($query) use ($orderId): void {
            foreach (self::CHECKPOINTS as $key) {
                $column = "provision_data->{$key}->order_id";
                $orderId === null ? $query->orWhereNotNull($column) : $query->orWhere($column, $orderId);
            }
        });

        $rows = [];
        $seenOrderIds = [];
        foreach ($query->orderBy('id')->limit(100)->get() as $service) {
            foreach (self::CHECKPOINTS as $kind => $key) {
                $checkpoint = data_get($service->provision_data, $key);
                if (is_array($checkpoint) && (int) ($checkpoint['order_id'] ?? 0) > 0
                    && ($orderId === null || (int) $checkpoint['order_id'] === $orderId)) {
                    $checkpointOrderId = (int) $checkpoint['order_id'];
                    $seenOrderIds[$checkpointOrderId] = true;
                    $rows[] = [
                        $checkpointOrderId,
                        (int) $service->id,
                        $kind,
                        (int) ($checkpoint['upstream_invoice_id'] ?? 0),
                        (string) ($checkpoint['started_at'] ?? ''),
                    ];
                }
            }
        }

        // 补充扫描尚未写入检查点即停留在 PAID / PROCESSING 的升降配或流量包变更单
        $pendingOrders = Order::query()
            ->select(['id', 'service_id', 'type', 'status', 'config_pricing_snapshot', 'paid_at', 'created_at'])
            ->where('type', OrderType::UPGRADE)
            ->whereIn('status', [OrderStatus::PAID, OrderStatus::PROCESSING])
            ->when($orderId !== null, fn ($q) => $q->whereKey($orderId))
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->filter(fn (Order $order): bool => ! isset($seenOrderIds[(int) $order->id])
                && isset(self::CHECKPOINTS[self::kind($order)]));

        if ($pendingOrders->isNotEmpty()) {
            $paidInvoiceOrderIds = Invoice::query()
                ->whereIn('order_id', $pendingOrders->pluck('id')->all())
                ->where('status', InvoiceStatus::PAID)
                ->pluck('order_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $paidInvoiceSet = array_fill_keys($paidInvoiceOrderIds, true);

            foreach ($pendingOrders as $order) {
                if (! isset($paidInvoiceSet[(int) $order->id])) {
                    continue;
                }
                $startedAt = $order->paid_at ?: $order->created_at;
                $rows[] = [
                    (int) $order->id,
                    (int) $order->service_id,
                    self::kind($order),
                    0,
                    $startedAt instanceof \DateTimeInterface ? $startedAt->format('Y-m-d H:i:s') : (string) $startedAt,
                ];
            }
        }

        return $rows;
    }

    public function resolve(int $orderId, string $outcome, string $evidence): void
    {
        $evidence = mb_substr(SecretLogData::text(trim($evidence)), 0, 500);
        throw_if($evidence === '' || ! in_array($outcome, ['applied', 'not_applied', 'retry'], true), new BusinessException('请提供上游核对结果及证据'));
        $candidate = Order::query()->findOrFail($orderId);
        $kind = self::kind($candidate);
        $key = self::CHECKPOINTS[$kind] ?? null;
        throw_if($candidate->type !== 'upgrade' || $key === null, new BusinessException('订单不是可核对的升降配或流量包订单'));

        $lock = $kind === 'host_upgrade' ? 'host-upgrade' : 'traffic-package';
        Cache::lock("lock:{$lock}:order:{$orderId}", 300)->block(5, function () use ($candidate, $kind, $key, $outcome, $evidence): void {
            $service = Service::query()->findOrFail($candidate->service_id);
            $provisionData = (array) $service->provision_data;
            $checkpoint = data_get($provisionData, $key);
            if ($checkpoint !== null) {
                self::assertCheckpointOwner($provisionData, $key, $candidate);
            } else {
                self::assertNoForeignCheckpoint($provisionData, $candidate);
            }
            $host = [];
            if ($outcome === 'applied') {
                [$runtime, $supplier, $hostId, $jwt] = $this->details->resolveUpstreamContext($service);
                $response = is_callable([$runtime, 'getHostDetail'])
                    ? $runtime->getHostDetail($supplier, $hostId, $jwt)
                    : $runtime->get($supplier, "/v1/hosts/{$hostId}", $jwt);
                $this->details->assertSuccess($response, '读取已履约的上游实例');
                $host = (array) data_get($this->details->extractPayload($response), 'host', []);
                throw_if($host === [], new BusinessException('上游实例详情缺失，保留检查点'));
            }

            DB::transaction(function () use ($candidate, $kind, $key, $outcome, $evidence, $host, $checkpoint): void {
                $invoice = Invoice::query()->where('order_id', $candidate->id)->lockForUpdate()->firstOrFail();
                throw_if((int) $invoice->status !== InvoiceStatus::PAID || $invoice->requiresPaymentReconciliation(),
                    new BusinessException('账单状态已变化，保留检查点'));
                $order = Order::query()->lockForUpdate()->findOrFail($candidate->id);
                throw_if(self::kind($order) !== $kind || (int) $order->service_id !== (int) $candidate->service_id
                    || ! in_array((int) $order->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true),
                    new BusinessException('订单状态已变化，保留检查点'));
                $service = Service::query()->lockForUpdate()->findOrFail($order->service_id);
                throw_if((int) $service->user_id !== (int) $invoice->user_id || data_get($service->provision_data, $key) !== $checkpoint,
                    new BusinessException('实例绑定或检查点已变化'));
                if ($checkpoint === null) {
                    self::assertNoForeignCheckpoint((array) $service->provision_data, $order);
                }
                $snapshot = (array) $invoice->config_snapshot;
                if ($outcome === 'retry') {
                    throw_if($checkpoint !== null || data_get($snapshot, 'service_change_recovery.outcome') !== 'not_applied',
                        new BusinessException('仅确认未履约且检查点已关闭的订单可恢复重试'));
                    foreach (Payment::query()->where('invoice_id', $invoice->id)->lockForUpdate()->get() as $payment) {
                        throw_if(in_array(data_get($payment->callback_raw, 'original_refund.state'), ['processing', 'unknown'], true),
                            new BusinessException('原路退款仍在核对，暂不能恢复履约'));
                    }
                }

                $snapshot['service_change_recovery'] = [
                    'order_id' => (int) $order->id,
                    'outcome' => $outcome,
                    'evidence' => $evidence,
                    'checked_at' => now()->toDateTimeString(),
                    'upstream_invoice_id' => (int) ($checkpoint['upstream_invoice_id'] ?? 0),
                ];

                if ($outcome !== 'not_applied') {
                    unset($snapshot['requires_manual_review'], $snapshot['fulfillment_retry_exhausted_at'], $snapshot['requires_refund']);
                }
                $snapshot['fulfillment_pending'] = $outcome === 'retry';
                if ($outcome === 'retry') {
                    unset($snapshot['fulfillment_cleared_at']);
                }

                if ($outcome === 'applied') {
                    $this->details->syncServiceFromRemote($service, $host);
                    $service->refresh();
                    $order->forceFill(['status' => OrderStatus::COMPLETED])->save();
                    $snapshot['fulfillment_pending'] = false;
                    $snapshot['fulfillment_cleared_at'] = now()->toDateTimeString();
                }
                $data = (array) $service->provision_data;
                unset($data[$key], $data['upgrade_error']);
                if ($outcome === 'applied') {
                    $data['last_upgrade_kind'] = $kind;
                    $data['last_upgrade_order_id'] = (int) $order->id;
                    $data['last_upgrade_order_no'] = (string) $order->order_no;
                    $data['last_upgrade_invoice_id'] = (int) ($checkpoint['upstream_invoice_id'] ?? 0);
                    $data['last_upgrade_local_invoice_id'] = (int) $invoice->id;
                    $data['last_upgraded_at'] = now()->toDateTimeString();
                    if ($kind === 'host_upgrade') {
                        $data['last_upgrade_product_id'] = (int) ($checkpoint['target_product_id']
                            ?? data_get($order->config_pricing_snapshot, 'meta.product_id', 0));
                        $data['last_upgrade_billing_cycle'] = (string) ($checkpoint['billing_cycle']
                            ?? data_get($order->config_pricing_snapshot, 'meta.billing_cycle', (string) ($order->billing_cycle ?? '')));
                    } else {
                        $data['last_upgrade_target_label'] = (string) data_get($order->config_pricing_snapshot, 'meta.target_label', '');
                    }
                }
                $service->forceFill(['provision_data' => $data])->save();
                $invoice->forceFill(['config_snapshot' => $snapshot])->save();
            });
        });
    }

    public static function assertCheckpointOwner(array $provisionData, string $key, Order $order): void
    {
        throw_if((int) data_get($provisionData, "{$key}.order_id", 0) !== (int) $order->id,
            new BusinessException('未找到此订单的待核对检查点，或状态已变化'));
    }

    private static function assertNoForeignCheckpoint(array $provisionData, Order $order): void
    {
        foreach (self::CHECKPOINTS as $checkpointKey) {
            $ownerOrderId = (int) data_get($provisionData, "{$checkpointKey}.order_id", 0);
            throw_if($ownerOrderId > 0 && $ownerOrderId !== (int) $order->id,
                new BusinessException('当前实例存在其他未核对的服务变更检查点，请先处理'));
        }
    }

    /** 在持有账单行锁时检查退款准入。 */
    public static function confirmedNotApplied(Order $order, Invoice $invoice): ?bool
    {
        $key = self::CHECKPOINTS[self::kind($order)] ?? null;
        if ($order->type !== 'upgrade' || $key === null) {
            return null;
        }

        $service = Service::query()->find($order->service_id);
        if ((int) data_get($service?->provision_data, "{$key}.order_id", 0) === (int) $order->id) {
            return false;
        }

        if ($service instanceof Service && InvoiceRefundResourceGuard::isFailedDirectUpgradeNotDelivered($invoice, $order, $service)) {
            return true;
        }

        if ((int) $order->status === OrderStatus::COMPLETED
            && (int) data_get($service?->provision_data, 'direct_upgrade_pending', 0) !== (int) $order->id
            && trim((string) data_get($order->config_snapshot, 'direct_upgrade_submitted_at', '')) === '') {
            return null;
        }

        return (int) data_get($invoice->config_snapshot, 'service_change_recovery.order_id', 0) === (int) $order->id
            && data_get($invoice->config_snapshot, 'service_change_recovery.outcome') === 'not_applied';
    }

    /** 与退款的 Invoice -> Order -> Service 锁顺序一致。 */
    public static function lockPaidOrderForSubmission(Order $order): void
    {
        $invoice = Invoice::query()->where('order_id', $order->id)->lockForUpdate()->first();
        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        throw_if(
            ($invoice instanceof Invoice && ((int) $invoice->status !== InvoiceStatus::PAID || $invoice->requiresPaymentReconciliation()))
                || ! in_array((int) $locked->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true),
            new BusinessException('订单状态已变化，暂不能提交服务变更')
        );
        if ($invoice instanceof Invoice) {
            foreach (Payment::query()->where('invoice_id', $invoice->id)->lockForUpdate()->get() as $payment) {
                throw_if(in_array(data_get($payment->callback_raw, 'original_refund.state'), ['processing', 'unknown'], true),
                    new BusinessException('原路退款结果待核对，暂不能提交服务变更'));
            }
            throw_if(data_get($invoice->config_snapshot, 'service_change_recovery.outcome') === 'not_applied',
                new BusinessException('该订单处于退款核对状态，请先显式恢复履约'));
        }
    }
}
