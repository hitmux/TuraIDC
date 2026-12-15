<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminAuthenticated;
use App\Models\AdminUser;
use App\Models\Role;
use App\Support\AdminPermissions;
use App\Support\UploadedImage;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AdminAccessSecurityTest extends TestCase
{
    public function test_admin_ip_allowlist_blocks_unlisted_ips_on_login_and_authenticated_endpoints(): void
    {
        $admin = $this->createSuperAdmin('ip-guard');
        Sanctum::actingAs($admin);

        // 默认留空时不限制来源 IP
        config()->set('security_access.admin_access.allowed_ips', []);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 配置精确 IP 与 CIDR 白名单后，非白名单 IP 在登录与已认证接口均被 403 拦截
        config()->set('security_access.admin_access.allowed_ips', ['203.0.113.10', '198.51.100.0/24']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])
            ->postJson('/api/v2/admin/login', [
                'username' => $admin->username,
                'password' => 'WrongPassword123',
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])
            ->getJson('/api/v2/admin/auth/info')
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        // 白名单精确 IP 与 CIDR 正常放行
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.88'])
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 非规范 IPv6 写法按二进制等价放行，非法配置条目失败关闭
        config()->set('security_access.admin_access.allowed_ips', '2001:0db8:0000::1, not-an-ip');
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1'])
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('code', 0);

        config()->set('security_access.admin_access.allowed_ips', ['not-an-ip']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->getJson('/api/v2/admin/auth/info')
            ->assertForbidden()
            ->assertJsonPath('code', 40300);
    }

    public function test_ensure_admin_authenticated_enforces_ip_allowlist_fallback_for_plugin_routes(): void
    {
        $admin = $this->createSuperAdmin('plugin-ip');
        $middleware = new EnsureAdminAuthenticated;

        config()->set('security_access.admin_access.allowed_ips', ['203.0.113.10']);

        $blockedRequest = Request::create('/api/v2/admin/plugins/demo', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.88']);
        $blockedRequest->setUserResolver(static fn () => $admin);

        $blockedResponse = $middleware->handle($blockedRequest, static fn (): Response => response()->json(['code' => 0]));
        $this->assertSame(403, $blockedResponse->getStatusCode());

        $allowedRequest = Request::create('/api/v2/admin/plugins/demo', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $allowedRequest->setUserResolver(static fn () => $admin);

        $allowedResponse = $middleware->handle($allowedRequest, static fn (): Response => response()->json(['code' => 0]));
        $this->assertSame(200, $allowedResponse->getStatusCode());
    }

    public function test_admin_staff_creation_lock_blocks_creating_new_admin_when_enabled(): void
    {
        $admin = $this->createSuperAdmin('staff-lock');
        $role = Role::query()->findOrFail((int) $admin->role_id);
        Sanctum::actingAs($admin);

        $blockedUsername = 'locked_'.Str::lower(Str::random(6));
        config()->set('security_access.admin_access.lock_staff_creation', true);

        $this->postJson('/api/v2/admin/staff', [
            'username' => $blockedUsername,
            'password' => 'StrongPass@123',
            'nickname' => 'ShouldNotCreate',
            'role_id' => (int) $role->id,
            'status' => 1,
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        $this->assertDatabaseMissing('admin_users', ['username' => $blockedUsername]);

        // 关闭锁定后恢复正常建号能力
        config()->set('security_access.admin_access.lock_staff_creation', false);
        $allowedUsername = 'allowed_'.Str::lower(Str::random(6));

        $this->postJson('/api/v2/admin/staff', [
            'username' => $allowedUsername,
            'password' => 'StrongPass@123',
            'nickname' => 'AllowedStaff',
            'role_id' => (int) $role->id,
            'status' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.username', $allowedUsername);
    }

    public function test_uploaded_image_display_name_strips_html_quotes_and_traversal(): void
    {
        $malicious = UploadedFile::fake()->create('"><img src=x onerror=alert(1)>.png', 1, 'image/png');
        $cleaned = UploadedImage::originalName($malicious, 'fallback.png');

        $this->assertStringNotContainsString('<', $cleaned);
        $this->assertStringNotContainsString('>', $cleaned);
        $this->assertStringNotContainsString('"', $cleaned);
        $this->assertStringNotContainsString('onerror', strtolower($cleaned));
        $this->assertSame('fallback.png', $cleaned);

        // 清洗后为空时必须退回服务端安全文件名
        $onlyTag = UploadedImage::sanitizeDisplayName('<script>alert(1)</script>', 'safe-random.png');
        $this->assertSame('safe-random.png', $onlyTag);

        // 路径穿越、引号拆分重组 `..` 与正常中文/括号文件名
        $this->assertSame('截图 (1).png', UploadedImage::sanitizeDisplayName('../../截图 (1).png', 'fallback.png'));
        $this->assertSame('a.b.png', UploadedImage::sanitizeDisplayName('a.".".b.png', 'fallback.png'));
        $this->assertStringNotContainsString('..', UploadedImage::sanitizeDisplayName('a.".".b.png', 'fallback.png'));
    }

    private function createSuperAdmin(string $prefix): AdminUser
    {
        $suffix = Str::lower(Str::random(6));
        $role = Role::query()->create([
            'name' => $prefix.'_role_'.$suffix,
            'label' => '安全测试超管角色',
            'permissions' => [AdminPermissions::ALL],
        ]);

        return AdminUser::query()->create([
            'username' => $prefix.'_'.$suffix,
            'password' => 'TestPass@123456',
            'nickname' => '安全测试超管',
            'email' => $prefix.'_'.$suffix.'@example.test',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
