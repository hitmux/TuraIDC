<?php

declare(strict_types=1);

namespace App\Services\System\Concerns;

use App\Models\MessageLog;
use App\Models\ScheduleRunLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

trait HandlesAdminLogCleanup
{
    public function getCleanupOverview(): array
    {
        $logPath = storage_path('logs/laravel.log');
        $fileModifiedAt = is_file($logPath) ? (int) filemtime($logPath) : 0;
        $fileSize = is_file($logPath) ? (int) filesize($logPath) : 0;
        $cacheVersion = (int) Cache::get(self::CLEANUP_OVERVIEW_CACHE_VERSION_KEY, 1);
        $cacheKey = "admin_logs:cleanup_overview:{$cacheVersion}:{$fileModifiedAt}:{$fileSize}";

        return Cache::remember(
            $cacheKey,
            now()->addSeconds(self::CLEANUP_OVERVIEW_CACHE_TTL_SECONDS),
            function () use ($logPath) {
                $logEntries = $this->readLaravelLogEntries(10000);
                $taskLogCount = collect($logEntries)->whereNotNull('task_key')->count();
                $systemLogCount = collect($logEntries)->whereNull('task_key')->count();

                return [
                    'database' => [
                        'sms' => MessageLog::query()->where('channel', 'sms')->count(),
                        'email' => MessageLog::query()->where('channel', 'email')->count(),
                        'api' => $this->baseApiLogQuery()->count(),
                        'admin_login' => $this->baseAdminLoginLogQuery()->count(),
                        'business_audit' => $this->businessAuditLogCount(),
                        'schedule_run' => ScheduleRunLog::query()->count(),
                        'ticket_upstream' => Schema::hasTable('ticket_upstream_delivery_logs')
                            ? DB::table('ticket_upstream_delivery_logs')->count()
                            : 0,
                    ],
                    'file' => [
                        'path' => 'storage/logs/laravel.log',
                        'exists' => is_file($logPath),
                        'size_bytes' => is_file($logPath) ? (int) filesize($logPath) : 0,
                        'updated_at' => is_file($logPath) ? date('Y-m-d H:i:s', (int) filemtime($logPath)) : null,
                        'task_log_count' => $taskLogCount,
                        'runtime_log_count' => $systemLogCount,
                        'system_log_count' => $systemLogCount,
                    ],
                    'supported_cleanup_types' => [
                        ['value' => 'sms', 'label' => '短信日志'],
                        ['value' => 'email', 'label' => '邮件日志'],
                        ['value' => 'api', 'label' => 'API日志'],
                        ['value' => 'admin_login', 'label' => '管理员登录日志'],
                        ['value' => 'business_audit', 'label' => '系统日志（业务审计）'],
                        ['value' => 'schedule_run', 'label' => '调度执行日志'],
                        ['value' => 'ticket_upstream', 'label' => '工单推送日志'],
                        ['value' => 'task', 'label' => '自动任务日志'],
                        ['value' => 'runtime', 'label' => '运行日志'],
                        ['value' => 'all_db', 'label' => '全部数据库日志'],
                        ['value' => 'all_file', 'label' => '全部文件日志'],
                        ['value' => 'all', 'label' => '全部日志'],
                    ],
                ];
            }
        );
    }

