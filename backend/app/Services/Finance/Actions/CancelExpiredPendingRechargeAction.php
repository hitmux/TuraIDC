<?php

declare(strict_types=1);

namespace App\Services\Finance\Actions;

use App\Enums\PaymentStatusEnum;
use App\Models\Payment;
use App\Services\Finance\CheckoutSecurityService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * 超时未付充值单取消动作。
 *
 * 约束：
 * - 仅针对无关联账单（invoice_id 为空）且处于 Pending 状态、且已超过支付会话窗口的充值 Payment；
 * - 严格执行行级锁后二次状态校验与状态机流转（Pending -> Cancelled），严禁物理删除 Payment。
 */
final readonly class CancelExpiredPendingRechargeAction
{
    /**
     * 取消单笔已超时的待支付充值单。
     *
     * @param  array<string, mixed>  $context
     * @param  (callable(Payment): Payment)|null  $syncProjection
     */
    public function execute(
        Payment $payment,
        array $context = [],
        ?callable $syncProjection = null,
    ): Payment {
        return DB::transaction(function () use ($payment, $context, $syncProjection): Payment {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail((int) $payment->id);

            $currentStatus = PaymentStatusEnum::tryFromLegacy($lockedPayment->status);

            if ((int) ($lockedPayment->invoice_id ?? 0) > 0
                || $currentStatus !== PaymentStatusEnum::Pending
                || ! $currentStatus->canTransitionTo(PaymentStatusEnum::Cancelled)) {
                return $lockedPayment;
            }

            if (! $this->isPaymentWindowExpired($lockedPayment)) {
                return $lockedPayment;
            }

            $callbackRaw = self::asArray($lockedPayment->callback_raw);
            $callbackRaw['closed_reason'] = (string) ($context['reason'] ?? 'payment_window_expired');
            $callbackRaw['closed_by'] = (string) ($context['actor_type'] ?? 'system');
            $callbackRaw['closed_at'] = now()->toDateTimeString();
            $callbackRaw['trace_id'] = (string) ($context['trace_id'] ?? ($lockedPayment->trace_id ?? ''));
            $callbackRaw['payment_window_expired'] = true;

            $lockedPayment->forceFill([
                'status' => PaymentStatusEnum::Cancelled->value,
                'callback_raw' => $callbackRaw,
            ])->save();

            if ($syncProjection !== null) {
                $syncProjection($lockedPayment);
            }

            return $lockedPayment;
        });
    }

    /**
     * 批量取消指定用户（或全局）已超时的待支付充值单。
     *
     * @param  array<string, mixed>  $context
     * @param  (callable(Payment): Payment)|null  $syncProjection
     */
    public function executeForUser(
        ?int $userId = null,
        array $context = [],
        ?callable $syncProjection = null,
    ): int {
        $threshold = now()->subSeconds(CheckoutSecurityService::paymentSessionTtlSeconds());
        $query = Payment::query()
            ->whereNull('invoice_id')
            ->where('status', PaymentStatusEnum::Pending->value)
            ->where('created_at', '<=', $threshold);

        if ($userId !== null && $userId > 0) {
            $query->where('user_id', $userId);
        }

        $count = 0;

        foreach ($query->get() as $payment) {
            $updated = $this->execute($payment, $context, $syncProjection);
            if (PaymentStatusEnum::tryFromLegacy($updated->status) === PaymentStatusEnum::Cancelled) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 判断支付单是否已超过支付会话有效期。
     */
    public function isPaymentWindowExpired(Payment $payment): bool
    {
        return $this->paymentDeadline($payment)->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * 计算支付单的截止时间。
     */
    public function paymentDeadline(Payment $payment): CarbonImmutable
    {
        $createdAt = $payment->created_at;
        if ($createdAt instanceof DateTimeInterface) {
            $base = CarbonImmutable::instance($createdAt);
        } else {
            $rawCreatedAt = $payment->getAttributes()['created_at'] ?? null;
            $base = is_string($rawCreatedAt) && trim($rawCreatedAt) !== ''
                ? CarbonImmutable::parse($rawCreatedAt)
                : CarbonImmutable::now();
        }

        return $base->addSeconds(CheckoutSecurityService::paymentSessionTtlSeconds());
    }

    /**
     * 判断支付单是否为已取消的独立充值单（无关联账单/订单）。
     */
    public function isCancelledRecharge(Payment $payment): bool
    {
        return PaymentStatusEnum::tryFromLegacy($payment->status) === PaymentStatusEnum::Cancelled
            && ! $payment->invoice_id
            && ! $payment->order_id;
    }

    /**
     * @return array<string, mixed>
     */
    private static function asArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
