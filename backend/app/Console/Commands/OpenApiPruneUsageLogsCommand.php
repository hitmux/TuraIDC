<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ApiKeyUsageLog;
use App\Services\OpenApi\OpenApiConfig;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class OpenApiPruneUsageLogsCommand extends Command
{
    /** 单批删除上限：分批删除避免长事务/长锁（MySQL 5.7 兼容口径） */
    private const CHUNK_SIZE = 2000;

    /** 默认同时清理的两个渠道，防止 api_key_usage_logs 单侧无限膨胀 */
    private const ALLOWED_CHANNELS = [
        ApiKeyUsageLog::CHANNEL_OPEN_API,
        ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM,
    ];

    protected $signature = 'open-api:prune-usage-logs
                            {--days= : 保留天数，留空则读 open_api.usage_log_retention_days（默认 90）}
                            {--channel= : 指定清理渠道（open_api / zjmf_upstream / all，默认同时清理两个渠道）}';

    protected $description = '按保留期归档删除 API 使用日志（同时覆盖 open_api 与 zjmf_upstream 渠道，防止 api_key_usage_logs 膨胀）';

    public function handle(OpenApiConfig $config): int
    {
        $daysOption = trim((string) $this->option('days'));
        if ($daysOption !== '') {
            $retentionDays = max((int) $daysOption, 1);
        } else {
            $retentionDays = $config->usageLogRetentionDays();
        }

        $channels = $this->resolveChannels((string) $this->option('channel'));
        if ($channels === null) {
            return self::FAILURE;
        }

        $cutoff = CarbonImmutable::now()->subDays($retentionDays);
        $cutoffDateTime = $cutoff->toDateTimeString();
        $totalDeleted = 0;
        $deletedByChannel = [];

        foreach ($channels as $channel) {
            $channelDeleted = 0;

            do {
                $deleted = ApiKeyUsageLog::query()
                    ->where('channel', $channel)
                    ->where('created_at', '<', $cutoffDateTime)
                    ->limit(self::CHUNK_SIZE)
                    ->delete();
                $channelDeleted += (int) $deleted;
            } while ((int) $deleted === self::CHUNK_SIZE);

            $deletedByChannel[$channel] = $channelDeleted;
            $totalDeleted += $channelDeleted;
        }

        $this->line(sprintf(
            'API 使用日志清理完成（渠道：%s）：保留 %d 天，删除 %d 条',
            implode(',', $channels),
            $retentionDays,
            $totalDeleted
        ));

        if ($totalDeleted > 0) {
            Log::info('[open-api] 使用日志定期清理完成', [
                'channels' => $channels,
                'retention_days' => $retentionDays,
                'deleted' => $totalDeleted,
                'deleted_by_channel' => $deletedByChannel,
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>|null
     */
    private function resolveChannels(string $channelOption): ?array
    {
        $normalized = strtolower(trim($channelOption));
        if ($normalized === '' || $normalized === 'all') {
            return self::ALLOWED_CHANNELS;
        }

        $requested = array_values(array_unique(array_filter(array_map(
            static fn (string $item): string => strtolower(trim($item)),
            explode(',', $normalized)
        ))));

        if ($requested === []) {
            return self::ALLOWED_CHANNELS;
        }

        foreach ($requested as $channel) {
            if (! in_array($channel, self::ALLOWED_CHANNELS, true)) {
                $this->error(sprintf('不支持的日志渠道：%s（仅支持 open_api、zjmf_upstream 或 all）', $channel));

                return null;
            }
        }

        return $requested;
    }
}
