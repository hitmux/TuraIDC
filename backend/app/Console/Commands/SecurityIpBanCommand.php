<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SecurityIpBlock;
use App\Services\Security\IpBlockService;
use Illuminate\Console\Command;

/**
 * 危险 IP 黑名单运维与防自锁逃生命令。
 */
class SecurityIpBanCommand extends Command
{
    protected $signature = 'security:ip-ban
        {action : list|add|remove|clear-temp|flush-hits|compile-feed}
        {target? : 目标 IP、CIDR 或记录 ID}
        {--reason= : 封禁原因}
        {--ttl=0 : 临时封禁秒数，0 表示永久}
        {--sync-edge : 是否同步回推 SafeLine/Cloudflare}
        {--input= : compile-feed 使用的输入 IP/CIDR 文件路径（可逗号分隔）}
        {--output= : compile-feed 输出 PHP 静态文件路径，默认读取配置}';

    protected $description = '管理危险 IP 黑名单、执行防自锁解封、刷回命中计数及编译 OPcache 静态 IP 威胁库';

    public function handle(IpBlockService $ipBlocks): int
    {
        $action = strtolower(trim((string) $this->argument('action')));

        return match ($action) {
            'list' => $this->handleList(),
            'add' => $this->handleAdd($ipBlocks),
            'remove' => $this->handleRemove($ipBlocks),
            'clear-temp' => $this->handleClearTemp($ipBlocks),
            'flush-hits' => $this->handleFlushHits($ipBlocks),
            'compile-feed' => $this->handleCompileFeed($ipBlocks),
            default => $this->failWithUsage($action),
        };
    }

    private function handleList(): int
    {
        $rows = SecurityIpBlock::query()
            ->active()
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'match_type', 'target', 'source', 'reason', 'hit_count', 'expires_at']);

        $this->table(
            ['ID', '类型', '目标', '来源', '原因', '命中次数', '过期时间'],
            $rows->toBase()->map(static fn (SecurityIpBlock $row): array => [
                $row->id,
                $row->match_type,
                $row->target,
                $row->source,
                $row->reason,
                $row->hit_count,
                $row->expires_at?->format('Y-m-d H:i:s') ?? '永久',
            ])->all()
        );

        return self::SUCCESS;
    }

    private function handleAdd(IpBlockService $ipBlocks): int
    {
        $target = trim((string) ($this->argument('target') ?? ''));
        if ($target === '') {
            $this->error('请提供 IP 或 CIDR，例如：php artisan security:ip-ban add 203.0.113.10');

            return self::FAILURE;
        }

        $ttl = (int) $this->option('ttl');
        $expiresAt = $ttl > 0 ? now()->addSeconds($ttl) : null;

        $block = $ipBlocks->blockTarget(
            rawTarget: $target,
            source: SecurityIpBlock::SOURCE_MANUAL,
            reason: (string) ($this->option('reason') ?? '命令行手动封禁'),
            expiresAt: $expiresAt,
            syncToEdge: (bool) $this->option('sync-edge'),
        );

        $this->info(sprintf('已封禁 [%s] %s（#%d）', $block->match_type, $block->target, $block->id));

        return self::SUCCESS;
    }

    private function handleRemove(IpBlockService $ipBlocks): int
    {
        $target = trim((string) ($this->argument('target') ?? ''));
        if ($target === '') {
            $this->error('请提供要解封的 IP、CIDR 或记录 ID');

            return self::FAILURE;
        }

        $ok = ctype_digit($target)
            ? $ipBlocks->unblockById((int) $target)
            : $ipBlocks->unblockTarget($target);

        if (! $ok) {
            $ipBlocks->clearTempBan($target);
            $this->warn('持久化表中未找到匹配记录，已尝试清理对应临时封禁缓存：'.$target);

            return self::SUCCESS;
        }

        $this->info('已解封目标：'.$target);

        return self::SUCCESS;
    }

    private function handleClearTemp(IpBlockService $ipBlocks): int
    {
        $target = trim((string) ($this->argument('target') ?? ''));
        if ($target === '') {
            $this->error('请提供要清理临时封禁的 IP 地址');

            return self::FAILURE;
        }

        $ipBlocks->clearTempBan($target);
        $this->info('已清理临时封禁缓存：'.$target);

        return self::SUCCESS;
    }

    private function handleFlushHits(IpBlockService $ipBlocks): int
    {
        $updated = $ipBlocks->flushHitCounts();
        $this->info('已刷回 IP 拦截命中记录条数：'.$updated);

        return self::SUCCESS;
    }

    private function handleCompileFeed(IpBlockService $ipBlocks): int
    {
        $inputOpt = trim((string) ($this->option('input') ?? ''));
        if ($inputOpt === '') {
            $this->error('请通过 --input=/path/to/ips.txt 指定 IP/CIDR 源文件');

            return self::FAILURE;
        }

        $files = array_values(array_filter(array_map('trim', explode(',', $inputOpt))));
        $lines = [];
        foreach ($files as $file) {
            if (! is_file($file) || ! is_readable($file)) {
                $this->error('输入文件不可读：'.$file);

                return self::FAILURE;
            }
            $fileLines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($fileLines)) {
                foreach ($fileLines as $line) {
                    $lines[] = $line;
                }
            }
        }

        $output = trim((string) ($this->option('output') ?? ''));
        $result = $ipBlocks->compileFeedFile($lines, $output !== '' ? $output : null);
        $this->info(sprintf(
            '已编译静态 IP 威胁库（精确 IP: %d, IPv4 CIDR: %d, IPv6 CIDR: %d）：%s',
            $result['exact_count'],
            $result['ipv4_cidr_count'],
            $result['ipv6_cidr_count'],
            $result['path'],
        ));

        return self::SUCCESS;
    }

    private function failWithUsage(string $action): int
    {
        $this->error('不支持的操作：'.$action.'（可选：list|add|remove|clear-temp|flush-hits|compile-feed）');

        return self::FAILURE;
    }
}
