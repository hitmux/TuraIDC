<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Services\Site\SeoRenderService;
use App\Support\AdminPermissions;
use App\Support\ContentPublishedCacheVersion;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 站长统计代码（analytics_head_code）的端到端与权限审计契约。
 *
 * 这是「入库即净化」不变量的显式例外：写入端原样落库（RAW_CODE_KEYS），
 * 仅允许超级管理员修改且强制写操作审计日志，仅限官网公开面注入。锁住六件事：
 *  1. 超级管理员粘贴的 <script> 片段不会被 strip_tags 清空，并强制写操作审计日志（不含原文）；
 *  2. 普通子管理员即便拥有 SETTINGS_MANAGE 也会被 403 拒绝且不改库；
 *  3. 超长（>20KB）脚本片段被 422 拒绝；
 *  4. 公开只读接口返回该片段；
 *  5. SEO 渲染的 HTML 里出现片段原文与「已注入」meta 标记；
 *  6. 未配置时页面里不出现标记（运行时通道据此跳过）。
 */
class SiteAnalyticsTest extends TestCase
{
    private string $originalValue = '';

    private bool $originalExists = false;

    private string $shellPath = '';

    /** @var list<array{admin: int, role: int}> */
    private array $createdAdmins = [];

    protected function setUp(): void
    {
        parent::setUp();

        // render() 需要一个前端 shell 模板作底：CI 里没有 frontends 容器，
        // 指向 http 地址会抛 ConnectionException，所以和 SeoRenderServiceTest
        // 一样用系统临时目录里的 file:// 模板。
        $this->shellPath = (string) tempnam(sys_get_temp_dir(), 'seo-shell-analytics-');
        file_put_contents($this->shellPath, <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>默认标题</title>
</head>
<body><div id="app"></div></body>
</html>
HTML);
        config(['idc.seo.frontend_shell_url' => 'file://'.$this->shellPath]);

        $row = DB::table('settings')
            ->where('group_key', 'basic')
            ->where('item_key', 'analytics_head_code')
            ->first(['item_value']);
        $this->originalExists = $row !== null;
        $this->originalValue = (string) ($row?->item_value ?? '');
    }

    protected function tearDown(): void
    {
        if ($this->shellPath !== '' && is_file($this->shellPath)) {
            @unlink($this->shellPath);
        }

        $query = DB::table('settings')
            ->where('group_key', 'basic')
            ->where('item_key', 'analytics_head_code');
        $this->originalExists
            ? $query->update(['item_value' => $this->originalValue])
            : $query->delete();

        foreach ($this->createdAdmins as $created) {
            DB::table('admin_users')->where('id', $created['admin'])->delete();
            DB::table('roles')->where('id', $created['role'])->delete();
        }

        parent::tearDown();
    }

