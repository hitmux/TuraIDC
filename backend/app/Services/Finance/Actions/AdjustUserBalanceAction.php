<?php

declare(strict_types=1);

namespace App\Services\Finance\Actions;

use App\Constants\FinanceLedgerEventType;
use App\Exceptions\BusinessException;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\RechargeRecord;
use App\Models\User;
use App\Services\Finance\FinanceDocumentService;
use App\Services\Finance\InvoiceService;
use App\Services\User\AccountService;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 管理员手动余额调账动作（正数增加、负数扣减）。
 *
 * 幂等与并发语义：
 * - `$context['idempotency_key']` 必填，缺键立即拒绝，避免双击/超时重试重复动账；
 * - 外层使用按 `(user_id, sha1(idempotency_key))` 分片的分布式锁串行化同键请求；
 * - 命中既有 `(user_id, idempotency_key)` 账单时，校验金额（精确到分）与方向一致后直接回放原单据；
 * - 事务内对 User 行加悲观锁，全部余额算术使用 Money 整数分值对象避免浮点误差。
 */
final readonly class AdjustUserBalanceAction
{
    public function __construct(
        private AccountService $accountService,
        private InvoiceService $invoiceService,
        private FinanceDocumentService $financeDocumentService,
    ) {}

    /**
     * 执行手动调账并落库流水、账单及充值凭证。
     *
     * @param  array<string, mixed>  $context
     * @return array{invoice: ?Invoice, transaction: AccountTransaction, recharge_record: ?RechargeRecord}
     */
    public function execute(
        User $user,
        float $amount,
        string $remark = '管理员手动调整',
        array $context = [],
    ): array {
        if ($amount == 0.0) {
            throw new BusinessException('调整金额不能为 0');
        }

        $userId = (int) $user->id;
        $idempotencyKey = trim((string) ($context['idempotency_key'] ?? ''));

        if ($idempotencyKey === '') {
            throw new BusinessException('请求缺少幂等标识，请刷新页面后重试');
        }

        $targetMoney = self::toMoney($amount);
        if ($targetMoney->isZero()) {
            throw new BusinessException('调整金额不能为 0');
        }

        // 追踪号缺省时由幂等键派生：重放时靠它把账单和流水对回同一次调账
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        $resolvedTraceId = $traceId !== ''
            ? $traceId
            : 'admin-balance-adjust:'.substr(sha1($idempotencyKey), 0, 32);
        $context['trace_id'] = $resolvedTraceId;

        /** @var array{invoice: ?Invoice, transaction: AccountTransaction, recharge_record: ?RechargeRecord} $result */
        $result = Cache::lock('lock:user:balance-adjust:'.$userId.':'.sha1($idempotencyKey), 20)->block(5, function () use (
            $userId,
            $targetMoney,
            $remark,
            $context,
            $idempotencyKey,
            $resolvedTraceId,
        ): array {
            $replayed = $this->resolveReplayedAdjustment($userId, $idempotencyKey, $targetMoney);
            if ($replayed !== null) {
                return $replayed;
            }

            return DB::transaction(function () use (
                $userId,
                $targetMoney,
                $remark,
                $context,
                $idempotencyKey,
                $resolvedTraceId,
            ): array {
                /** @var User $lockedUser */
                $lockedUser = User::query()->lockForUpdate()->findOrFail($userId);
                $currentBalanceMoney = self::toMoney($this->accountService->cashBalance($lockedUser, true));
                $newBalanceMoney = $currentBalanceMoney->add($targetMoney);

                if ($newBalanceMoney->isNegative()) {
                    throw new BusinessException(
                        '扣减后余额不足，当前余额 ¥'.number_format((float) $currentBalanceMoney->toYuanString(), 2)
                        .'，扣减 ¥'.number_format((float) $targetMoney->abs()->toYuanString(), 2)
                    );
                }

                $balanceAfter = $this->accountService->setCashBalance($lockedUser, (float) $newBalanceMoney->toYuanString());
                $isCredit = $targetMoney->isPositive();

                $eventType = $isCredit
                    ? FinanceLedgerEventType::MANUAL_RECHARGE
                    : FinanceLedgerEventType::MANUAL_DEDUCTION;

                $operatorForLog = trim((string) ($context['operator_name'] ?? ''));
                $transaction = AccountTransaction::query()->create([
                    'user_id' => (int) $lockedUser->id,
                    'account_type' => 'cash',
                    'event_type' => $eventType,
                    'change_amount' => $targetMoney->toYuanString(),
                    'balance_after' => $balanceAfter,
                    'source_type' => 'manual_adjustment',
                    'source_id' => (int) $lockedUser->id,
                    'origin_type' => 'manual_adjustment',
                    'origin_id' => (int) $lockedUser->id,
                    'remark' => $remark,
                    'operator' => $operatorForLog !== '' ? $operatorForLog : null,
                    'trace_id' => $resolvedTraceId,
                ]);

                $operatorName = trim((string) ($context['operator_name'] ?? $context['operator'] ?? ''));
                $absAmountFloat = (float) $targetMoney->abs()->toYuanString();

                $invoice = $isCredit
                    ? $this->invoiceService->createForRecharge($lockedUser, $absAmountFloat, null, $remark, $resolvedTraceId, $idempotencyKey)
                    : $this->invoiceService->createForDeduction($lockedUser, $absAmountFloat, $remark, $resolvedTraceId, $idempotencyKey);

                $invoice->forceFill([
                    'remark' => $remark,
                    'operator' => $operatorName !== '' ? $operatorName : null,
                ])->save();

                $rechargeRecord = null;
                if ($isCredit) {
                    $rechargeRecord = $this->financeDocumentService->recordRecharge(
                        $invoice,
                        null,
                        $transaction,
                        'admin_recharge',
                        [
                            'record_remark' => '管理员手工充值',
                            'operator_type' => (string) ($context['operator_type'] ?? 'admin'),
                            'operator_id' => $context['operator_id'] ?? null,
                            'operator_name' => $operatorName,
                            'trace_id' => $resolvedTraceId,
                        ],
                    );
                }

                return [
                    'invoice' => $invoice->fresh(),
                    'transaction' => $transaction,
                    'recharge_record' => $rechargeRecord,
                ];
            });
        });

        return $result;
    }

    /**
     * 幂等重放查询：命中同一 `(user_id, idempotency_key)` 时校验金额与方向一致后返回原单据。
     *
     * @return array{invoice: ?Invoice, transaction: AccountTransaction, recharge_record: ?RechargeRecord}|null
     */
    private function resolveReplayedAdjustment(int $userId, string $idempotencyKey, Money $targetMoney): ?array
    {
        $invoice = Invoice::query()
            ->where('user_id', $userId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if (! $invoice instanceof Invoice) {
            return null;
        }

        $invoiceAmountMoney = self::toMoney($invoice->amount);
        if (! $invoiceAmountMoney->equals($targetMoney->abs())) {
            throw new BusinessException('该幂等标识已用于另一笔余额调整，请刷新页面后重试');
        }

        $transaction = AccountTransaction::query()
            ->where('user_id', $userId)
            ->where('trace_id', (string) ($invoice->trace_id ?? ''))
            ->whereIn('event_type', [
                FinanceLedgerEventType::MANUAL_RECHARGE,
                FinanceLedgerEventType::MANUAL_DEDUCTION,
            ])
            ->latest('id')
            ->first();

        if (! $transaction instanceof AccountTransaction) {
            // 账单存在而流水缺失属于数据异常，宁可拒绝也不重复动账
            throw new BusinessException('该幂等标识对应的余额流水缺失，请联系管理员核查后再试');
        }

        $expectedEventType = $targetMoney->isPositive()
            ? FinanceLedgerEventType::MANUAL_RECHARGE
            : FinanceLedgerEventType::MANUAL_DEDUCTION;
        if ($transaction->event_type !== $expectedEventType) {
            throw new BusinessException('该幂等标识已用于相反方向的余额调整，请刷新页面后重试');
        }

        $rechargeRecord = (int) $invoice->id > 0
            ? RechargeRecord::query()->where('invoice_id', (int) $invoice->id)->first()
            : null;

        return [
            'invoice' => $invoice->fresh(),
            'transaction' => $transaction,
            'recharge_record' => $rechargeRecord,
        ];
    }

    private static function toMoney(mixed $value): Money
    {
        if (! is_numeric($value)) {
            return Money::zero();
        }

        return Money::fromYuan(number_format(round((float) $value, 2), 2, '.', ''));
    }
}
