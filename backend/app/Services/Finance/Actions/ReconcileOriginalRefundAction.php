<?php

declare(strict_types=1);

namespace App\Services\Finance\Actions;

use App\Constants\FinanceLedgerEventType;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Referral\ReferralService;
use App\Services\User\AccountService;
use App\Support\VersionedJson;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 原路退款核查与人工对账收口动作。
 *
 * 核心职责：
 * - `inspect()`：巡检 processing / unknown 状态原路退款，自动将租约已过期的 processing 推进为 unknown；
 * - `reconcile()`：人工核对后无外呼收口（failed 释放充值占用余额与推荐奖励冻结；success 委托落账完成）；
 * - 锁顺序严格遵循 Invoice -> Order -> Payment -> User，与支付与退款主路径保持一致，避免死锁。
 */
final readonly class ReconcileOriginalRefundAction
{
    public function __construct(
        private AccountService $accountService,
        private ReferralService $referralService,
    ) {}

    /**
     * 巡检待核对的原路退款记录，并在租约过期时自动转为 unknown。
     *
     * @param  (callable(Payment): Payment)|null  $syncProjection
     * @return list<array{payment_id: int, order_id: int, state: string, request_no: string, lease_expires_at: string}>
     */
    public function inspect(?int $paymentId = null, ?callable $syncProjection = null): array
    {
        $query = Payment::query()->whereIn('callback_raw->original_refund->state', ['processing', 'unknown']);
        if ($paymentId !== null) {
            $query->whereKey($paymentId);
        }

        $items = [];

        foreach ($query->orderBy('id')->limit(200)->get() as $payment) {
            $attempt = $this->extractOriginalRefundAttempt(self::resolvePaymentRawCallback($payment, true));
            $leaseExpiresAt = $attempt['lease_expires_at'] ?? null;

            if (($attempt['state'] ?? '') === 'processing'
                && is_string($leaseExpiresAt)
                && $leaseExpiresAt !== ''
                && now()->gte(CarbonImmutable::parse($leaseExpiresAt))) {
                $snapshot = is_array($attempt['snapshot'] ?? null) ? $attempt['snapshot'] : [];
                $this->markUnknown($snapshot, 'lease_expired', [], $syncProjection);

                $refreshed = $payment->refresh();
                $refreshedRaw = self::asArray($refreshed->callback_raw);
                $attempt = $this->extractOriginalRefundAttempt($refreshedRaw);
            }

            $items[] = [
                'payment_id' => (int) $payment->id,
                'order_id' => (int) $payment->order_id,
                'state' => (string) ($attempt['state'] ?? ''),
                'request_no' => (string) ($attempt['request_no'] ?? ''),
                'lease_expires_at' => (string) ($attempt['lease_expires_at'] ?? ''),
            ];
        }

        return $items;
    }

    /**
     * 人工核实后登记原路退款结果；本方法不发起任何外部网关请求。
     *
     * @param  (callable(array<string, mixed>, array<string, mixed>, array<string, mixed>, bool): array<string, mixed>)|null  $completeOriginalRefund
     * @param  (callable(Payment): Payment)|null  $syncProjection
     * @return array<string, mixed>
     */
    public function reconcile(
        int $paymentId,
        string $outcome,
        string $evidence,
        ?callable $completeOriginalRefund = null,
        ?callable $syncProjection = null,
    ): array {
        $evidence = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', strip_tags($evidence)));
        if (! in_array($outcome, ['success', 'failed'], true)) {
            throw new BusinessException('核对结果只能为 success 或 failed');
        }
        if ($evidence === '' || mb_strlen($evidence) > 1000) {
            throw new BusinessException('请提供 1 到 1000 字的人工核对证据');
        }

        /** @var Payment $candidate */
        $candidate = Payment::query()->findOrFail($paymentId);

        /** @var array<string, mixed> $result */
        $result = DB::transaction(function () use (
            $candidate,
            $outcome,
            $evidence,
            $completeOriginalRefund,
            $syncProjection,
        ): array {
            // 统一锁序：Invoice -> Order -> Payment -> User
            $this->lockInvoiceForPayment($candidate);
            if ((int) $candidate->order_id > 0) {
                Order::query()->lockForUpdate()->findOrFail((int) $candidate->order_id);
            }

            /** @var Payment $payment */
            $payment = Payment::query()->lockForUpdate()->findOrFail($candidate->id);
            $raw = self::resolvePaymentRawCallback($payment, true);
            $attempt = $this->extractOriginalRefundAttempt($raw);
            $state = (string) ($attempt['state'] ?? '');

            if ($state === 'completed' || ($state === 'failed' && $outcome === 'failed')) {
                if ($state === 'completed' && $outcome !== 'success') {
                    throw new BusinessException('已完成的退款不能改为失败');
                }

                return [
                    'already_refunded' => $state === 'completed',
                    'payment_id' => (int) $payment->id,
                    'order_id' => (int) $payment->order_id,
                    'state' => $state,
                ];
            }

            if (! in_array($state, ['processing', 'unknown'], true)) {
                throw new BusinessException('没有待核对的原路退款');
            }

            if ($state === 'processing'
                && now()->lt(CarbonImmutable::parse((string) ($attempt['lease_expires_at'] ?? '9999-12-31')))) {
                throw new BusinessException('退款请求仍在有效处理租约内，暂不可人工收口');
            }

            $snapshot = is_array($attempt['snapshot'] ?? null) ? $attempt['snapshot'] : [];
            if ((int) ($snapshot['payment_id'] ?? 0) !== (int) $payment->id
                || (int) ($snapshot['invoice_id'] ?? 0) !== (int) $payment->invoice_id
                || (int) ($snapshot['order_id'] ?? 0) !== (int) $payment->order_id
                || ($snapshot['claim_id'] ?? '') !== ($attempt['claim_id'] ?? '')
                || ($snapshot['out_request_no'] ?? '') !== ($attempt['request_no'] ?? '')) {
                throw new BusinessException('原路退款快照不完整，需先核对数据');
            }

            if ($outcome === 'failed' && isset($attempt['gateway_result'])) {
                throw new BusinessException('网关已返回退款结果，不能登记为未退款');
            }

            $attempt['resolution'] = [
                'outcome' => $outcome,
                'evidence' => $evidence,
                'recorded_at' => now()->toIso8601String(),
                'source' => 'artisan',
            ];
            $attempt['state'] = $outcome === 'failed' ? 'failed' : 'unknown';
            $raw['original_refund'] = $attempt;

            $payment->forceFill(['callback_raw' => $raw])->save();
            if ($syncProjection !== null) {
                $syncProjection($payment);
            }

            if ($outcome === 'failed') {
                if (isset($snapshot['cash_hold_id'])) {
                    $hold = $this->getRechargeRefundCashHold($payment, $snapshot);
                    /** @var User $user */
                    $user = User::query()->lockForUpdate()->findOrFail((int) $payment->user_id);

                    // 冲回冻结余额：使用 Money 精确换算避免浮点漂移
                    $releaseMoney = self::toMoney($hold->change_amount)->negate();
                    $currentBalanceMoney = self::toMoney($this->accountService->cashBalance($user, true));
                    $balanceAfter = $this->accountService->setCashBalance(
                        $user,
                        (float) $currentBalanceMoney->add($releaseMoney)->toYuanString()
                    );

                    $traceId = trim((string) ($payment->trace_id ?? ''));
                    AccountTransaction::query()->create([
                        'user_id' => (int) $user->id,
                        'account_type' => 'cash',
                        'event_type' => FinanceLedgerEventType::RECHARGE_REFUND,
                        'change_amount' => $releaseMoney->toYuanString(),
                        'balance_after' => $balanceAfter,
                        'source_type' => 'payment',
                        'source_id' => (int) $payment->id,
                        'origin_type' => 'payment',
                        'origin_id' => (int) $payment->id,
                        'remark' => '充值原路退款确认未发生，释放余额 '.(string) $snapshot['out_request_no'],
                        'operator' => null,
                        'trace_id' => $traceId !== '' ? $traceId : null,
                    ]);
                }

                $this->referralService->releaseHeldRewardAfterFailedRefund(
                    is_array($snapshot['referral_hold'] ?? null) ? $snapshot['referral_hold'] : null,
                    'refund:reconcile:failed:'.(int) $payment->id
                );

                return [
                    'payment_id' => (int) $payment->id,
                    'order_id' => (int) $payment->order_id,
                    'state' => 'failed',
                ];
            }

            if ($completeOriginalRefund === null) {
                throw new BusinessException('缺少原路退款完成处理器，无法收口为成功');
            }

            $gatewayResult = is_array($attempt['gateway_result'] ?? null) ? $attempt['gateway_result'] : [];
            $gatewayResult += [
                'trade_no' => (string) ($snapshot['trade_no'] ?? ''),
                'refund_fee' => (float) ($snapshot['refund_amount'] ?? 0),
                'raw' => ['manual_reconciliation' => true],
            ];

            $requestedBy = is_array($attempt['requested_by'] ?? null) ? $attempt['requested_by'] : [];
            $operatorName = (string) ($requestedBy['operator_name'] ?? '');
            $requestedTraceId = (string) ($requestedBy['trace_id'] ?? '');
            $claimId = (string) ($attempt['claim_id'] ?? '');

            return $completeOriginalRefund($snapshot, $gatewayResult, [
                'operator_id' => (int) ($requestedBy['operator_id'] ?? 0),
                'operator_name' => $operatorName !== '' ? $operatorName : 'artisan',
                'trace_id' => $requestedTraceId !== '' ? $requestedTraceId : 'refund-reconcile:'.$claimId,
            ], true);
        });

        return $result;
    }

    /**
     * 将结果不确定的原路退款推进为 unknown，持续阻断重复退款直至人工核对。
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $result
     * @param  (callable(Payment): Payment)|null  $syncProjection
     */
    public function markUnknown(
        array $snapshot,
        string $reason,
        array $result = [],
        ?callable $syncProjection = null,
    ): void {
        if ((int) ($snapshot['payment_id'] ?? 0) <= 0 || (int) ($snapshot['invoice_id'] ?? 0) <= 0) {
            return;
        }

        try {
            DB::transaction(function () use ($snapshot, $reason, $result, $syncProjection): void {
                Invoice::query()->lockForUpdate()->findOrFail((int) $snapshot['invoice_id']);
                /** @var Payment $payment */
                $payment = Payment::query()->lockForUpdate()->findOrFail((int) $snapshot['payment_id']);
                $raw = self::resolvePaymentRawCallback($payment, true);
                $attempt = $this->extractOriginalRefundAttempt($raw);

                if (($attempt['claim_id'] ?? '') !== ($snapshot['claim_id'] ?? '')
                    || ! in_array($attempt['state'] ?? '', ['processing', 'unknown'], true)
                    || isset($attempt['resolution'])) {
                    return;
                }

                $attempt['state'] = 'unknown';
                $attempt['unknown_reason'] = $reason;
                $attempt['unknown_at'] = now()->toIso8601String();
                if ($result !== []) {
                    $attempt['gateway_result'] = $result;
                }

                $raw['original_refund'] = $attempt;
                $payment->forceFill(['callback_raw' => $raw])->save();

                if ($syncProjection !== null) {
                    $syncProjection($payment);
                }
            });
        } catch (Throwable $exception) {
            // claim 已在外呼前提交，数据库故障时仍由 processing 持续阻断，绝不释放重发
            Log::error('[原路退款] 无法持久化未知结果，原 processing 记录必须人工核对', [
                'payment_id' => (int) $snapshot['payment_id'],
                'exception_class' => $exception::class,
            ]);
        }
    }

    /**
     * 校验并返回充值原路退款的资金占用流水（按分精确比对占用金额）。
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function getRechargeRefundCashHold(Payment $payment, array $snapshot): AccountTransaction
    {
        $hold = AccountTransaction::query()->find((int) ($snapshot['cash_hold_id'] ?? 0));
        $expectedHoldMoney = self::toMoney($snapshot['refund_amount'] ?? 0)->negate();

        if (! $hold instanceof AccountTransaction
            || (int) $hold->user_id !== (int) $payment->user_id
            || $hold->account_type !== 'cash'
            || $hold->event_type !== FinanceLedgerEventType::RECHARGE_REFUND
            || $hold->source_type !== 'payment'
            || (int) $hold->source_id !== (int) $payment->id
            || ! self::toMoney($hold->change_amount)->equals($expectedHoldMoney)) {
            throw new BusinessException('充值退款占用流水缺失或不一致，需人工核对');
        }

        return $hold;
    }

    /**
     * 读取支付单回调原始数据（支持审计镜像解压）。
     *
     * @return array<string, mixed>
     */
    public static function resolvePaymentRawCallback(Payment $payment, bool $allowAuditMirror = false): array
    {
        if ($allowAuditMirror) {
            $raw = $payment->getRawOriginal('callback_raw');
            $decoded = VersionedJson::decodeToArray($raw);
            if ($decoded !== null) {
                return VersionedJson::paymentCallback($decoded, 'payment');
            }
        }

        return self::asArray($payment->callback_raw);
    }

    /**
     * @return array<string, mixed>
     */
    private static function asArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function extractOriginalRefundAttempt(array $raw): array
    {
        return is_array($raw['original_refund'] ?? null) ? $raw['original_refund'] : [];
    }

    private function lockInvoiceForPayment(Payment $payment): void
    {
        $invoiceId = (int) Payment::query()->whereKey($payment->id)->value('invoice_id');
        if ($invoiceId > 0) {
            Invoice::query()->whereKey($invoiceId)->lockForUpdate()->first();
        }
    }

    private static function toMoney(mixed $value): Money
    {
        if (! is_numeric($value)) {
            return Money::zero();
        }

        return Money::fromYuan(number_format(round((float) $value, 2), 2, '.', ''));
    }
}
