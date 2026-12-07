<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Services\Automation\Heartbeat\Contracts\ScheduledTask;
use App\Services\Automation\Heartbeat\Data\TaskContext;
use App\Services\Automation\Heartbeat\ScheduleRule;
use App\Services\Automation\Heartbeat\ScheduleTaskRunRepository;
use App\Services\Automation\Heartbeat\UpstreamSyncResult;
use App\Services\Automation\ServiceStatusSyncService;
use App\Services\Upstream\ProviderKey;

class ZjmfActiveServiceSyncTask implements ScheduledTask
{
    public const KEY = 'sync-zjmf-finance-active-services';

    public function __construct(
        private readonly ServiceStatusSyncService $serviceStatusSyncService,
        private readonly ScheduleTaskRunRepository $taskRuns,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'ZJMF 财务已开通实例同步';
    }

    public function description(): string
    {
        return '每 30 分钟轮询最多 20 台已有 IP 的已开通实例，跳过无需分配 IP 的云电脑。';
    }

    public function category(): string
    {
        return '供应商接口';
    }

    public function triggers(): array
    {
        return [ScheduleRule::everyTicks(2, 1)];
    }

    public function handle(TaskContext $context): array
    {
        $summary = $this->serviceStatusSyncService->handleProvider(
            ProviderKey::ZJMF_FINANCE_API,
            onlyServiceIds: UpstreamSyncResult::retryIds($this->taskRuns->retrySummary($context->taskRunId)),
            scope: $this->scope(),
        );

        return UpstreamSyncResult::complete($summary, (int) $summary['synced'], (int) $summary['failed']);
    }

    protected function scope(): string
    {
        return ServiceStatusSyncService::SYNC_ACTIVE_INVENTORY;
    }

    public function queue(): string
    {
        return (string) config('queue.turaidc_schedule_fast_queue', 'automation-fast');
    }

    public function timeout(): int
    {
        return 300;
    }

    public function lockTtlSeconds(): int
    {
        return 360;
    }

    public function manualTriggerable(): bool
    {
        return true;
    }
}
