<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Services\Automation\Heartbeat\Contracts\HalfMinuteScheduledTask;
use App\Services\Automation\ServiceStatusSyncService;

final class ZjmfPendingServiceSyncTask extends ZjmfActiveServiceSyncTask implements HalfMinuteScheduledTask
{
    public const KEY = 'sync-zjmf-finance-pending-services';

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'ZJMF 财务待开通和缺 IP 实例同步';
    }

    public function description(): string
    {
        return '每 30 秒检查待开通实例和仍应分配 IP 的已开通实例；云电脑仍检查开通状态。';
    }

    public function triggers(): array
    {
        return [];
    }

    protected function scope(): string
    {
        return ServiceStatusSyncService::SYNC_FAST_PROVISIONING;
    }
}
