<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AuthPageTurnstileGateService;
use App\Services\Auth\GeeTestService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AuthPageTurnstileGateTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->withoutMiddleware(ThrottleRequests::class);

        config()->set('security_access.turnstile_gate.enabled', true);
        config()->set('security_access.turnstile_gate.client_enabled', true);
        config()->set('security_access.turnstile_gate.admin_enabled', true);
        config()->set('security_access.turnstile_gate.site_key', '0x4AAAAAAATestGateSiteKey');
        config()->set('security_access.turnstile_gate.secret_key', '0x4AAAAAAATestGateSecretKey');
        config()->set('security_access.turnstile_gate.appearance', 'always');
        config()->set('security_access.turnstile_gate.ttl_minutes', 720);
    }

    public function test_public_endpoints_do_not_require_turnstile_auth_gate(): void
    {
        $this->getJson('/api/v2/site/config')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->getJson('/api/v2/client/auth/captcha-config')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_client_authenticated_routes_require_turnstile_and_unlock_after_verify(): void
    {
        $user = $this->createClientUser();
        $plainToken = $user->createToken('client-token')->plainTextToken;

        // 1. auth/info 始终放行并下发 turnstile_gate.required=true（绝不泄露 secret_key）
        $infoResponse = $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/client/auth/info')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.turnstile_gate.enabled', true)
            ->assertJsonPath('data.turnstile_gate.required', true)
            ->assertJsonPath('data.turnstile_gate.verified', false)
            ->assertJsonPath('data.turnstile_gate.site_key', '0x4AAAAAAATestGateSiteKey');

        $this->assertStringNotContainsString('0x4AAAAAAATestGateSecretKey', $infoResponse->getContent());

        // 2. 其他需要登录的客户端接口被 40320 拦截
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/client/orders')
            ->assertStatus(403)
            ->assertJsonPath('code', AuthPageTurnstileGateService::REQUIRED_ERROR_CODE)
            ->assertJsonPath('data.scope', 'turnstile_auth_gate')
            ->assertJsonPath('data.turnstile_required', true);

        // 3. 配置一次 Http::fake，按 token 区分无效与有效响应
        $expectedClientVerify = implode('-', ['valid', 'client', 'verify', '001']);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => static function (HttpClientRequest $request) use ($expectedClientVerify) {
                if (($request['response'] ?? '') === $expectedClientVerify) {
                    return Http::response([
                        'success' => true,
                        'action' => 'client_console',
                    ], 200);
                }

                return Http::response([
                    'success' => false,
                    'error-codes' => ['invalid-input-response'],
                ], 200);
            },
        ]);

        // 提交无效 token 验证失败且门禁维持未通过
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/v2/client/auth/turnstile-verify', [
                'token' => 'bad-client-token',
            ])
            ->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/client/orders')
            ->assertStatus(403)
            ->assertJsonPath('code', AuthPageTurnstileGateService::REQUIRED_ERROR_CODE);

        // 4. 提交有效 Turnstile token 通过校验后，控制台接口立即放行
        $clientVerifyCode = implode('-', ['valid', 'client', 'verify', '001']);
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/v2/client/auth/turnstile-verify', [
                'token' => $clientVerifyCode,
            ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.required', false)
            ->assertJsonPath('data.verified', true);

        Http::assertSent(static function (HttpClientRequest $request) use ($clientVerifyCode): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === '0x4AAAAAAATestGateSecretKey'
                && ($request['response'] ?? '') === $clientVerifyCode;
        });

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/client/orders')
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 5. 退出登录始终放行并清理当前令牌放行缓存
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/v2/client/auth/logout')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_admin_authenticated_routes_require_turnstile_and_support_scope_toggle(): void
    {
        $admin = $this->createAdminUser(['username' => 'gateadmin']);
        $plainToken = $admin->createToken('admin-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('data.turnstile_gate.enabled', true)
            ->assertJsonPath('data.turnstile_gate.required', true)
            ->assertJsonPath('data.turnstile_gate.scope', AuthPageTurnstileGateService::SCOPE_ADMIN);

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/admin/security/policy')
            ->assertStatus(403)
            ->assertJsonPath('code', AuthPageTurnstileGateService::REQUIRED_ERROR_CODE)
            ->assertJsonPath('data.scope', 'turnstile_auth_gate');

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'action' => 'admin_console',
            ], 200),
        ]);

        $adminVerifyCode = implode('-', ['valid', 'admin', 'verify', '001']);
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/v2/admin/auth/turnstile-verify', [
                'token' => $adminVerifyCode,
            ])
            ->assertOk()
            ->assertJsonPath('data.required', false)
            ->assertJsonPath('data.verified', true);

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/admin/security/policy')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.turnstile_gate.client_enabled', true)
            ->assertJsonPath('data.turnstile_gate.admin_enabled', true);

        // 关闭管理端门禁开关后（逃生通道），新令牌无需门禁验证即可访问管理端接口
        config()->set('security_access.turnstile_gate.admin_enabled', false);
        $secondToken = $admin->createToken('admin-token-2')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$secondToken)
            ->getJson('/api/v2/admin/security/policy')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_turnstile_auth_gate_rejects_empty_or_mismatched_action_tokens(): void
    {
        $user = $this->createClientUser();
        $plainToken = $user->createToken('client-token-action-check')->plainTextToken;

        $emptyActionCode = implode('-', ['empty', 'action', 'verify', '001']);
        $wrongActionCode = implode('-', ['wrong', 'action', 'verify', '002']);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => static function (HttpClientRequest $request) use ($emptyActionCode, $wrongActionCode) {
                $token = (string) ($request['response'] ?? '');
                if ($token === $emptyActionCode) {
                    return Http::response([
                        'success' => true,
                        'action' => '',
                    ], 200);
                }
                if ($token === $wrongActionCode) {
                    return Http::response([
                        'success' => true,
                        'action' => 'client_login',
                    ], 200);
                }

                return Http::response(['success' => false], 200);
            },
        ]);

        // 无 action 的普通登录页 token 不得绕过需登录界面门禁（期望 action=client_console）
        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/v2/client/auth/turnstile-verify', [
                'token' => $emptyActionCode,
            ])
            ->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->postJson('/api/v2/client/auth/turnstile-verify', [
                'token' => $wrongActionCode,
            ])
            ->assertStatus(422);

        $this->withHeader('Authorization', 'Bearer '.$plainToken)
            ->getJson('/api/v2/client/orders')
            ->assertStatus(403)
            ->assertJsonPath('code', AuthPageTurnstileGateService::REQUIRED_ERROR_CODE);
    }

    public function test_admin_password_login_with_turnstile_pre_verifies_auth_gate(): void
    {
        $admin = $this->createAdminUser(['username' => 'gatepreverify']);

        $captchaServiceMock = $this->createMock(GeeTestService::class);
        $captchaServiceMock->method('isEnabled')->willReturn(true);
        $captchaServiceMock->method('getProvider')->willReturn('turnstile');
        $captchaServiceMock->method('verify')->willReturn(['ok' => true]);
        $this->app->instance(GeeTestService::class, $captchaServiceMock);

        $loginRes = $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => 'TestPass@123456',
            'captcha' => ['token' => 'login-turnstile-ok'],
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $token = (string) $loginRes->json('data.token');
        $this->assertNotSame('', $token);

        // 登录阶段已通过 Turnstile 验证时，刚签发的管理端会话应直接放行门禁，不再二次弹窗
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v2/admin/security/policy')
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_unsalted_legacy_md5_client_login_is_rejected_when_authcode_is_empty(): void
    {
        config()->set('security_access.turnstile_gate.enabled', false);
        config()->set('security_access.legacy_password.zjmf_authcode', '');

        $captchaMock = $this->createMock(GeeTestService::class);
        $captchaMock->method('isEnabled')->willReturn(false);
        $this->app->instance(GeeTestService::class, $captchaMock);

        $user = $this->createClientUser();
        DB::table('users')
            ->where('id', $user->id)
            ->update(['password' => '###'.md5('LegacyPlain@123')]);

        $this->postJson('/api/v2/client/login', [
            'account' => $user->email,
            'password' => 'LegacyPlain@123',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 40100);
    }

    private function createClientUser(array $attributes = []): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create(array_merge([
            'email' => "gate-client-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => '门禁测试用户',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ], $attributes));
    }

    private function createAdminUser(array $attributes = []): AdminUser
    {
        $suffix = Str::lower(Str::random(6));
        $role = Role::query()->create([
            'name' => 'turnstile_gate_role_'.$suffix,
            'label' => '门禁测试超管角色',
            'permissions' => [AdminPermissions::ALL],
        ]);

        return AdminUser::query()->create(array_merge([
            'username' => 'gate_admin_'.$suffix,
            'password' => 'TestPass@123456',
            'nickname' => '门禁测试超管',
            'email' => "gate_admin_{$suffix}@example.test",
            'role_id' => (int) $role->id,
            'status' => 1,
        ], $attributes));
    }
}
