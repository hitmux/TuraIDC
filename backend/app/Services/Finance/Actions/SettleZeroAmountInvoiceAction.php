<?php

declare(strict_types=1);

namespace App\Services\Finance\Actions;

use App\Constants\BillingCycle;
use App\Constants\InvoiceType;
use App\Enums\InvoiceStatusEnum;
use App\Enums\OrderStatusEnum;
use App\Enums\PaymentStatusEnum;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Support\SecretLogData;
use App\ValueObjects\Money;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 0 元账单直接收口动作。
 *
 * 核心语义：
 * - 不建 Payment、不动余额：0 元账单无真实资金流，凭空造支付单会污染对账与可退额度；
 * - 必须走完整状态流转与履约（账单 PAID + 订单同步 PAID + 触发履约回调）；
 * - 分布式锁 + 行级悲观锁 + 已付幂等闸门，避免并发重复开通与重复通知。
 */
final readonly class SettleZeroAmountInvoiceAction
{
    /**
     * 判断账单是否满足 0 元直接收口条件。
     *
     * 只认「金额本身 <= 0、已付 <= 0、已对账且处于待付/逾期状态」：
     * 金额非 0 但已付清的账单属于重复支付，不能走 0 元通道伪装成功。
     */
    public function needsZeroAmountSettlement(Invoice $invoice): bool
    {
        if ($invoice->requiresPaymentReconciliation()) {
            return false;
        }

        // 充值单与已禁止 0 元的试用单严禁走 0 元直接收口
        if (in_array((string) $invoice->type, [InvoiceType::RECHARGE], true)) {
            return false;
        }
        if ((string) $invoice->billing_cycle === BillingCycle::ON_TRIAL) {
            return false;
        }

        $status = InvoiceStatusEnum::tryFromLegacy($invoice->status);
        if ($status === null || ! $status->canTransitionTo(InvoiceStatusEnum::Paid)) {
            return false;
        }

        $amount = Money::parseOrZero($invoice->amount);
        $paidAmount = Money::parseOrZero($invoice->paid_amount);

        // 严格要求金额与已付均为 0.00，拒绝负金额异常账单自动履约
        return $amount->isZero() && $paidAmount->isZero();
    }

    /**
     * 收口单张 0 元账单。
     *
     * @param  array<string, mixed>  $context
     * @param  (callable(Invoice): void)|null  $onFulfillmentRecorded
     * @param  (callable(Invoice, string): void)|null  $onClosePendingPayments
     * @param  (callable(Invoice, string): void)|null  $onPaidInvoice
     */
    public function execute(
        Invoice $invoice,
        User $user,
        array $context = [],
        ?callable $onFulfillmentRecorded = null,
        ?callable $onClosePendingPayments = null,
        ?callable $onPaidInvoice = null,
    ): Invoice {
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        $lockKey = "lock:pay:invoice:{$invoice->id}";
        $alreadySettled = false;

        /** @var Invoice $settled */
        $settled = $this->withLock($lockKey, 30, function () use (
            $invoice,
            $user,
            $traceId,
            $onFulfillmentRecorded,
            $onClosePendingPayments,
            &$alreadySettled,
        ): Invoice {
            return DB::transaction(function () use (
                $invoice,
                $user,
                $traceId,
                $onFulfillmentRecorded,
                $onClosePendingPayments,
                &$alreadySettled,
            ): Invoice {
                // 统一行锁：先锁账单及其关联订单，保证与支付/取消流程锁序一致（Invoice -> Order）
                /** @var Invoice $lockedInvoice */
                $lockedInvoice = Invoice::query()
                    ->lockForUpdate()
                    ->findOrFail($invoice->id);
                $lockedOrder = (int) ($lockedInvoice->order_id ?? 0) > 0
                    ? Order::query()->lockForUpdate()->find((int) $lockedInvoice->order_id)
                    : null;
                $lockedInvoice->setRelation('order', $lockedOrder);
                $this->assertInvoiceOwner($lockedInvoice, $user);

                $currentStatus = InvoiceStatusEnum::tryFromLegacy($lockedInvoice->status);

                // 幂等闸门：已收口就直接返回，不再触发二次履约，避免重复开通/重复通知
                if ($currentStatus === InvoiceStatusEnum::Paid) {
                    $alreadySettled = true;

                    return $lockedInvoice;
                }

                $this->assertInvoicePaymentReconciled($lockedInvoice);

                if ($currentStatus === null || ! $currentStatus->canTransitionTo(InvoiceStatusEnum::Paid)) {
                    throw new BusinessException('账单状态异常，无法支付');
                }

                if (! $this->needsZeroAmountSettlement($lockedInvoice)) {
                    throw new BusinessException('当前账单仍需支付，无法按 0 元收口');
                }

                $lockedInvoice->forceFill([
                    'status' => InvoiceStatusEnum::Paid->value,
                    'paid_amount' => $lockedInvoice->amount,
                    'paid_at' => now(),
                    'trace_id' => $traceId !== '' ? $traceId : $lockedInvoice->trace_id,
                ])->save();

                $order = $lockedInvoice->order;
                if ($order instanceof Order) {
                    $orderStatus = OrderStatusEnum::tryFromLegacy($order->status);
                    if ($orderStatus === OrderStatusEnum::Pending && $orderStatus->canTransitionTo(OrderStatusEnum::Paid)) {
                        $order->forceFill([
                            'status' => OrderStatusEnum::Paid->value,
                            'paid_amount' => $lockedInvoice->amount,
                            'paid_at' => now(),
                        ])->save();
                    }
                }

                if ($onFulfillmentRecorded !== null) {
                    $onFulfillmentRecorded($lockedInvoice);
                }

                // 0 元收口无资金流：关闭此前残留的待支付网关单，避免滞后回调再次冲击已付账单
                if ($onClosePendingPayments !== null) {
                    $onClosePendingPayments($lockedInvoice, 'invoice_paid_zero_amount');
                } else {
                    $this->closePendingPayments($lockedInvoice, 'invoice_paid_zero_amount');
                }

                return $lockedInvoice;
            });
        }, '支付请求处理中，请勿重复提交');

        // 事务提交后再执行履约：履约失败不回滚账单（与余额支付同口径），已收口则跳过
        if (! $alreadySettled && $onPaidInvoice !== null) {
            $onPaidInvoice($settled, $traceId !== '' ? 'free:'.$traceId : 'free:'.$invoice->id);
        }

        return $settled->fresh() ?? $settled;
    }

    /**
     * 批量收口 0 元账单（定时任务在超时清理前调用）。
     *
     * @param  (callable(Invoice, User, array<string, mixed>): Invoice)|null  $settleSingle
     * @return int 本次收口的账单数
     */
    public function executeBatch(int $limit = 200, ?callable $settleSingle = null): int
    {
        $limit = max(1, min(2000, $limit));

        $invoiceIds = Invoice::query()
            ->whereIn('status', [InvoiceStatusEnum::Unpaid->value, InvoiceStatusEnum::Overdue->value])
            ->where('amount', 0)
            ->where('paid_amount', 0)
            ->where(static function ($query): void {
                $query->whereNull('type')
                    ->orWhere('type', '!=', InvoiceType::RECHARGE);
            })
            ->where(static function ($query): void {
                $query->whereNull('billing_cycle')
                    ->orWhere('billing_cycle', '!=', BillingCycle::ON_TRIAL);
            })
            ->withReconciledPaymentState()
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $settled = 0;

        foreach ($invoiceIds as $invoiceId) {
            $invoice = Invoice::query()->find((int) $invoiceId);
            if (! $invoice instanceof Invoice) {
                continue;
            }

            $user = User::query()->find((int) $invoice->user_id);
            if (! $user instanceof User) {
                continue;
            }

            $context = [
                'trace_id' => 'zero-amount-settle:'.$invoice->id,
                'operator' => 'system',
                'operator_name' => 'schedule:zero-amount-settle',
            ];

            try {
                if ($settleSingle !== null) {
                    $settleSingle($invoice, $user, $context);
                } else {
                    $this->execute($invoice, $user, $context);
                }
                $settled++;

                Log::info('[账务] 0 元账单自动收口', [
                    'invoice_id' => (int) $invoice->id,
                    'invoice_no' => (string) $invoice->invoice_no,
                    'order_id' => $invoice->order_id !== null ? (int) $invoice->order_id : null,
                ]);
            } catch (Throwable $exception) {
                Log::warning('[账务] 0 元账单自动收口失败，已跳过', [
                    'invoice_id' => (int) $invoice->id,
                    'invoice_no' => (string) $invoice->invoice_no,
                    'message' => SecretLogData::text($exception->getMessage()),
                    'exception' => $exception::class,
                ]);
            }
        }

        return $settled;
    }

    /**
     * 独立运行时的兜底关闭待支付记录逻辑（只做状态流转，严禁物理删除 Payment）。
     */
    private function closePendingPayments(Invoice $invoice, string $reason): void
    {
        $pendingPayments = Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', PaymentStatusEnum::Pending->value)
            ->lockForUpdate()
            ->get();

        foreach ($pendingPayments as $pendingPayment) {
            $callbackRaw = self::asArray($pendingPayment->callback_raw);
            $callbackRaw['closed_reason'] = $reason;

            $pendingPayment->forceFill([
                'status' => PaymentStatusEnum::Failed->value,
                'callback_raw' => $callbackRaw,
            ])->save();
        }
    }

    private function assertInvoiceOwner(Invoice $invoice, User $user): void
    {
        $ownerMismatch = ! $invoice->exists || ! $invoice->getKey() || ! $user->exists || ! $user->getKey()
            || (int) $invoice->user_id !== (int) $user->id;
        $linkedOrderMismatch = $invoice->relationLoaded('order')
            && $invoice->order instanceof Order
            && (int) $invoice->order->user_id !== (int) $user->id;

        if ($ownerMismatch || $linkedOrderMismatch) {
            throw new ModelNotFoundException('账单不存在');
        }
    }

    private function assertInvoicePaymentReconciled(Invoice $invoice): void
    {
        if ($invoice->violatesLegacyRenewalFloor()) {
            throw new BusinessException('支付金额低于原续费金额的50%，已自动拦截');
        }

        if ($invoice->requiresPaymentReconciliation()) {
            throw new BusinessException('历史交易仍在对账，暂不能支付此账单');
        }
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function withLock(string $lockKey, int $seconds, callable $callback, string $timeoutMessage): mixed
    {
        try {
            return Cache::lock($lockKey, $seconds)->block(5, $callback);
        } catch (LockTimeoutException) {
            throw new BusinessException($timeoutMessage);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function asArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
