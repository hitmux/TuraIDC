<?php

declare(strict_types=1);

namespace App\Support;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\OrderType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Services\Finance\CheckoutSecurityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * 库存预扣与恢复对称工具。
 *
 * 下单时在商品行锁内拒绝有限库存不足，并在订单/账单快照记录实际预扣量 stock_reserved；
 * 取消/退款恢复时按该记录精确回补，避免对未预扣订单（库存 0 或 -1 无上限）误加库存。
 * 旧数据未记录 stock_reserved 时回退历史行为（仅有限库存才回补），不改变既有数据语义。
 */
final class StockReservation
{
    private const OPEN_ORDER_STATUSES = [OrderStatus::PENDING, OrderStatus::PAID, OrderStatus::PROCESSING];

    /**
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    public static function openQuantities(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return Order::query()
            ->selectRaw('product_id, SUM(CASE WHEN quantity IS NULL OR quantity < 1 THEN 1 ELSE quantity END) as aggregate')
            ->whereIn('product_id', $productIds)
            ->where('type', OrderType::NEW)
            ->whereIn('status', self::OPEN_ORDER_STATUSES)
            ->whereNull('config_snapshot->legacy->source_status')
            // 账单才是付款状态真源；历史订单投影可能仍为待付款，不能永久占用库存。
            ->whereHas('invoice', function (Builder $invoiceQuery): void {
                $invoiceQuery->whereIn('status', [InvoiceStatus::PAID, InvoiceStatus::PARTIALLY_REFUNDED])
                    ->orWhere(function (Builder $unpaidQuery): void {
                        $unpaidQuery->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE])
                            ->where('created_at', '>', now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds()));
                    });
            })
            ->where(function ($query): void {
                // 服务仍处于开通中时，上游尚未确认消耗这份库存。
                $query->whereNull('service_id')
                    ->orWhereHas('service', fn ($service) => $service->where('status', ServiceStatus::PENDING));
            })
            ->groupBy('product_id')
            ->pluck('aggregate', 'product_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    public static function countsAsOpen(Order $order, int $productId, ?Invoice $invoice = null): bool
    {
        if (
            (int) $order->product_id !== $productId
            || $order->type !== OrderType::NEW
            || data_get($order->config_snapshot, 'legacy.source_status') !== null
            || ! in_array((int) $order->status, self::OPEN_ORDER_STATUSES, true)
            || ($order->service_id !== null && ! $order->service()->where('status', ServiceStatus::PENDING)->exists())
        ) {
            return false;
        }

        $resolvedInvoice = $invoice instanceof Invoice
            ? $invoice
            : ($order->relationLoaded('invoice') ? $order->invoice : $order->invoice()->first());

        return $resolvedInvoice instanceof Invoice && self::invoiceCountsAsOpen($resolvedInvoice);
    }

    private static function invoiceCountsAsOpen(Invoice $invoice): bool
    {
        $status = (int) $invoice->status;
        if (in_array($status, [InvoiceStatus::PAID, InvoiceStatus::PARTIALLY_REFUNDED], true)) {
            return true;
        }

        if (! in_array($status, [InvoiceStatus::UNPAID, InvoiceStatus::OVERDUE], true)) {
            return false;
        }

        if ($invoice->created_at === null) {
            return false;
        }

        return Carbon::parse($invoice->created_at)->gt(
            now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds())
        );
    }

    public static function available(int $remoteStock, int $reserved): int
    {
        return $remoteStock === -1 ? -1 : max($remoteStock - $reserved, 0);
    }

    public static function lockUpstreamBinding(Product $product): ?ProductUpstreamBinding
    {
        return self::upstreamBinding($product, lock: true);
    }

    public static function upstreamBinding(Product $product, bool $lock = false): ?ProductUpstreamBinding
    {
        if (! DatabaseSchema::hasTable('product_upstream_bindings')) {
            return null;
        }

        return $product->upstreamBindings()
            ->orderByDesc('status')
            ->orderByDesc('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * 计算实际预扣量并执行预扣，返回预扣量（供写入快照）。
     */
    public static function reserve(Product $product, int $quantity): int
    {
        $stock = (int) $product->stock;
        if ($quantity < 1 || $stock < -1 || ($stock !== -1 && $stock < $quantity)) {
            throw new BusinessException('商品库存不足');
        }
        $reserved = $stock === -1 ? 0 : $quantity;

        if ($reserved > 0) {
            $product->decrement('stock', $reserved);
        }

        return $reserved;
    }

    /**
     * 按快照记录的预扣量恢复库存，返回是否发生了回补。
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public static function restore(Product $product, ?array $snapshot, int $quantity, bool $wasInFlight = true): bool
    {
        // 已切为不限量时不存在有限计数器，不能把 -1 回补为 0 或正数。
        if ((int) $product->stock < 0) {
            return false;
        }

        $reserved = is_array($snapshot) && array_key_exists('stock_reserved', $snapshot)
            ? max((int) $snapshot['stock_reserved'], 0)
            : max($quantity, 1);
        $reservedWhileUnlimited = $reserved === 0 && ($snapshot['stock_unlimited_at_reserve'] ?? false) === true;
        if ($reserved === 0 && ! $reservedWhileUnlimited) {
            return false;
        }

        $binding = self::lockUpstreamBinding($product);
        $observation = $binding->upstream_product_snapshot_json ?? [];
        $remote = UpstreamStockValue::finite($observation['stock'] ?? null);
        if ($binding !== null && $remote !== null && ($observation['stock_observation_version'] ?? null) === 2) {
            if (! $wasInFlight) {
                return false;
            }

            // 上游观测转为有限时已计入当时的在途订单。释放已计入的数量时先填平缺口，
            // 保留其他订单已消耗的库存，直到有更新的上游观测。
            $release = $reservedWhileUnlimited ? max($quantity, 1) : $reserved;
            $deficit = (int) ($observation['stock_reservation_deficit'] ?? 0);
            $net = (int) $product->stock - $deficit + $release;
            $stock = min($remote, max($net, 0));
            $observation['stock_reservation_deficit'] = max(-$net, 0);
            if ($deficit !== $observation['stock_reservation_deficit']) {
                $binding->forceFill(['upstream_product_snapshot_json' => $observation])->saveQuietly();
            }
            if ($stock !== (int) $product->stock) {
                $product->forceFill(['stock' => $stock])->saveQuietly();

                return true;
            }

            return false;
        }

        // 缺少有限库存观测时，依照实际预扣量恢复本地计数。
        if ($reserved > 0) {
            $product->increment('stock', $reserved);

            return true;
        }

        return false;
    }
}
