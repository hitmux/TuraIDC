<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SecurityEmailBlock;
use App\Services\Security\EmailPolicyService;
use Illuminate\Console\Command;

/**
 * 邮箱黑名单运维命令：管理动态黑名单、回填 canonical_email、迁服后全量存量封杀、离线编译 OPcache 静态威胁库。
 */
class SecurityEmailBanCommand extends Command
{
    protected $signature = 'security:email-ban
        {action : list|add|remove|enforce-existing|backfill-canonical|compile-feed}
        {target? : 目标邮箱、域名或记录 ID}
        {--type=canonical : 匹配类型：exact|canonical|domain}
        {--reason= : 封禁原因}
        {--input= : compile-feed 使用的输入文本/CSV 文件路径（可逗号分隔多个文件）}
        {--output= : compile-feed 输出 PHP 哈希表文件路径，默认读取配置}';

    protected $description = '管理邮箱黑名单、回填 canonical_email、全量封杀存量黑名单账号及编译 OPcache 静态威胁库';

    public function handle(EmailPolicyService $emailPolicy): int
    {
        $action = strtolower(trim((string) $this->argument('action')));

        return match ($action) {
            'list' => $this->handleList(),
            'add' => $this->handleAdd($emailPolicy),
            'remove' => $this->handleRemove($emailPolicy),
            'enforce-existing' => $this->handleEnforceExisting($emailPolicy),
            'backfill-canonical' => $this->handleBackfillCanonical($emailPolicy),
            'compile-feed' => $this->handleCompileFeed($emailPolicy),
            default => $this->failWithUsage($action),
        };
    }

    private function handleList(): int
    {
        $rows = SecurityEmailBlock::query()
            ->active()
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'match_type', 'pattern', 'source', 'reason', 'expires_at']);

        $this->table(
            ['ID', '类型', '规则', '来源', '原因', '过期时间'],
            $rows->toBase()->map(static fn (SecurityEmailBlock $row): array => [
                $row->id,
                $row->match_type,
                $row->pattern,
                $row->source,
                $row->reason,
                $row->expires_at?->format('Y-m-d H:i:s') ?? '永久',
            ])->all()
        );

        return self::SUCCESS;
    }

    private function handleAdd(EmailPolicyService $emailPolicy): int
    {
        $target = trim((string) ($this->argument('target') ?? ''));
        if ($target === '') {
            $this->error('请提供要封禁的邮箱或域名，例如：php artisan security:email-ban add user@example.com');

            return self::FAILURE;
        }

        $result = $emailPolicy->ban(
            rawTarget: $target,
            matchType: (string) $this->option('type'),
            source: SecurityEmailBlock::SOURCE_MANUAL,
            reason: (string) ($this->option('reason') ?? '命令行手动封禁'),
            enforceExistingUsers: true,
        );

        $this->info(sprintf(
            '已拉黑 [%s] %s，联动停用账号 %d 个、吊销 Token %d 条、禁用 API Key %d 个。',
            $result['block']->match_type,
            $result['block']->pattern,
            $result['disabled_users'],
            $result['revoked_tokens'],
            $result['disabled_api_keys'],
        ));

        return self::SUCCESS;
    }

    private function handleRemove(EmailPolicyService $emailPolicy): int
    {
        $target = trim((string) ($this->argument('target') ?? ''));
        if ($target === '' || ! ctype_digit($target)) {
            $this->error('请提供要停用的黑名单记录 ID（可通过 list 查看）');

            return self::FAILURE;
        }

        if (! $emailPolicy->unbanById((int) $target)) {
            $this->error('未找到对应黑名单记录：'.$target);

            return self::FAILURE;
        }

        $this->info('已停用黑名单记录 #'.$target);

        return self::SUCCESS;
    }

    private function handleEnforceExisting(EmailPolicyService $emailPolicy): int
    {
        $stats = $emailPolicy->enforceAllBannedUsers();
        $this->info(sprintf(
            '存量扫描完成：检查 %d 个账号，新停用 %d 个，吊销 Token %d 条，禁用 API Key %d 个。',
            $stats['scanned'],
            $stats['disabled_users'],
            $stats['revoked_tokens'],
            $stats['disabled_api_keys'],
        ));

        return self::SUCCESS;
    }

    private function handleBackfillCanonical(EmailPolicyService $emailPolicy): int
    {
        $updated = $emailPolicy->backfillCanonicalEmails();
        $this->info('已回填 users.canonical_email 记录数：'.$updated);

        return self::SUCCESS;
    }

    private function handleCompileFeed(EmailPolicyService $emailPolicy): int
    {
        $inputOpt = trim((string) ($this->option('input') ?? ''));
        if ($inputOpt === '') {
            $this->error('请通过 --input=/path/to/list.txt 指定邮箱黑名单源文件');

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
        $result = $emailPolicy->compileFeedFile($lines, $output !== '' ? $output : null);
        $this->info(sprintf('已编译 %d 条规范化邮箱至 OPcache 静态表：%s', $result['count'], $result['path']));

        return self::SUCCESS;
    }

    private function failWithUsage(string $action): int
    {
        $this->error('不支持的操作：'.$action.'（可选：list|add|remove|enforce-existing|backfill-canonical|compile-feed）');

        return self::FAILURE;
    }
}
