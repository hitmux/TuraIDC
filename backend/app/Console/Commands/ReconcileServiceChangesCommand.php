<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\BusinessException;
use App\Services\ClientServiceConsole\ServiceChangeRecovery;
use Illuminate\Console\Command;

class ReconcileServiceChangesCommand extends Command
{
    protected $signature = 'services:reconcile-changes
        {order_id? : 本地订单 ID}
        {--outcome= : 上游核对结果 applied、not_applied，或明确授权 retry}
        {--evidence= : 已核实的上游账单或实例交付依据}';

    protected $description = '扫描或按单收口升降配与流量包的未决履约';

    public function handle(ServiceChangeRecovery $recovery): int
    {
        $orderId = $this->argument('order_id');
        $outcome = $this->option('outcome');
        if ($orderId !== null && (! ctype_digit((string) $orderId) || (int) $orderId <= 0)) {
            return self::INVALID;
        }

        if ($outcome === null) {
            $this->table(['订单', '实例', '变更类型', '上游账单', '请求时间'], $recovery->inspect($orderId === null ? null : (int) $orderId));

            return self::SUCCESS;
        }

        if ($orderId === null) {
            $this->error('收口必须指定本地订单 ID');

            return self::INVALID;
        }

        try {
            $recovery->resolve((int) $orderId, (string) $outcome, (string) $this->option('evidence'));
        } catch (BusinessException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('订单核对结果已记录');

        return self::SUCCESS;
    }
}
