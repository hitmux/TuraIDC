<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Exceptions\BusinessException;
use App\Support\PrivateFileWriter;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Pdo\Mysql;
use RuntimeException;
use Throwable;

class DatabaseStatusService
{
    private const BACKUP_SUBDIR = 'database-backups';

    private const MAX_BACKUP_RETENTION = 10;

    private const OPTIMIZE_MINIMUM_FREE_BYTES = 8 * 1024 * 1024;

    private const OPTIMIZE_MINIMUM_FREE_RATIO = 0.10;

    private const OPTIMIZE_LOCK_KEY = 'system:database:optimize:lock';

    private const OPTIMIZE_LOCK_SECONDS = 60 * 60;

    private const OPTIMIZE_COOLDOWN_KEY = 'system:database:optimize:last_completed_at';

    private const OPTIMIZE_COOLDOWN_SECONDS = 30 * 60;

    public function __construct(
        private readonly DatabaseEngineeringService $engineering,
        private readonly OperationLogService $operationLogs,
    ) {}

    /**
     * @return array{
     *     database: string,
     *     list: list<array{name: string, rows: int, size_mb: float, update_time: ?string}>,
     *     total_count: int,
     *     total_rows: int,
     *     total_size_mb: float,
     *     optimization: array{candidate_count: int, estimated_reclaimable_mb: float, candidates: list<array{name: string, reclaimable_mb: float, fragmentation_ratio: float}>, cooldown_remaining_seconds: int, last_optimized_at: ?string}
     * }
     */
    public function status(): array
    {
        $tables = collect($this->engineering->tableSizeMetrics())
            ->map(fn (array $row): array => [
                'name' => (string) $row['table_name'],
                'rows' => (int) $row['table_rows'],
                'size_mb' => round((float) $row['size_mb'], 2),
                'update_time' => $row['update_time'] ? (string) $row['update_time'] : null,
            ])
            ->values()
            ->all();

        $totalRows = 0;
        $totalSizeMb = 0.0;

        foreach ($tables as $table) {
            $totalRows += (int) $table['rows'];
            $totalSizeMb += (float) $table['size_mb'];
        }

        $candidates = collect($this->engineering->optimizationCandidates(
            self::OPTIMIZE_MINIMUM_FREE_BYTES,
            self::OPTIMIZE_MINIMUM_FREE_RATIO,
        ))
            ->map(static fn (array $candidate): array => [
                'name' => (string) $candidate['table_name'],
                'reclaimable_mb' => round((float) $candidate['reclaimable_mb'], 2),
                'fragmentation_ratio' => round((float) $candidate['fragmentation_ratio'], 4),
            ])
            ->values()
            ->all();
        $cooldown = $this->optimizationCooldown();

        return [
            'database' => (string) DB::getDatabaseName(),
            'list' => $tables,
            'total_count' => count($tables),
            'total_rows' => $totalRows,
            'total_size_mb' => round($totalSizeMb, 2),
            'optimization' => [
                'candidate_count' => count($candidates),
                'estimated_reclaimable_mb' => round(collect($candidates)->sum('reclaimable_mb'), 2),
                'candidates' => $candidates,
                'cooldown_remaining_seconds' => $cooldown['remaining_seconds'],
                'last_optimized_at' => $cooldown['last_optimized_at'],
            ],
        ];
    }

