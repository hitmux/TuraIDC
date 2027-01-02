<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ClientServiceConsole\SecurityGroupOwnershipBackfillService;
use Illuminate\Console\Command;

class BackfillOwnedSecurityGroupIdsCommand extends Command
{
    protected $signature = 'security-group:backfill-owned-ids
        {--service-id= : 仅回填指定服务 ID}
        {--dry-run : 仅统计预览，不写入数据库}';

    protected $description = '从历史安全组创建/删除操作日志回填 services.provision_data.owned_security_group_ids（忽略 apply 与名称）';

    public function handle(SecurityGroupOwnershipBackfillService $backfillService): int
    {
        $rawServiceId = trim((string) ($this->option('service-id') ?? ''));
        $serviceId = null;
        if ($rawServiceId !== '') {
            if (! ctype_digit($rawServiceId) || (int) $rawServiceId <= 0) {
                $this->error('参数 --service-id 必须为正整数');

                return self::FAILURE;
            }
            $serviceId = (int) $rawServiceId;
        }

        $dryRun = (bool) $this->option('dry-run');
        $summary = $backfillService->backfill($serviceId, $dryRun);

        $mode = $dryRun ? 'dry-run' : 'apply';
        $this->info(sprintf(
            '[security-group:backfill-owned-ids] mode=%s scanned_logs=%d matched_services=%d updated_services=%d backfilled_group_links=%d',
            $mode,
            $summary['scanned_logs'],
            $summary['matched_services'],
            $summary['updated_services'],
            $summary['backfilled_group_links'],
        ));

        return self::SUCCESS;
    }
}
