<?php

declare(strict_types=1);

namespace App\Services\Automation\Heartbeat;

final class UpstreamSyncResult
{
    public static function complete(array $summary, int $synced, int $failed): array
    {
        $summary['outcome'] = match (true) {
            $failed > 0 && $synced > 0 => 'partial_failure',
            $failed > 0 => 'failure',
            $synced > 0 => 'success',
            default => 'no_work',
        };

        if ($failed > 0) {
            throw new ScheduleTaskIncomplete($summary);
        }

        return $summary;
    }

    /** @return list<int>|null 空列表表示本类对象上一轮无失败；null 表示开始新一轮扫描。 */
    public static function retryIds(?array $summary): ?array
    {
        return $summary === null ? null : array_map('intval', array_keys($summary['failures'] ?? []));
    }
}