    public function test_analytics_head_code_is_stored_raw_by_super_admin_and_audited(): void
    {
        $superAdmin = $this->createAdmin([AdminPermissions::ALL]);
        Sanctum::actingAs($superAdmin);

        $snippet = "<script>\n  var _hmt = _hmt || [];\n  (function() {var hm = document.createElement('script');})();\n</script>";
        $this->postJson('/api/v2/admin/settings', [
            'group' => 'basic',
            'settings' => ['analytics_head_code' => $snippet],
        ])->assertOk();

        // strip_tags 会把 <script> 连内容一起删（表现为「保存成功但内容消失」），
        // html_entity_decode 还会改写 JS 字符串里的实体——这个键必须原样落库。
        $stored = (string) Setting::getValue('basic', 'analytics_head_code');
        $this->assertSame($snippet, $stored);

        // 强制记录操作审计日志，且只记录摘要哈希与长度，不把原始脚本原文落入日志。
        $log = DB::table('operation_logs')
            ->where('action', 'settings.raw_code.update')
            ->where('module', 'settings')
            ->where('user_id', (int) $superAdmin->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($log, '超级管理员修改统计代码必须写入操作审计日志');
        $context = json_decode((string) ($log->context ?? '{}'), true);
        $this->assertIsArray($context);
        $this->assertSame('basic', $context['group'] ?? null);
        $this->assertSame('analytics_head_code', $context['key'] ?? null);
        $this->assertSame(strlen($snippet), $context['new_length'] ?? null);
        $this->assertSame(hash('sha256', $snippet), $context['new_sha256'] ?? null);
        $this->assertStringNotContainsString('_hmt', (string) ($log->context ?? ''));
    }

    public function test_non_super_admin_with_settings_manage_cannot_modify_analytics_head_code(): void
    {
        Setting::setValue('basic', 'analytics_head_code', '<script>window.__SAFE_ORIGINAL__=1;</script>');
        $subAdmin = $this->createAdmin([AdminPermissions::SETTINGS_VIEW, AdminPermissions::SETTINGS_MANAGE]);
        Sanctum::actingAs($subAdmin);

        $this->postJson('/api/v2/admin/settings', [
            'group' => 'basic',
            'settings' => ['analytics_head_code' => '<script>alert(1)</script>'],
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        // 原值不得被普通子管理员篡改
        $this->assertSame(
            '<script>window.__SAFE_ORIGINAL__=1;</script>',
            (string) Setting::getValue('basic', 'analytics_head_code')
        );
        $this->assertSame(
            0,
            DB::table('operation_logs')
                ->where('action', 'settings.raw_code.update')
                ->where('user_id', (int) $subAdmin->id)
                ->count()
        );
    }

    public function test_non_super_admin_cannot_bypass_analytics_guard_with_case_whitespace_json_or_other_group(): void
    {
        $original = '<script>window.__SAFE_ORIGINAL__=1;</script>';
        Setting::setValue('basic', 'analytics_head_code', $original);
        $subAdmin = $this->createAdmin([AdminPermissions::SETTINGS_VIEW, AdminPermissions::SETTINGS_MANAGE]);
        Sanctum::actingAs($subAdmin);

        $bypassAttempts = [
            // 大写键名 + JSON 包裹
            ['group' => 'basic', 'settings' => ['ANALYTICS_HEAD_CODE' => '{"x":"<script>alert(1)</script>"}']],
            // 尾随空格键名 + JSON 包裹
            ['group' => 'basic', 'settings' => ['analytics_head_code ' => '{"x":"<script>alert(2)</script>"}']],
            // 非 basic 分组尝试写入统计代码
            ['group' => 'system', 'settings' => ['analytics_head_code' => '<script>alert(3)</script>']],
            // 大写分组名
            ['group' => 'BASIC', 'settings' => ['analytics_head_code' => '<script>alert(4)</script>']],
        ];

        foreach ($bypassAttempts as $payload) {
            $this->postJson('/api/v2/admin/settings', $payload)->assertStatus(422);
        }

        // 原值不得被篡改，且非 basic 分组中也不得落库
        $this->assertSame($original, (string) Setting::getValue('basic', 'analytics_head_code'));
        $this->assertSame('', (string) Setting::getValue('system', 'analytics_head_code', ''));
    }

    public function test_non_super_admin_can_save_other_basic_settings_without_analytics_head_code(): void
    {
        $originalName = (string) Setting::getValue('basic', 'site_name', '');
        $subAdmin = $this->createAdmin([AdminPermissions::SETTINGS_VIEW, AdminPermissions::SETTINGS_MANAGE]);
        Sanctum::actingAs($subAdmin);

        try {
            $this->postJson('/api/v2/admin/settings', [
                'group' => 'basic',
                'settings' => ['site_name' => 'SubAdmin Updated Site'],
            ])->assertOk();
            $this->assertSame('SubAdmin Updated Site', (string) Setting::getValue('basic', 'site_name'));
        } finally {
            Setting::setValue('basic', 'site_name', $originalName);
        }
    }

    public function test_analytics_head_code_rejects_oversized_payload(): void
    {
        Sanctum::actingAs($this->createAdmin([AdminPermissions::ALL]));

        $this->postJson('/api/v2/admin/settings', [
            'group' => 'basic',
            'settings' => ['analytics_head_code' => str_repeat('a', 20481)],
        ])->assertStatus(422);
    }

    public function test_site_analytics_endpoint_returns_configured_code(): void
    {
        Setting::setValue('basic', 'analytics_head_code', '<script>window.__MARK__=1;</script>');

        $this->getJson('/api/v2/site/analytics')
            ->assertOk()
            ->assertJsonPath('data.code', '<script>window.__MARK__=1;</script>');
    }

    public function test_seo_render_injects_analytics_code_and_marker(): void
    {
        Setting::setValue('basic', 'analytics_head_code', '<script>window.__ANALYTICS_MARK__=42;</script>');
        // basic 组写入会 bump 内容版本；这里显式再 bump 一次，防设置直写绕过 bump。
        ContentPublishedCacheVersion::bump();

        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('about');
        $html = (string) $rendered['html'];

        // 片段原样出现（不转义），且带「已注入」标记：运行时通道看到标记就跳过。
        $this->assertStringContainsString('window.__ANALYTICS_MARK__=42;', $html);
        $this->assertStringContainsString('<meta name="site-analytics" content="1">', $html);
        $this->assertSame(1, substr_count($html, 'window.__ANALYTICS_MARK__=42;'));
    }

    public function test_seo_render_omits_marker_when_code_empty(): void
    {
        DB::table('settings')
            ->where('group_key', 'basic')
            ->where('item_key', 'analytics_head_code')
            ->delete();
        ContentPublishedCacheVersion::bump();

        $service = $this->app->make(SeoRenderService::class);
        $rendered = $service->render('about');
        $html = (string) $rendered['html'];

        $this->assertStringNotContainsString('site-analytics', $html);
    }

    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'site-analytics-'.$suffix,
            'label' => 'Site Analytics',
            'permissions' => $permissions,
        ]);

        $admin = AdminUser::query()->create([
            'username' => 'site-analytics-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Site Analytics',
            'email' => 'site-analytics-'.$suffix.'@example.com',
            'status' => 1,
        ]);

        $this->createdAdmins[] = ['admin' => (int) $admin->id, 'role' => (int) $role->id];

        return $admin;
    }
}
