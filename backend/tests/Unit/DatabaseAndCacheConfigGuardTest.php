<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 纯内存静态守卫：验证迁移归位、幂等守卫、配置非空默认前缀、队列 after_commit
 * 与 AdminLogService/Setting 静态安全约定（不连接数据库）。
 */
class DatabaseAndCacheConfigGuardTest extends TestCase
{
    public function test_agent_credential_migration_is_relocated_and_plugin_migration_island_removed(): void
    {
        $backendRoot = dirname(__DIR__, 2);

        $this->assertFileExists($backendRoot.'/database/migrations/2026_11_17_000001_protect_agent_api_credentials.php');
        $this->assertDirectoryDoesNotExist($backendRoot.'/plugins/addons/zjmf_bridge/database');
    }

    public function test_guarded_migrations_declare_schema_idempotency_guards_and_no_drops_in_up(): void
    {
        $backendRoot = dirname(__DIR__, 2);
        $migrations = [
            '2026_08_25_120000_add_zjmf_upstream_api_to_users.php',
            '2026_08_26_100000_create_zjmf_upstream_bindings_table.php',
            '2026_09_05_000001_add_default_discount_rate_to_agent_groups.php',
            '2026_09_12_000001_add_idempotency_key_to_invoices.php',
            '2026_09_16_000001_add_security_columns_to_users_upstream_api.php',
            '2026_10_26_000001_create_ai_assistant_tables.php',
            '2026_11_17_000001_add_api_access_approval.php',
            '2026_11_17_000001_protect_agent_api_credentials.php',
            '2026_11_17_000002_create_ticket_callback_receipts.php',
            '2026_11_21_210000_create_mofang_migration_evidence_table.php',
            '2026_12_12_000001_create_customer_group_discount_tables.php',
            '2026_12_18_000001_add_audit_performance_and_integrity_indexes.php',
        ];

        foreach ($migrations as $filename) {
            $path = $backendRoot.'/database/migrations/'.$filename;
            $this->assertFileExists($path, "迁移文件不存在：{$filename}");
            $source = (string) file_get_contents($path);

            $this->assertMatchesRegularExpression('/Schema::has(Table|Column|Columns|Index)\s*\(/', $source, "{$filename} 缺少幂等守卫");

            if (preg_match('/public function up\(\): void\s*\{(?<body>[\s\S]*?)\n    \}/', $source, $matches)) {
                $upBody = $matches['body'];
                $this->assertDoesNotMatchRegularExpression('/->drop(Column|Columns|Table|Index|Unique|Foreign)\s*\(|Schema::drop(IfExists)?\s*\(/', $upBody, "{$filename} 的 up() 禁止删表/删列/删索引");
            }
        }
    }

    public function test_database_and_queue_configs_have_safe_defaults(): void
    {
        $backendRoot = dirname(__DIR__, 2);

        /** @var array<string, mixed> $database */
        $database = require $backendRoot.'/config/database.php';
        $this->assertNotSame('', (string) ($database['redis']['options']['prefix'] ?? ''));

        /** @var array<string, mixed> $queue */
        $queue = require $backendRoot.'/config/queue.php';
        $this->assertTrue((bool) ($queue['connections']['database']['after_commit'] ?? false));
        $this->assertTrue((bool) ($queue['connections']['redis']['after_commit'] ?? false));

        $cacheSource = (string) file_get_contents($backendRoot.'/config/cache.php');
        $this->assertStringContainsString("'turaidc_cache_'", $cacheSource);
        $this->assertDoesNotMatchRegularExpression("/'prefix'\\s*=>\\s*env\\('CACHE_PREFIX',\\s*''\\)\\s*,/", $cacheSource);

        $logArchiveSource = (string) file_get_contents($backendRoot.'/config/log_archive.php');
        $this->assertStringContainsString("'pt_archiver_timeout_seconds'", $logArchiveSource);
    }

    public function test_admin_log_service_has_no_raw_like_wildcards_and_setting_has_no_static_private_calls(): void
    {
        $backendRoot = dirname(__DIR__, 2);

        $adminLogSource = (string) file_get_contents($backendRoot.'/app/Services/System/AdminLogService.php');
        $this->assertStringNotContainsString('"%{$keyword}%"', $adminLogSource);
        $this->assertDoesNotMatchRegularExpression("/'like'\\s*,\\s*'%'\\s*\\./", $adminLogSource);

        $settingSource = (string) file_get_contents($backendRoot.'/app/Models/Setting.php');
        foreach ([
            'getGroupRawValues',
            'normalizeDisplayValue',
            'decodeValue',
            'writeValue',
            'forgetGroupCache',
            'encodeValue',
            'settingsTableExists',
            'groupCacheKey',
            'markSettingsTableMissing',
        ] as $privateMethod) {
            $this->assertStringNotContainsString(
                'static::'.$privateMethod.'(',
                $settingSource,
                "Setting::{$privateMethod}() 应使用 self:: 而非 static::"
            );
        }
    }
}
