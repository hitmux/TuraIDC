<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\BusinessException;
use App\Services\Finance\PaymentService;
use Illuminate\Console\Command;

class ReconcileOriginalRefundCommand extends Command
{
    protected $signature = 'finance:reconcile-original-refund
        {payment_id? : 支付记录 ID，未提供时列出最多 200 条未决退款}
        {--outcome= : 已人工核实的 success 或 failed，绝不调用网关}
        {--evidence= : 人工核对依据，写入支付审计记录}';

    protected $description = '只登记人工核实的原路退款结果；不发送或重试退款请求';

    public function handle(PaymentService $payments): int
    {
        $paymentId = $this->argument('payment_id');
        $outcome = trim((string) $this->option('outcome'));
        if ($outcome === '') {
            $this->line(json_encode($payments->inspectOriginalRefunds($paymentId !== null ? (int) $paymentId : null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($paymentId === null || ! ctype_digit((string) $paymentId) || (int) $paymentId <= 0) {
            $this->error('登记结果时必须指定有效 payment_id');

            return self::FAILURE;
        }
        try {
            $result = $payments->reconcileOriginalRefund((int) $paymentId, $outcome, (string) $this->option('evidence'));
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (BusinessException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
