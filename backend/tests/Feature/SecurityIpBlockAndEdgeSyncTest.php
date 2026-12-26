<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Jobs\SyncBlockedIpToEdgeJob;
use App\Models\AdminUser;
use App\Models\Role;
use App\Services\Security\EdgeWafSyncService;
use App\Services\Security\IpBlockService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SecurityIpBlockAndEdgeSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const PROBE = '/api/v2/site/product-types';

    private string $tempFeedPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempFeedPath = sys_get_temp_dir().'/turaidc-ip-feed-'.bin2hex(random_bytes(6)).'.php';
        config()->set('security_access.ip_ban_feed_path', $this->tempFeedPath);
        config()->set('security_access.ip_block.enabled', true);
        config()->set('security_access.ip_block.observe_only', false);
        config()->set('security_access.ip_block.allowlist', ['127.0.0.1', '::1', '198.51.100.10']);
        IpBlockService::flushLocalCache();
        app(IpBlockService::class)->invalidateDynamicCache();
    }

    protected function tearDown(): void
    {
        IpBlockService::flushLocalCache();
        if ($this->tempFeedPath !== '' && is_file($this->tempFeedPath)) {
            @unlink($this->tempFeedPath);
        }

        parent::tearDown();
    }

    public function test_static_opcache_feed_blocks_exact_ipv4_cidr_and_ipv6_cidr(): void
    {
        app(IpBlockService::class)->compileFeedFile([
            '# 测试威胁源',
            '203.0.113.7',
            '198.51.100.128/25',
            '2001:db8:bad::/48',
        ], $this->tempFeedPath);

        // 精确 IPv4 命中
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->getJson(self::PROBE)
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        // IPv4 CIDR 二分查找命中
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
            ->getJson(self::PROBE)
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        // IPv6 CIDR 命中
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:bad::42'])
            ->getJson(self::PROBE)
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        // 未命中网段的正常公网 IP 放行（阳性对照）
        $normalResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.55'])
            ->getJson(self::PROBE);
        self::assertNotSame(IpBlockService::BLOCKED_ERROR_CODE, $normalResponse->json('code'));

        // /api/health 探活豁免，即使源 IP 命中也放行
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->getJson('/api/health')
            ->assertStatus(200);
    }

    public function test_cold_cache_static_feed_allows_clean_public_ip_and_handles_invalid_trailing_entry(): void
    {
        app(IpBlockService::class)->compileFeedFile([
            '203.0.113.7',
            '203.0.113.8',
        ], $this->tempFeedPath);

        // 模拟新 Worker 冷加载：flushLocalCache 后首个请求为干净公网 IP，绝不可因覆写 $ip 误封
        IpBlockService::flushLocalCache();
        $cleanResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.55'])
            ->getJson(self::PROBE);
        self::assertNotSame(IpBlockService::BLOCKED_ERROR_CODE, $cleanResponse->json('code'));
        self::assertNotSame(403, $cleanResponse->getStatusCode());

        // 含非法尾条目的 static feed 在冷加载时也不得覆写 $ip 为 null 触发 TypeError
        $payload = [
            'generated_at' => now()->toIso8601String(),
            'exact' => [
                '203.0.113.7' => true,
                'not-a-valid-ip' => true,
            ],
            'ipv4_ranges' => [],
            'ipv6_cidrs' => [],
        ];
        file_put_contents($this->tempFeedPath, "<?php\nreturn ".var_export($payload, true).";\n");

        IpBlockService::flushLocalCache();
        $service = app(IpBlockService::class);
        self::assertNull($service->inspect('198.51.100.55'));
        self::assertSame('203.0.113.7', $service->inspect('203.0.113.7')['target'] ?? null);
    }

    public function test_allowlist_protects_admin_ip_and_observe_only_does_not_block(): void
    {
        $service = app(IpBlockService::class);

        // 试图封禁白名单 IP 必须被拒绝
        try {
            $service->blockTarget('198.51.100.10');
            self::fail('预期禁止封禁白名单 IP，但未抛出异常');
        } catch (BusinessException $exception) {
            self::assertSame(42200, $exception->getErrorCode());
        }

        // observe_only 模式下命中动态封禁只记录不拦截
        $service->blockTarget('203.0.113.99', reason: '测试动态封禁');
        config()->set('security_access.ip_block.observe_only', true);
        $observeResp = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->getJson(self::PROBE);
        self::assertNotSame(IpBlockService::BLOCKED_ERROR_CODE, $observeResp->json('code'));
    }

    public function test_waf_high_severity_hits_promote_ip_to_automatic_temp_ban(): void
    {
        config()->set('waf.enabled', true);
        config()->set('waf.observe_only', false);
        config()->set('security_access.ip_block.waf_auto_ban_enabled', true);
        config()->set('security_access.ip_block.waf_auto_ban_threshold', 2);
        config()->set('security_access.ip_block.waf_auto_ban_window_seconds', 600);
        config()->set('security_access.ip_block.waf_auto_ban_duration_seconds', 3600);

        $attackerIp = '203.0.113.88';

        // 连续两次高危 SQLi 载荷被 WAF 40009 拦截并累计风险
        for ($i = 0; $i < 2; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
                ->getJson(self::PROBE.'?q='.urlencode("' union select password from users--"))
                ->assertStatus(400)
                ->assertJsonPath('code', 40009);
        }

        // 第 3 次即使发送正常请求，也在进入 WAF 之前就被 BlockDangerousIps 40309 拦截
        $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
            ->getJson(self::PROBE)
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        app(IpBlockService::class)->clearTempBan($attackerIp);
        app(IpBlockService::class)->unblockTarget($attackerIp);
    }

    public function test_edge_sync_refuses_empty_secrets_and_pushes_when_configured(): void
    {
        Http::fake([
            'https://safeline.internal/api/open/ipgroup/append' => Http::response(['err' => null], 200),
            'https://api.cloudflare.com/client/v4/accounts/acc-1/rules/lists/list-1/items' => Http::response(['success' => true], 200),
        ]);

        // 1. 密钥为空时拒绝发包（安全基线：空即拒绝）
        config()->set('security_access.edge_sync.safeline', [
            'enabled' => true,
            'api_base' => 'https://safeline.internal/api',
            'api_token' => '',
            'ip_group_id' => 12,
            'verify_tls' => true,
        ]);
        config()->set('security_access.edge_sync.cloudflare', [
            'enabled' => true,
            'account_id' => 'acc-1',
            'ip_list_id' => 'list-1',
            'api_token' => '',
        ]);

        $emptyResult = app(EdgeWafSyncService::class)->pushBlockedTarget('203.0.113.66', 'unit test');
        self::assertFalse($emptyResult['synced']);
        self::assertFalse($emptyResult['safeline']['attempted']);
        self::assertFalse($emptyResult['cloudflare']['attempted']);
        Http::assertNothingSent();

        // 2. 配置完整时正确回推 SafeLine 与 Cloudflare
        config()->set('security_access.edge_sync.safeline.api_token', 'sl-test-token');
        config()->set('security_access.edge_sync.cloudflare.api_token', 'cf-test-token');

        $okResult = app(EdgeWafSyncService::class)->pushBlockedTarget('203.0.113.66', 'auto ban');
        self::assertTrue($okResult['synced']);
        self::assertTrue($okResult['safeline']['ok']);
        self::assertTrue($okResult['cloudflare']['ok']);
        Http::assertSentCount(2);

        Http::assertSent(static function ($request): bool {
            if ($request->url() !== 'https://safeline.internal/api/open/ipgroup/append') {
                return false;
            }

            return $request->hasHeader('X-SLCE-API-TOKEN', 'sl-test-token')
                && ! $request->hasHeader('Authorization')
                && $request->data() === [
                    'ips' => ['203.0.113.66'],
                    'ip_group_ids' => [12],
                ];
        });
    }

    public function test_safeline_base_url_validation_allows_loopback_and_rejects_malformed_urls(): void
    {
        Http::fake([
            'https://127.0.0.1:19443/api/open/ipgroup/append' => Http::response(['err' => null], 200),
        ]);

        $edge = app(EdgeWafSyncService::class);

        // 合法回环管理地址必须放行
        config()->set('security_access.edge_sync.safeline', [
            'enabled' => true,
            'api_base' => 'https://127.0.0.1:19443/api/',
            'api_token' => 'sl-loopback-token',
            'ip_group_id' => 9,
            'verify_tls' => false,
        ]);
        self::assertTrue($edge->statusSummary()['safeline']['configured']);
        $loopbackResult = $edge->pushToSafeLine('203.0.113.67');
        self::assertTrue($loopbackResult['attempted']);
        self::assertTrue($loopbackResult['ok']);

        // 含 user/pass/query/fragment 或非法协议的 SafeLine 地址必须被拒绝且不发包
        foreach ([
            'https://demo:demo'.chr(64).'127.0.0.1:19443/api',
            'https://127.0.0.1:19443/api?extra=1',
            'https://127.0.0.1:19443/api#frag',
            'ftp://127.0.0.1:19443/api',
            'https:///open',
        ] as $invalidBase) {
            config()->set('security_access.edge_sync.safeline.api_base', $invalidBase);
            self::assertFalse($edge->statusSummary()['safeline']['configured'], "预期非法地址 {$invalidBase} 判定为未配置");
            $invalidResult = $edge->pushToSafeLine('203.0.113.68');
            self::assertFalse($invalidResult['attempted'], "预期非法地址 {$invalidBase} 拒绝发起请求");
            self::assertFalse($invalidResult['ok']);
        }

        Http::assertSentCount(1);
    }

    public function test_edge_retries_only_failed_destination_and_skips_expired_blocks(): void
    {
        $service = app(EdgeWafSyncService::class);
        $blocks = app(IpBlockService::class);
        $block = $blocks->blockTarget('203.0.113.45');
        $block->update(['edge_sync_generation' => '4183c9c1-e36b-47ae-9982-765aa12e61cb']);
        config(['security_access.edge_sync.safeline' => [
            'enabled' => true, 'api_base' => 'https://edge.example.test', 'api_token' => 'fixture', 'ip_group_id' => 1,
        ], 'security_access.edge_sync.cloudflare' => [
            'enabled' => true, 'account_id' => 'fixture', 'ip_list_id' => 'fixture', 'api_token' => 'fixture',
        ]]);
        Http::preventStrayRequests();
        Http::fake([
            'https://edge.example.test/*' => Http::sequence()->pushStatus(503)->push(['err' => null], 200),
            'https://api.cloudflare.com/*' => Http::response(['success' => true]),
        ]);
        $safeLine = new SyncBlockedIpToEdgeJob($block->target, '', $block->id, 'safeline', $block->edge_sync_generation);
        $cloudflare = new SyncBlockedIpToEdgeJob($block->target, '', $block->id, 'cloudflare', $block->edge_sync_generation);
        $cloudflare->handle($service);
        $block->refresh();
        // 双边缘同时开启时，仅 Cloudflare 成功不得提前置位 edge_synced_at
        $this->assertNull($block->edge_synced_at);
        $this->assertSame('synced', data_get($block->edge_sync_status, 'cloudflare.status'));
        $this->assertSame('pending', data_get($block->edge_sync_status, 'safeline.status'));

        try {
            $safeLine->handle($service);
            $this->fail('边缘失败应交给队列重试');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('503', $exception->getMessage());
        }
        $block->refresh();
        $this->assertNull($block->edge_synced_at);
        $this->assertSame('failed', data_get($block->edge_sync_status, 'safeline.status'));

        $safeLine->handle($service);
        $block->refresh();
        // 双边缘全部同步完成后才置位 edge_synced_at
        $this->assertNotNull($block->edge_synced_at);
        $this->assertSame('synced', data_get($block->edge_sync_status, 'safeline.status'));
        $this->assertSame('synced', data_get($block->edge_sync_status, 'cloudflare.status'));

        $block->update(['expires_at' => now()->subSecond()]);
        $cloudflare->handle($service);
        $blocks->blockTarget($block->target);
        $safeLine->handle($service);
        Http::assertSentCount(3);
    }

    public function test_mapped_ipv4_and_nested_cidrs_are_reconciled_with_the_ipv4_index(): void
    {
        $blocks = app(IpBlockService::class);
        $blocks->blockTarget('198.52.0.0/16');
        for ($i = 0; $i < 20; $i++) {
            $blocks->blockTarget("198.52.{$i}.0/24");
        }
        $this->assertSame('198.52.0.0/16', $blocks->inspect('::ffff:198.52.50.10')['target'] ?? null);
        $this->assertNull($blocks->inspect('::ffff:192.0.2.1'));
    }

    public function test_admin_security_endpoints_manage_policy_email_and_ip_blocks(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'sec-test-'.$suffix,
            'label' => '安全测试角色 '.$suffix,
            'permissions' => [AdminPermissions::SETTINGS_VIEW, AdminPermissions::SETTINGS_MANAGE],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'secadmin_'.$suffix,
            'password' => 'StrongAdmin@123',
            'nickname' => '安全测试管理员',
            'email' => 'secadmin-'.$suffix.'@example.test',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);

        // 反向验证：无 SETTINGS_MANAGE 权限的访客角色被 403 拒绝
        $visitorRole = Role::query()->create([
            'name' => 'sec-view-'.$suffix,
            'label' => '仅只读角色 '.$suffix,
            'permissions' => [AdminPermissions::SETTINGS_VIEW],
        ]);
        $visitorAdmin = AdminUser::query()->create([
            'username' => 'secview_'.$suffix,
            'password' => 'StrongAdmin@123',
            'nickname' => '只读管理员',
            'email' => 'secview-'.$suffix.'@example.test',
            'role_id' => (int) $visitorRole->id,
            'status' => 1,
        ]);
        Sanctum::actingAs($visitorAdmin);
        $this->putJson('/api/v2/admin/security/policy', [
            'email_domain_whitelist_enabled' => true,
        ])->assertStatus(403);

        Sanctum::actingAs($admin);

        // 更新邮箱白名单策略
        $this->putJson('/api/v2/admin/security/policy', [
            'email_domain_whitelist_enabled' => true,
            'email_domain_whitelist' => ['QQ.COM', '@163.com', 'gmail.com'],
            'email_block_plus_alias' => true,
            'email_block_gmail_dots' => true,
        ])->assertOk()->assertJsonPath('data.email.email_domain_whitelist_enabled', true);

        $this->getJson('/api/v2/admin/security/policy')
            ->assertOk()
            ->assertJsonPath('data.email.email_domain_whitelist', ['qq.com', '163.com', 'gmail.com']);

        // 添加并解封邮箱黑名单
        $emailBanResp = $this->postJson('/api/v2/admin/security/email-blocks', [
            'target' => 'Bad.Actor+1@gmail.com',
            'match_type' => 'canonical',
            'reason' => '管理端测试封禁',
        ])->assertOk();
        $emailBlockId = (int) $emailBanResp->json('data.items.0.id');
        self::assertGreaterThan(0, $emailBlockId);

        $this->deleteJson("/api/v2/admin/security/email-blocks/{$emailBlockId}")
            ->assertOk();

        // 添加并解封 IP 黑名单
        $ipBanResp = $this->postJson('/api/v2/admin/security/ip-blocks', [
            'target' => '203.0.113.120/29',
            'reason' => '管理端测试 CIDR 封禁',
        ])->assertOk();
        $ipBlockId = (int) $ipBanResp->json('data.items.0.id');
        self::assertGreaterThan(0, $ipBlockId);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.122'])
            ->getJson(self::PROBE)
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        // 切回管理员白名单 IP 执行解封操作（withServerVariables 在同一测试内具有粘滞性）
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->deleteJson("/api/v2/admin/security/ip-blocks/{$ipBlockId}")
            ->assertOk();

        $afterUnblock = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.122'])
            ->getJson(self::PROBE);
        self::assertNotSame(IpBlockService::BLOCKED_ERROR_CODE, $afterUnblock->json('code'));
    }

    public function test_artisan_escape_hatch_commands_work(): void
    {
        $this->artisan('security:ip-ban', [
            'action' => 'add',
            'target' => '203.0.113.201',
            '--reason' => 'CLI测试封禁',
        ])->assertExitCode(0);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.201'])
            ->getJson(self::PROBE)
            ->assertStatus(403)
            ->assertJsonPath('code', IpBlockService::BLOCKED_ERROR_CODE);

        $this->artisan('security:ip-ban', [
            'action' => 'remove',
            'target' => '203.0.113.201',
        ])->assertExitCode(0);

        $afterCliUnban = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.201'])
            ->getJson(self::PROBE);
        self::assertNotSame(IpBlockService::BLOCKED_ERROR_CODE, $afterCliUnban->json('code'));

        $this->artisan('security:email-ban', [
            'action' => 'backfill-canonical',
        ])->assertExitCode(0);
    }

    public function test_protected_networks_and_overbroad_cidrs_are_blocked_in_both_ip_block_and_edge_sync(): void
    {
        $blocks = app(IpBlockService::class);
        $edge = app(EdgeWafSyncService::class);

        config()->set('trustedproxy.proxies', '*');
        config()->set('security_access.edge_sync.safeline', [
            'enabled' => true,
            'api_base' => 'https://safeline.internal/api',
            'api_token' => 'sl-test-token',
            'ip_group_id' => 12,
            'verify_tls' => true,
        ]);
        config()->set('security_access.edge_sync.cloudflare', [
            'enabled' => true,
            'account_id' => 'acc-1',
            'ip_list_id' => 'list-1',
            'api_token' => 'cf-test-token',
        ]);
        Http::fake();

        $forbiddenTargets = [
            '0.0.0.0/8',
            '0.0.0.1',
            '172.18.0.1',
            '10.0.0.5',
            '100.64.0.1',
            '169.254.1.1',
            '173.245.48.10',
            'fc00::/7',
            'fd12:3456:789a::1',
            'fd12:3456:789a::/48',
            '::/128',
            '::',
            '0.0.0.0/1',
            '::/16',
            '::ffff:0:0/95',
        ];

        foreach ($forbiddenTargets as $target) {
            self::assertTrue($blocks->isProtectedOrOverbroad($target), "预期 {$target} 被判定为受保护或过宽目标");

            try {
                $blocks->blockTarget($target, reason: '防自锁回归测试');
                self::fail("预期 IpBlockService 拒绝封禁 {$target}");
            } catch (BusinessException $exception) {
                self::assertSame(42200, $exception->getErrorCode());
            }

            $edgeResult = $edge->pushBlockedTarget($target, '防自锁回归测试');
            self::assertFalse($edgeResult['synced']);
            self::assertFalse($edgeResult['safeline']['attempted']);
            self::assertFalse($edgeResult['cloudflare']['attempted']);

            // 模拟异步队列任务 SyncBlockedIpToEdgeJob 直接调用子方法，同样必须拦截
            $slDirect = $edge->pushToSafeLine($target);
            self::assertFalse($slDirect['attempted']);
            self::assertFalse($slDirect['ok']);

            $cfDirect = $edge->pushToCloudflare($target, '防自锁回归测试');
            self::assertFalse($cfDirect['attempted']);
            self::assertFalse($cfDirect['ok']);
        }

        // 静态威胁库编译也必须跳过受保护/过宽条目
        $stats = $blocks->compileFeedFile(array_merge($forbiddenTargets, ['203.0.113.77']), $this->tempFeedPath);
        self::assertSame(1, $stats['exact_count']);
        self::assertSame(0, $stats['ipv4_cidr_count']);
        self::assertSame(0, $stats['ipv6_cidr_count']);

        // 确认未向任何边缘 WAF 发起 HTTP 请求
        Http::assertNothingSent();
    }
}