    /**
     * @param  list<string>  $tables
     * @return array{id: string, status: string, message: string, detail: array<string, mixed>}
     */
    public function optimize(array $tables = [], ?int $actorId = null, ?string $ipAddress = null): array
    {
        $selectionMode = $tables === [] ? 'fragmentation' : 'manual';
        $lock = Cache::lock(self::OPTIMIZE_LOCK_KEY, self::OPTIMIZE_LOCK_SECONDS);

        if (! $lock->get()) {
            throw new BusinessException('数据库优化正在进行，请勿重复提交', 40900, 409);
        }

        try {
            if ($selectionMode === 'fragmentation') {
                $cooldown = $this->optimizationCooldown();
                if ($cooldown['remaining_seconds'] > 0) {
                    throw new BusinessException(
                        sprintf('数据库优化刚执行完毕，请在 %d 分钟后重试', (int) ceil($cooldown['remaining_seconds'] / 60)),
                        42900,
                        429,
                    );
                }
            }

            $selected = $selectionMode === 'fragmentation'
                ? $this->engineering->optimizableTables(
                    self::OPTIMIZE_MINIMUM_FREE_BYTES,
                    self::OPTIMIZE_MINIMUM_FREE_RATIO,
                )
                : $this->resolveBaseTables($tables);
            $optimized = [];
            $failed = [];

            foreach ($selected as $table) {
                try {
                    DB::statement('OPTIMIZE TABLE `'.str_replace('`', '``', $table).'`');
                    $optimized[] = $table;
                } catch (Throwable $exception) {
                    $failed[] = [
                        'table' => $table,
                        'message' => $exception->getMessage(),
                    ];
                }
            }

            $status = $failed === [] ? 'completed' : ($optimized === [] ? 'failed' : 'partial');
            $message = match ($status) {
                'completed' => $optimized === [] && $selectionMode === 'fragmentation'
                    ? '未发现需要优化的数据表'
                    : sprintf('已优化 %d 张数据表', count($optimized)),
                'partial' => sprintf('已优化 %d 张表，%d 张失败', count($optimized), count($failed)),
                default => '数据表优化失败',
            };

            if ($selectionMode === 'fragmentation' && $optimized !== []) {
                Cache::put(self::OPTIMIZE_COOLDOWN_KEY, now()->timestamp, self::OPTIMIZE_COOLDOWN_SECONDS);
            }

            $this->operationLogs->write(
                userId: $actorId,
                userType: 'admin',
                action: 'database.optimize',
                module: 'database',
                targetId: null,
                detail: [
                    'status' => $status,
                    'requested_tables' => array_values($tables),
                    'selection_mode' => $selectionMode,
                    'candidate_tables' => $selected,
                    'optimized_tables' => $optimized,
                    'failed_tables' => array_map(static fn (array $item): string => (string) $item['table'], $failed),
                    'failed_count' => count($failed),
                ],
                ipAddress: $ipAddress,
            );

            if ($status === 'failed') {
                throw new RuntimeException($failed[0]['message'] ?? $message);
            }

            return [
                'id' => 'database-optimize',
                'status' => $status,
                'message' => $message,
                'detail' => [
                    'optimized_count' => count($optimized),
                    'failed_count' => count($failed),
                    'selection_mode' => $selectionMode,
                    'optimized_tables' => $optimized,
                    'failed_tables' => $failed,
                ],
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{absolute_path: string, filename: string, size_bytes: int}
     */
    public function createBackup(?int $actorId = null, ?string $ipAddress = null): array
    {
        $connection = DB::connection();
        $driver = (string) $connection->getDriverName();

        if ($driver !== 'mysql') {
            throw new RuntimeException('当前仅支持 MySQL 数据库备份');
        }

        $config = $connection->getConfig();
        $database = (string) ($config['database'] ?? '');
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (int) ($config['port'] ?? 3306);
        $socket = (string) ($config['unix_socket'] ?? '');
        $sslCa = $socket === '' ? (string) ($config['options'][Mysql::ATTR_SSL_CA] ?? '') : '';
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        if ($database === '' || str_starts_with($database, '-') || $username === '') {
            throw new RuntimeException('数据库连接配置不完整，无法导出备份');
        }

        $directory = $this->backupDirectory();
        File::ensureDirectoryExists($directory, 0700);
        @chmod($directory, 0700);

        $filename = sprintf('backup_%s_%s.sql', date('YmdHis'), Str::lower(Str::random(6)));
        $absolutePath = $directory.DIRECTORY_SEPARATOR.$filename;
        $mysqldump = $this->resolveMysqldumpBinary();
        $defaultsFile = $this->writeTemporaryMysqlDefaultsFile($directory, $host, $port, $socket, $sslCa, $username, $password);
        $temporaryPath = dirname($defaultsFile).DIRECTORY_SEPARATOR.'.'.$filename.'.part';

        $command = [
            $mysqldump,
            '--defaults-file='.$defaultsFile,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            '--default-character-set=utf8mb4',
            '--result-file='.$temporaryPath,
        ];

        try {
            PrivateFileWriter::write($temporaryPath, '');
            // MySQL 即使用 --defaults-file 仍会读登录路径。
            $environment = ['MYSQL_TEST_LOGIN_FILE' => $defaultsFile.'.no-login'];
            $help = Process::timeout(10)->env($environment)->run([$mysqldump, '--no-defaults', '--help'])->output();
            if (str_contains($help, '--set-gtid-purged')) {
                $command[] = '--set-gtid-purged=OFF';
            }
            if (str_contains($help, '--column-statistics')) {
                $command[] = '--column-statistics=0';
            }
            if ($sslCa !== '') {
                $command[] = str_contains($help, '--ssl-mode') ? '--ssl-mode=VERIFY_IDENTITY' : '--ssl-verify-server-cert';
            }
            $command[] = $database;
            $result = Process::timeout(600)->env($environment)->run($command);

            if (! $result->successful() || File::size($temporaryPath) <= 0) {
                $rawError = trim($result->errorOutput() ?: $result->output());
                Log::error('[database] 导出数据库备份失败', [
                    'database' => $database,
                    'exit_code' => $result->exitCode(),
                    'error' => SensitiveDataSanitizer::sanitizeText($rawError),
                ]);

                throw new RuntimeException('导出数据库备份失败，请检查服务器日志与 mysqldump 配置');
            }
            if (! rename($temporaryPath, $absolutePath)) {
                throw new RuntimeException('无法发布数据库备份文件');
            }
        } finally {
            File::delete([$defaultsFile, $temporaryPath]);
        }

        $this->pruneOldBackups($directory);

        $sizeBytes = (int) File::size($absolutePath);

        $this->operationLogs->write(
            userId: $actorId,
            userType: 'admin',
            action: 'database.backup',
            module: 'database',
            targetId: null,
            detail: [
                'filename' => $filename,
                'size_bytes' => $sizeBytes,
                'database' => $database,
            ],
            ipAddress: $ipAddress,
        );

        return [
            'absolute_path' => $absolutePath,
            'filename' => $filename,
            'size_bytes' => $sizeBytes,
        ];
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function resolveBaseTables(array $tables): array
    {
        $available = $this->engineering->baseTables();
        $availableLookup = array_fill_keys($available, true);

        $requested = array_values(array_unique(array_filter(array_map(
            static fn (mixed $table): string => is_string($table) ? trim($table) : '',
            $tables
        ), static fn (string $table): bool => $table !== '')));

        if ($requested === []) {
            return $available;
        }

        $invalid = array_values(array_filter(
            $requested,
            static fn (string $table): bool => ! isset($availableLookup[$table])
        ));

        if ($invalid !== []) {
            throw new InvalidArgumentException('存在无效数据表：'.implode(', ', $invalid));
        }

        return $requested;
    }

    /**
     * @return array{remaining_seconds: int, last_optimized_at: ?string}
     */
    private function optimizationCooldown(): array
    {
        $completedAt = (int) Cache::get(self::OPTIMIZE_COOLDOWN_KEY, 0);
        if ($completedAt <= 0) {
            return ['remaining_seconds' => 0, 'last_optimized_at' => null];
        }

        $remainingSeconds = max(0, self::OPTIMIZE_COOLDOWN_SECONDS - (now()->timestamp - $completedAt));

        return [
            'remaining_seconds' => $remainingSeconds,
            'last_optimized_at' => now()->setTimestamp($completedAt)->toDateTimeString(),
        ];
    }

    private function backupDirectory(): string
    {
        return storage_path('app/private/'.self::BACKUP_SUBDIR);
    }

    private function resolveMysqldumpBinary(): string
    {
        $candidates = array_values(array_filter([
            env('MYSQLDUMP_PATH'),
            'D:\\BtSoft\\mysql\\MySQL8.0\\bin\\mysqldump.exe',
            'D:\\BtSoft\\mysql\\MySQL5.7\\bin\\mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
            'mysqldump',
        ], static fn (mixed $path): bool => is_string($path) && trim($path) !== ''));

        foreach ($candidates as $candidate) {
            $path = trim($candidate);
            if ($path === 'mysqldump') {
                return $path;
            }

            if (is_file($path)) {
                return $path;
            }
        }

        throw new RuntimeException('未找到 mysqldump，请配置 MYSQLDUMP_PATH 或安装 MySQL 客户端');
    }

    private function writeTemporaryMysqlDefaultsFile(
        string $directory,
        string $host,
        int $port,
        string $socket,
        string $sslCa,
        string $username,
        string $password,
    ): string {
        $directory = realpath($directory);
        if ($directory === false) {
            throw new RuntimeException('无法定位数据库备份目录');
        }
        $path = $directory.DIRECTORY_SEPARATOR.'.mysqldump_'.Str::lower(Str::random(16)).'.cnf';
        $connectionOptions = $socket !== ''
            ? ['protocol=socket', 'socket='.$this->escapeMysqlDefaultsValue($socket)]
            : ['host='.$this->escapeMysqlDefaultsValue($host), 'port='.(string) max(1, min(65535, $port))];
        if ($sslCa !== '') {
            $connectionOptions[] = 'ssl-ca='.$this->escapeMysqlDefaultsValue($sslCa);
        }
        $content = implode("\n", [
            '[client]',
            ...$connectionOptions,
            'user='.$this->escapeMysqlDefaultsValue($username),
            'password='.$this->escapeMysqlDefaultsValue($password),
            '',
        ]);

        PrivateFileWriter::write($path, $content);

        return $path;
    }

    private function escapeMysqlDefaultsValue(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new RuntimeException('数据库备份配置存在非法控制字符');
        }

        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"'.$escaped.'"';
    }

    private function pruneOldBackups(string $directory): void
    {
        $files = collect(File::files($directory))
            ->filter(static fn ($file): bool => str_ends_with(strtolower($file->getFilename()), '.sql'))
            ->sortByDesc(static fn ($file): int => $file->getMTime())
            ->values();

        foreach ($files->slice(self::MAX_BACKUP_RETENTION) as $file) {
            File::delete($file->getPathname());
        }
    }
}