    public function cleanup(array $payload): array
    {
        $type = trim((string) ($payload['type'] ?? ''));
        $keepDays = (int) ($payload['keep_days'] ?? 0);
        $cutoff = now()->subDays($keepDays)->startOfDay();
        $affected = [];

        if ($type === 'all' || $type === 'all_db') {
            DB::transaction(function () use ($cutoff, &$affected) {
                $affected['sms'] = MessageLog::query()->where('channel', 'sms')->where('created_at', '<', $cutoff)->delete();
                $affected['email'] = MessageLog::query()->where('channel', 'email')->where('created_at', '<', $cutoff)->delete();
                $affected['api'] = $this->baseApiLogQuery()
                    ->where('created_at', '<', $cutoff)
                    ->delete();
                $affected['admin_login'] = $this->baseAdminLoginLogQuery()
                    ->where('created_at', '<', $cutoff)
                    ->delete();
                $affected['business_audit'] = $this->deleteBusinessAuditLogsBefore($cutoff);
                $affected['schedule_run'] = ScheduleRunLog::query()->where('created_at', '<', $cutoff)->delete();
                $affected['ticket_upstream'] = $this->deleteTicketUpstreamLogsBefore($cutoff);
            });
        } else {
            DB::transaction(function () use ($type, $cutoff, &$affected) {
                if ($type === 'sms') {
                    $affected['sms'] = MessageLog::query()->where('channel', 'sms')->where('created_at', '<', $cutoff)->delete();
                }

                if ($type === 'email') {
                    $affected['email'] = MessageLog::query()->where('channel', 'email')->where('created_at', '<', $cutoff)->delete();
                }

                if ($type === 'api') {
                    $affected['api'] = $this->baseApiLogQuery()
                        ->where('created_at', '<', $cutoff)
                        ->delete();
                }

                if ($type === 'admin_login') {
                    $affected['admin_login'] = $this->baseAdminLoginLogQuery()
                        ->where('created_at', '<', $cutoff)
                        ->delete();
                }

                if ($type === 'business_audit') {
                    $affected['business_audit'] = $this->deleteBusinessAuditLogsBefore($cutoff);
                }

                if ($type === 'schedule_run') {
                    $affected['schedule_run'] = ScheduleRunLog::query()->where('created_at', '<', $cutoff)->delete();
                }

                if ($type === 'ticket_upstream') {
                    $affected['ticket_upstream'] = $this->deleteTicketUpstreamLogsBefore($cutoff);
                }
            });
        }

        if ($type === 'all' || $type === 'all_file' || $type === 'task' || $type === 'runtime' || $type === 'system') {
            $fileCleanup = $this->cleanupFileLogs($type, $cutoff);
            $affected = array_merge($affected, $fileCleanup);
        }

        $this->bumpCleanupOverviewCacheVersion();

        return [
            'type' => $type,
            'keep_days' => $keepDays,
            'cutoff_at' => $cutoff->format('Y-m-d H:i:s'),
            'affected' => $affected,
        ];
    }

    private function cleanupFileLogs(string $type, Carbon $cutoff): array
    {
        $logsDir = storage_path('logs');
        $affected = [];

        if (is_link($logsDir) || ! is_dir($logsDir)) {
            return $affected;
        }

        $taskRemovedCount = 0;
        $systemRemovedCount = 0;
        $dailyFilesRemoved = 0;

        $singleLogPath = $logsDir.DIRECTORY_SEPARATOR.'laravel.log';
        if (! is_link($singleLogPath) && is_file($singleLogPath)) {
            $singleResult = $this->pruneSingleLogFile($singleLogPath, $type, $cutoff);
            $taskRemovedCount += $singleResult['task'];
            $systemRemovedCount += $singleResult['runtime'];
        }

        // 支持清理过期的 daily 日志文件（laravel-YYYY-MM-DD.log），拒绝跟随符号链接。
        $entries = @scandir($logsDir);
        if (is_array($entries)) {
            foreach ($entries as $filename) {
                if (preg_match('/^laravel-(\d{4}-\d{2}-\d{2})\.log$/', $filename, $matches) !== 1) {
                    continue;
                }

                $dailyPath = $logsDir.DIRECTORY_SEPARATOR.$filename;
                if (is_link($dailyPath) || ! is_file($dailyPath)) {
                    continue;
                }

                $fileDate = Carbon::createFromFormat('!Y-m-d', $matches[1]);
                if (! $fileDate instanceof Carbon || ! $fileDate->lt($cutoff)) {
                    continue;
                }

                if ($type === 'all' || $type === 'all_file') {
                    if (@unlink($dailyPath)) {
                        $dailyFilesRemoved++;
                    }

                    continue;
                }

                $dailyResult = $this->pruneSingleLogFile($dailyPath, $type, $cutoff);
                $taskRemovedCount += $dailyResult['task'];
                $systemRemovedCount += $dailyResult['runtime'];

                clearstatcache(true, $dailyPath);
                if (! is_link($dailyPath) && is_file($dailyPath) && (int) @filesize($dailyPath) === 0 && @unlink($dailyPath)) {
                    $dailyFilesRemoved++;
                }
            }
        }

        if ($type === 'task' || $type === 'all' || $type === 'all_file') {
            $affected['task'] = $taskRemovedCount;
        }
        if ($type === 'runtime' || $type === 'system' || $type === 'all' || $type === 'all_file') {
            $affected['runtime'] = $systemRemovedCount;
        }
        if ($dailyFilesRemoved > 0) {
            $affected['daily_files'] = $dailyFilesRemoved;
        }

        return $affected;
    }

