<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Install\InstallException;
use App\Services\Install\InstallService;
use Dotenv\Dotenv;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 安装向导公开地址校验与 .env 安全转义回归测试。
 *
 * 与 backend/scripts/build_frontends.mjs 保持同一套 URL 规则：
 * 同时支持四独立域名与单域名子路径（/console、/admin）部署，并禁止混合协议与非法路径。
 */
class InstallServiceValidationTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'app_name' => '图拉云',
            'app_url' => 'https://api.example.com',
            'frontend_url' => 'https://www.example.com',
            'client_console_url' => 'https://console.example.com',
            'admin_url' => 'https://admin.example.com',
            'db_host' => '127.0.0.1',
            'db_port' => 3306,
            'db_database' => 'turaidc_prod',
            'db_username' => 'turaidc',
            'db_password' => 'StrongPass#2026!',
            'redis_host' => '127.0.0.1',
            'redis_port' => 6379,
            'redis_password' => 'Redis$Secret2026',
            'admin_username' => 'admin_root',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'AdminPass#2026!',
        ], $overrides);
    }

    public function test_multi_domain_urls_pass_validation(): void
    {
        $service = app(InstallService::class);
        $normalized = $service->validatePayload($this->basePayload([
            'app_url' => 'https://API.Example.com/',
            'frontend_url' => 'https://WWW.Example.com/',
        ]));

        $this->assertSame('https://api.example.com', $normalized['app_url']);
        $this->assertSame('https://www.example.com', $normalized['frontend_url']);
        $this->assertSame('https://console.example.com', $normalized['client_console_url']);
        $this->assertSame('https://admin.example.com', $normalized['admin_url']);
    }

    public function test_database_host_accepts_a_hostname_and_bracketed_ipv6(): void
    {
        $service = app(InstallService::class);

        $this->assertSame('mysql_srv.local', $service->validatePayload($this->basePayload(['db_host' => 'mysql_srv.local']))['db_host']);
        $this->assertSame('::1', $service->validatePayload($this->basePayload(['db_host' => '[::1]']))['db_host']);
    }

    public function test_database_host_rejects_pdo_separators_before_using_the_connection(): void
    {
        $this->expectException(InstallException::class);
        $this->expectExceptionMessage('数据库主机须为主机名或 IP 地址');

        app(InstallService::class)->validatePayload($this->basePayload(['db_host' => 'db;invalid']));
    }

    public function test_installation_preserves_a_valid_raw_app_key_for_an_existing_database(): void
    {
        $service = app(InstallService::class);
        $key = str_repeat('f', 32);
        config(['app.key' => $key]);

        $this->assertSame($key, (new ReflectionMethod($service, 'resolveAppKey'))->invoke($service, 12));
    }

    public function test_installation_does_not_generate_a_new_key_for_an_existing_database(): void
    {
        $service = app(InstallService::class);
        config(['app.key' => null]);

        $this->expectException(InstallException::class);
        $this->expectExceptionMessage('请配置有效的现有 APP_KEY');
        (new ReflectionMethod($service, 'resolveAppKey'))->invoke($service, 12);
    }

    public function test_same_origin_subpath_deployment_passes_validation(): void
    {
        $service = app(InstallService::class);
        $normalized = $service->validatePayload($this->basePayload([
            'app_url' => 'https://example.com/',
            'frontend_url' => 'https://example.com/',
            'client_console_url' => 'https://example.com/console/',
            'admin_url' => 'https://example.com/admin/',
        ]));

        $this->assertSame('https://example.com', $normalized['app_url']);
        $this->assertSame('https://example.com', $normalized['frontend_url']);
        $this->assertSame('https://example.com/console', $normalized['client_console_url']);
        $this->assertSame('https://example.com/admin', $normalized['admin_url']);
    }

    public function test_app_url_with_subpath_is_rejected(): void
    {
        $this->expectException(InstallException::class);
        $this->expectExceptionMessageMatches('/app_url 必须是无路径根地址/');

        app(InstallService::class)->validatePayload($this->basePayload([
            'app_url' => 'https://api.example.com/api',
        ]));
    }

    public function test_same_origin_console_without_subpath_is_rejected(): void
    {
        $this->expectException(InstallException::class);
        $this->expectExceptionMessageMatches('/client_console_url 与官网同源时必须带子路径/');

        app(InstallService::class)->validatePayload($this->basePayload([
            'app_url' => 'https://example.com',
            'frontend_url' => 'https://example.com/www',
            'client_console_url' => 'https://example.com',
            'admin_url' => 'https://example.com/admin',
        ]));
    }

    public function test_duplicate_frontend_urls_are_rejected(): void
    {
        $this->expectException(InstallException::class);
        $this->expectExceptionMessageMatches('/站点地址不能重复/');

        app(InstallService::class)->validatePayload($this->basePayload([
            'app_url' => 'https://example.com',
            'frontend_url' => 'https://example.com',
            'client_console_url' => 'https://example.com',
            'admin_url' => 'https://example.com/admin',
        ]));
    }

    public function test_mixed_http_and_https_urls_are_rejected(): void
    {
        $this->expectException(InstallException::class);
        $this->expectExceptionMessageMatches('/必须使用同一协议/');

        app(InstallService::class)->validatePayload($this->basePayload([
            'app_url' => 'http://api.example.com',
        ]));
    }

    public function test_urls_with_query_or_userinfo_or_bad_path_are_rejected(): void
    {
        $service = app(InstallService::class);

        foreach ([
            'https://user:pass@api.example.com',
            'https://console.example.com/console?debug=1',
            'https://console.example.com/console#frag',
            'https://console.example.com/bad.path',
        ] as $invalidUrl) {
            try {
                $service->validatePayload($this->basePayload(['client_console_url' => $invalidUrl]));
                $this->fail('应拒绝非法地址：'.$invalidUrl);
            } catch (InstallException $exception) {
                $this->assertStringContainsString('地址配置无效', $exception->getMessage());
            }
        }
    }

    public function test_env_value_formatting_round_trips_special_characters_without_expansion(): void
    {
        $method = new ReflectionMethod(InstallService::class, 'formatEnvValue');
        $method->setAccessible(true);
        $service = app(InstallService::class);

        $samples = [
            'plain_value',
            'pass with space #comment',
            'secret$123${APP_KEY}',
            'quote"and\\backslash',
            "single'quote",
        ];

        foreach ($samples as $sample) {
            $formatted = (string) $method->invoke($service, $sample);
            $parsed = Dotenv::parse("APP_KEY=LEAKED\nTEST_KEY={$formatted}\n");
            $this->assertSame($sample, $parsed['TEST_KEY'] ?? null, "Failed round-trip for: {$sample}");
        }
    }

    public function test_env_value_formatting_rejects_newlines_and_null_bytes(): void
    {
        $method = new ReflectionMethod(InstallService::class, 'formatEnvValue');
        $method->setAccessible(true);
        $service = app(InstallService::class);

        foreach (["line1\nAPP_DEBUG=true", "line1\rAPP_DEBUG=true", "abc\0def"] as $bad) {
            try {
                $method->invoke($service, $bad);
                $this->fail('应拒绝包含控制字符的环境变量值');
            } catch (InstallException $exception) {
                $this->assertStringContainsString('换行符或空字符', $exception->getMessage());
            }
        }
    }
}
