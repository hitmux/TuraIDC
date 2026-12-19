<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Addons\AutoRefundSettlementRecovery;
use App\Services\Addons\AutoRefundPluginResolver;
use Illuminate\Console\Command;

class RecoverAutoRefundSettlementsCommand extends Command
{
    protected $signature = 'auto-refund:recover-settlements
        {application_id? : 本地自助退款申请 ID}
        {--apply : 根据已落库账务证据收口指定申请}';

    protected $description = '扫描或按单收口未完成的自助退款结算';

    public function handle(AutoRefundPluginResolver $resolver): int
    {
        $applicationId = $this->argument('application_id');
        $apply = (bool) $this->option('apply');
        if (($applicationId !== null && (! ctype_digit((string) $applicationId) || (int) $applicationId <= 0))
            || ($apply && $applicationId === null)) {
            $this->error('请提供有效申请 ID。写入时必须指定申请。');

            return self::INVALID;
        }

        $plugin = $resolver->resolve();
        if (! $plugin instanceof AutoRefundSettlementRecovery) {
            $this->error('自助退款插件暂不可用');

            return self::FAILURE;
        }

        $rows = $plugin->recoverSettlements($applicationId === null ? null : (int) $applicationId, $apply);
        $this->table(['申请', '账单', '操作人', '金额', '核对结果'], array_map(
            fn (array $row): array => [$row['application_id'], $row['invoice_id'], $row['operator_id'], $row['amount'], $row['state']],
            $rows
        ));

        return $apply && ($rows === [] || $rows[0]['state'] === 'unconfirmed') ? self::FAILURE : self::SUCCESS;
    }
}