    /**
     * 使用流式读取 + flock 排他锁清理单个日志文件，避免对大日志文件执行 file_get_contents 造成内存耗尽，
     * 并显式拒绝符号链接。
     *
     * 对仍在被 PHP-FPM / 队列 worker 追加写入的活跃日志文件（laravel.log 与当日 laravel-YYYY-MM-DD.log），
     * 在持有目标文件 LOCK_EX 的前提下执行同 inode copy-truncate，避免 rename() 替换 inode 导致并发写入
     * 落入已 unlink 的旧 inode 而静默丢失；历史已轮转归档文件继续使用临时文件原子 rename()。
     *
     * @return array{task: int, runtime: int}
     */
    private function pruneSingleLogFile(string $logPath, string $type, Carbon $cutoff): array
    {
        if (is_link($logPath) || ! is_file($logPath)) {
            return ['task' => 0, 'runtime' => 0];
        }

        $isActiveLog = $this->isActiveLogFile($logPath);
        $lockHandle = @fopen($logPath, $isActiveLog ? 'c+b' : 'rb');
        if (! is_resource($lockHandle)) {
            return ['task' => 0, 'runtime' => 0];
        }

        $taskRemovedCount = 0;
        $systemRemovedCount = 0;
        $tempPath = null;
        $outHandle = null;
        $replaced = false;

        try {
            if (! @flock($lockHandle, LOCK_EX)) {
                return ['task' => 0, 'runtime' => 0];
            }

            clearstatcache(true, $logPath);
            if (is_link($logPath) || ! is_file($logPath) || (int) @filesize($logPath) === 0) {
                return ['task' => 0, 'runtime' => 0];
            }

            $tempPath = dirname($logPath).DIRECTORY_SEPARATOR.'.'.basename($logPath).'.cleanup.'.bin2hex(random_bytes(8)).'.tmp';
            $outHandle = @fopen($tempPath, 'w+b');
            if (! is_resource($outHandle)) {
                return ['task' => 0, 'runtime' => 0];
            }

            $currentEntry = [];
            $writeFailed = false;

            $writeLines = static function (array $lines) use ($outHandle): bool {
                foreach ($lines as $entryLine) {
                    $chunk = $entryLine."\n";
                    $length = strlen($chunk);
                    $offset = 0;
                    while ($offset < $length) {
                        $written = fwrite($outHandle, $offset === 0 ? $chunk : substr($chunk, $offset));
                        if ($written === false || $written === 0) {
                            return false;
                        }
                        $offset += $written;
                    }
                }

                return true;
            };

            $flushEntry = function (array $entry) use ($type, $cutoff, $writeLines, &$taskRemovedCount, &$systemRemovedCount): bool {
                if ($entry === []) {
                    return true;
                }

                $logDate = $this->extractLogDate((string) $entry[0]);
                if ($logDate === null) {
                    return $writeLines($entry);
                }

                $isTaskLog = $this->isTaskLogLine(implode("\n", $entry));
                $shouldRemoveTask = ($type === 'task' || $type === 'all' || $type === 'all_file')
                    && $isTaskLog
                    && $logDate < $cutoff;
                $shouldRemoveSystem = ($type === 'runtime' || $type === 'system' || $type === 'all' || $type === 'all_file')
                    && ! $isTaskLog
                    && $logDate < $cutoff;

                if ($shouldRemoveTask) {
                    $taskRemovedCount++;

                    return true;
                }

                if ($shouldRemoveSystem) {
                    $systemRemovedCount++;

                    return true;
                }

                return $writeLines($entry);
            };

            rewind($lockHandle);
            while (($rawLine = fgets($lockHandle)) !== false) {
                $line = rtrim($rawLine, "\r\n");
                $logDate = $this->extractLogDate($line);
                if ($logDate !== null) {
                    if (! $flushEntry($currentEntry)) {
                        $writeFailed = true;
                    }
                    $currentEntry = [$line];

                    continue;
                }

                if ($currentEntry === []) {
                    if (! $writeLines([$line])) {
                        $writeFailed = true;
                    }

                    continue;
                }

                $currentEntry[] = $line;
            }

            if (! $flushEntry($currentEntry)) {
                $writeFailed = true;
            }

            fflush($outHandle);

            if (! $writeFailed && ($taskRemovedCount > 0 || $systemRemovedCount > 0) && ! $this->isSymlinkPath($logPath)) {
                if ($isActiveLog) {
                    // 同 inode 流式回写 + ftruncate：保留原 inode，避免并发写入旧 fd 的日志静默丢失；
                    // 仅在完整写回全部字节时截断，防止磁盘满等短写场景静默截断日志。
                    $expectedSize = ftell($outHandle);
                    rewind($outHandle);
                    rewind($lockHandle);
                    $copied = stream_copy_to_stream($outHandle, $lockHandle);
                    if ($expectedSize !== false && $copied !== false && $copied === $expectedSize) {
                        ftruncate($lockHandle, $copied);
                        fflush($lockHandle);
                    } else {
                        Log::error('[日志清理] 活跃日志文件回写字节数不完整，已中止截断', [
                            'path' => basename($logPath),
                            'expected_bytes' => $expectedSize,
                            'copied_bytes' => $copied,
                        ]);
                        $taskRemovedCount = 0;
                        $systemRemovedCount = 0;
                    }
                    fclose($outHandle);
                    $outHandle = null;
                } else {
                    fclose($outHandle);
                    $outHandle = null;
                    $perms = @fileperms($logPath);
                    @chmod($tempPath, $perms !== false ? ($perms & 0777) : 0640);
                    if (@rename($tempPath, $logPath)) {
                        $replaced = true;
                    }
                }
            } else {
                fclose($outHandle);
                $outHandle = null;
            }
        } finally {
            if (is_resource($outHandle)) {
                fclose($outHandle);
            }
            if (! $replaced && is_string($tempPath) && is_file($tempPath)) {
                @unlink($tempPath);
            }
            @flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        return [
            'task' => $taskRemovedCount,
            'runtime' => $systemRemovedCount,
        ];
    }

    private function isActiveLogFile(string $logPath): bool
    {
        $base = basename($logPath);

        return $base === 'laravel.log' || $base === 'laravel-'.now()->format('Y-m-d').'.log';
    }

    private function isSymlinkPath(string $path): bool
    {
        clearstatcache(true, $path);

        return is_link($path);
    }

    private function businessAuditLogCount(): int
    {
        $activityCount = Schema::hasTable('activity_logs') ? DB::table('activity_logs')->count() : 0;
        $operationCount = Schema::hasTable('operation_logs')
            ? DB::table('operation_logs')
                ->whereRaw('action NOT REGEXP ?', [self::HTTP_ACTION_REGEXP])
                ->where('action', '<>', 'admin.login')
                ->count()
            : 0;

        return (int) $activityCount + (int) $operationCount;
    }

    private function deleteTicketUpstreamLogsBefore(Carbon $cutoff): int
    {
        if (! Schema::hasTable('ticket_upstream_delivery_logs')) {
            return 0;
        }

        return (int) DB::table('ticket_upstream_delivery_logs')
            ->where('occurred_at', '<', $cutoff)
            ->delete();
    }

    private function deleteBusinessAuditLogsBefore(Carbon $cutoff): int
    {
        $deleted = 0;

        if (Schema::hasTable('activity_logs')) {
            $deleted += DB::table('activity_logs')->where('created_at', '<', $cutoff)->delete();
        }

        if (Schema::hasTable('operation_logs')) {
            $deleted += DB::table('operation_logs')
                ->whereRaw('action NOT REGEXP ?', [self::HTTP_ACTION_REGEXP])
                ->where('action', '<>', 'admin.login')
                ->where('created_at', '<', $cutoff)
                ->delete();
        }

        return (int) $deleted;
    }

    private function bumpCleanupOverviewCacheVersion(): void
    {
        Cache::forever(
            self::CLEANUP_OVERVIEW_CACHE_VERSION_KEY,
            (int) Cache::get(self::CLEANUP_OVERVIEW_CACHE_VERSION_KEY, 1) + 1
        );
    }

    private function extractLogDate(string $line): ?Carbon
    {
        if (preg_match('/^\[([^\]]+)\]/', $line, $matches)) {
            try {
                return Carbon::parse(trim($matches[1]));
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function isTaskLogLine(string $line): bool
    {
        foreach (self::TASK_META as $meta) {
            foreach ($meta['log_keywords'] as $keyword) {
                if (str_contains($line, $keyword)) {
                    return true;
                }
            }
        }

        return false;
    }
}
