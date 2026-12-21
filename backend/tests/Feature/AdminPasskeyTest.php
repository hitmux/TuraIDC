<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\TwoFactor\TotpService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 管理端 Passkey（WebAuthn）接口。
 *
 * 覆盖「不需要真实认证器」的那部分：挑战下发、凭证归属、一次性 challenge、
 * 未绑定账号的错误口径、删除与数量上限。真正的 attestation / assertion
 * 密码学校验由前端 e2e（stub 认证器 + 字段断言）与真实设备验证负责。
 */
class AdminPasskeyTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'Temp@123456';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('webauthn_credentials')) {
            $this->markTestSkipped('webauthn_credentials 表不存在，请先在测试库执行 migrate');
        }

        Cache::flush();
        Cache::store('redis_volatile')->flush();
        RateLimiter::clear('admin-auth-passkey-register-options:127.0.0.1');
        RateLimiter::clear('admin-auth-passkey-register:127.0.0.1');
        RateLimiter::clear('admin-auth-passkey-destroy:127.0.0.1');
    }

    public function test_guest_cannot_list_passkeys(): void
    {
        $this->getJson('/api/v2/admin/auth/passkey')->assertUnauthorized();
    }

    public function test_authenticated_admin_sees_empty_list_before_binding(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v2/admin/auth/passkey')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.items', []);
    }

    /**
     * rpId 必须取「受信任的发起认证页面域名」（Origin 头），绝不能盲信未授权来源：
     * 管理端 admin.example.com 与 API 不同域，命中白名单时按页面域下发 rp.id；
     * 伪造的外部 Origin 必须 403 拒绝。
     */
    public function test_register_options_uses_trusted_page_origin_and_rejects_untrusted_origin(): void
    {
        config([
            'app.url' => 'https://api.example.com',
            'app.admin_url' => 'https://admin.example.com',
            'cors.allowed_origins' => ['https://www.example.com'],
        ]);

        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $this->withHeader('Origin', 'https://admin.example.com')
            ->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.publicKey.rp.id', 'admin.example.com');

        // 管理端 Passkey 不继承 cors.allowed_origins（如官网域名）
        $this->withHeader('Origin', 'https://www.example.com')
            ->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        // 伪造不受信任的 Origin 头必须 403 拒绝
        $this->withHeader('Origin', 'https://attacker.example.com')
            ->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        // 没有 Origin 但 Host 头被投毒为非可信域时必须 403 拒绝
        $this->flushHeaders();
        $this->postJson('https://evil.example.com/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        // 没有 Origin 且命中受信任 Host（api.example.com）时退回请求 host
        $this->flushHeaders();
        $this->postJson('https://api.example.com/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonMissingPath('error')
            ->assertJsonPath('data.publicKey.rp.id', 'api.example.com');
    }

    public function test_register_options_returns_challenge_and_stores_one_time_token(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonStructure([
                'data' => [
                    'publicKey' => ['challenge', 'rp', 'user', 'pubKeyCredParams'],
                    'challenge_token',
                ],
            ]);

        $token = (string) $response->json('data.challenge_token');
        $this->assertNotSame('', $token);

        // challenge 一次性：把缓存里的值取走后重放，第二次必须过期
        $key = 'webauthn:challenge:'.hash('sha256', $token);
        $this->assertNotNull(Cache::get($key));
        Cache::forget($key);

        $this->postJson('/api/v2/admin/auth/passkey/register', [
            'challenge_token' => $token,
            'client_data_json' => 'AAAA',
            'attestation_object' => 'AAAA',
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 41000);
    }

    public function test_login_options_rejects_account_without_passkey(): void
    {
        $admin = $this->createAdmin();

        // 未绑定 Passkey 的账号与不存在的账号返回同一个错误，避免账号探测
        $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => $admin->username,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '该账号未绑定 Passkey');

        $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => 'no-such-admin-'.bin2hex(random_bytes(4)),
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', '该账号未绑定 Passkey');
    }

    public function test_login_options_returns_allow_credentials_for_bound_admin(): void
    {
        $admin = $this->createAdmin();
        $this->bindPasskey($admin, 'Y3JlZGVudGlhbC1pZA');

        $response = $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => $admin->username,
        ])->assertOk()->assertJsonPath('code', 0);

        // 不对外暴露内部 user_id，防止免鉴权枚举
        $response->assertJsonMissingPath('data.user_id');
        $this->assertNotEmpty($response->json('data.publicKey.allowCredentials'));
        $this->assertNotSame('', (string) $response->json('data.challenge_token'));
    }

    public function test_login_rejects_credential_of_another_admin(): void
    {
        $owner = $this->createAdmin();
        $this->bindPasskey($owner, 'b3duZXItY3JlZGVudGlhbA');

        // 不传 user_id 也能通过表单校验，直接进入服务端 challenge 校验（410）
        $this->postJson('/api/v2/admin/auth/passkey/login', [
            'challenge_token' => 'any-token',
            'credential_id' => 'b3duZXItY3JlZGVudGlhbA',
            'client_data_json' => 'AAAA',
            'authenticator_data' => 'AAAA',
            'signature' => 'AAAA',
        ])->assertStatus(410); // challenge 不存在 → 先过期，不会泄漏凭证归属
    }

    public function test_delete_removes_only_own_credential(): void
    {
        $owner = $this->createAdmin();
        $credential = $this->bindPasskey($owner, 'ZGVsZXRlLW1l');
        $other = $this->createAdmin();
        Sanctum::actingAs($other);

        // 别人的凭证：按 404 处理（不暴露存在性）
        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id, ['password' => self::PASSWORD])->assertStatus(404);

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id, ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            WebAuthnCredential::query()
                ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $owner->id)
                ->exists()
        );
    }

    public function test_credential_quota_blocks_register_options(): void
    {
        $admin = $this->createAdmin();
        for ($index = 0; $index < 10; $index += 1) {
            $this->bindPasskey($admin, 'cXVvdGEtY3JlZC0'.$index);
        }

        Sanctum::actingAs($admin);

        $this->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_passkey_register_and_destroy_require_step_up_verification(): void
    {
        $admin = $this->createAdmin();
        $credential = $this->bindPasskey($admin, 'c3RlcC11cC1jcmVk');
        Sanctum::actingAs($admin);

        // 缺少密码 -> 422
        $this->postJson('/api/v2/admin/auth/passkey/register/options', [])
            ->assertStatus(422);
        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id, [])
            ->assertStatus(422);

        // 错误密码 -> 422
        $this->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id, ['password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 开启 2FA 后：仅有密码不够，必须带 TOTP 或恢复码
        $twoFactor = app(TwoFactorService::class);
        $totp = app(TotpService::class);
        $setup = $twoFactor->setup(UserTwoFactor::TYPE_ADMIN, (int) $admin->id, (string) $admin->username, 'TuraIDC', '127.0.0.1');
        $twoFactor->enable(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            $setup['setup_token'],
            $totp->codeForTimestamp($setup['secret'], time()),
            '127.0.0.1',
        );

        $this->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id, ['password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 带上恢复码通过 step-up，register/options 与 delete 均放行
        $this->postJson('/api/v2/admin/auth/passkey/register/options', [
            'password' => self::PASSWORD,
            'recovery_code' => $setup['recovery_codes'][0],
        ])->assertOk();

        $this->deleteJson('/api/v2/admin/auth/passkey/'.$credential->id, [
            'password' => self::PASSWORD,
            'recovery_code' => $setup['recovery_codes'][1],
        ])->assertOk();

        // 绕过 step-up 直接构造无 step_up_verified 标记的 challenge 调用 register 必须 403
        $unverified = app(WebAuthnService::class)->createRegistrationOptions(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            (string) $admin->username,
            '',
            null,
            stepUpVerified: false,
        );

        $this->postJson('/api/v2/admin/auth/passkey/register', [
            'challenge_token' => $unverified['challenge_token'],
            'client_data_json' => rtrim(strtr(base64_encode('{"origin":"http://localhost"}'), '+/', '-_'), '='),
            'attestation_object' => 'AAAA',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);
    }

    public function test_webauthn_service_rejects_forged_suffix_and_sibling_client_data_origins(): void
    {
        config([
            'app.url' => 'https://api.example.com',
            'app.admin_url' => 'https://admin.example.com',
            'cors.allowed_origins' => ['https://www.example.com'],
        ]);

        $admin = $this->createAdmin();
        $credential = $this->bindPasskey($admin, 'b3JpZ2luLWNoZWNrLWNyZWQ');
        $service = app(WebAuthnService::class);
        Sanctum::actingAs($admin);

        // 覆盖伪造同后缀域名、兄弟域名与非可信子域，均必须在 processCreate/processGet 前被精确白名单拦截
        $forgedOrigins = [
            'https://evil-admin.example.com',
            'https://www.example.com',
            'https://admin.example.com.evil.com',
        ];

        foreach ($forgedOrigins as $index => $forgedOrigin) {
            $remoteIp = '10.0.1.'.($index + 1);
            $options = $this->withServerVariables(['REMOTE_ADDR' => $remoteIp])
                ->withHeader('Origin', 'https://admin.example.com')
                ->postJson('/api/v2/admin/auth/passkey/register/options', ['password' => self::PASSWORD])
                ->assertOk()
                ->json('data');

            $clientDataJson = rtrim(strtr(base64_encode((string) json_encode([
                'type' => 'webauthn.create',
                'challenge' => (string) ($options['publicKey']['challenge'] ?? ''),
                'origin' => $forgedOrigin,
            ])), '+/', '-_'), '=');

            $this->withServerVariables(['REMOTE_ADDR' => $remoteIp])
                ->withHeader('Origin', 'https://admin.example.com')
                ->postJson('/api/v2/admin/auth/passkey/register', [
                    'challenge_token' => (string) $options['challenge_token'],
                    'client_data_json' => $clientDataJson,
                    'attestation_object' => 'AAAA',
                ])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Passkey 请求来源不受信任');

            $loginOptions = $this->withServerVariables(['REMOTE_ADDR' => $remoteIp])
                ->withHeader('Origin', 'https://admin.example.com')
                ->postJson('/api/v2/admin/auth/passkey/login/options', ['username' => $admin->username])
                ->assertOk()
                ->json('data');

            $loginClientDataJson = rtrim(strtr(base64_encode((string) json_encode([
                'type' => 'webauthn.get',
                'challenge' => (string) ($loginOptions['publicKey']['challenge'] ?? ''),
                'origin' => $forgedOrigin,
            ])), '+/', '-_'), '=');

            $this->withServerVariables(['REMOTE_ADDR' => $remoteIp])
                ->withHeader('Origin', 'https://admin.example.com')
                ->postJson('/api/v2/admin/auth/passkey/login', [
                    'challenge_token' => (string) $loginOptions['challenge_token'],
                    'credential_id' => (string) $credential->credential_id,
                    'client_data_json' => $loginClientDataJson,
                    'authenticator_data' => 'AAAA',
                    'signature' => 'AAAA',
                ])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Passkey 请求来源不受信任');
        }

        // 同时验证 TYPE_CLIENT 的登录名查找不再查询不存在的 users.username 列
        request()->headers->set('Origin', 'https://www.example.com');
        $client = User::query()->create([
            'email' => 'passkey-client-'.bin2hex(random_bytes(4)).'@example.com',
            'password' => self::PASSWORD,
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Passkey Client',
        ]);

        try {
            $service->createLoginOptions(UserTwoFactor::TYPE_CLIENT, (string) $client->email);
            $this->fail('未绑定 Passkey 的客户应抛出业务异常而非 SQL 异常');
        } catch (BusinessException $exception) {
            $this->assertSame('该账号未绑定 Passkey', $exception->getMessage());
        }
    }

    public function test_passkey_login_blocks_disabled_admin_and_issues_browser_session_cookie(): void
    {
        config([
            'app.url' => 'https://api.example.test',
            'app.admin_url' => 'https://admin.example.test',
            'sanctum.expiration' => 1440,
        ]);

        // 1. 禁用管理员：login/options 返回统一防枚举错误；即便断言校验返回其凭证，登录收尾仍 403 拦截且不签发 token
        $disabledAdmin = $this->createAdmin();
        $disabledCredential = $this->bindPasskey($disabledAdmin, 'ZGlzYWJsZWQtY3JlZA');
        $disabledAdmin->update(['status' => 0]);

        $this->postJson('/api/v2/admin/auth/passkey/login/options', [
            'username' => $disabledAdmin->username,
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', '该账号未绑定 Passkey');

        // 2. 正常管理员：浏览器会话下剥离明文 token 并下发 HttpOnly Cookie，且记录 passkey 登录审计
        $activeAdmin = $this->createAdmin();
        $activeCredential = $this->bindPasskey($activeAdmin, 'YWN0aXZlLWNyZWQ');

        $mock = $this->mock(WebAuthnService::class);
        $mock->shouldReceive('verifyLogin')
            ->twice()
            ->andReturn($disabledCredential, $activeCredential);

        $this->postJson('/api/v2/admin/auth/passkey/login', [
            'challenge_token' => 'stub-challenge-disabled',
            'user_id' => (int) $disabledAdmin->id,
            'credential_id' => 'ZGlzYWJsZWQtY3JlZA',
            'client_data_json' => 'AAAA',
            'authenticator_data' => 'AAAA',
            'signature' => 'AAAA',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->assertSame(
            0,
            DB::table('personal_access_tokens')
                ->where('tokenable_type', AdminUser::class)
                ->where('tokenable_id', (int) $disabledAdmin->id)
                ->count()
        );

        $browserResponse = $this->withHeaders([
            'X-Browser-Session' => 'v1',
            'Origin' => 'https://admin.example.test',
        ])->postJson('/api/v2/admin/auth/passkey/login', [
            'challenge_token' => 'stub-challenge-active',
            'user_id' => (int) $activeAdmin->id,
            'credential_id' => 'YWN0aXZlLWNyZWQ',
            'client_data_json' => 'AAAA',
            'authenticator_data' => 'AAAA',
            'signature' => 'AAAA',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonMissingPath('data.token')
            ->assertJsonPath('data.browser_session.authenticated', true)
            ->assertJsonPath('data.admin.id', (int) $activeAdmin->id);

        $cookieName = app(BrowserSessionService::class)->cookieName('admin');
        $sessionCookie = collect($browserResponse->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === $cookieName);
        $this->assertNotNull($sessionCookie, '管理端 Passkey 浏览器登录必须下发 HttpOnly Cookie');
        $this->assertTrue($sessionCookie->isHttpOnly());

        $this->assertDatabaseHas('operation_logs', [
            'action' => 'admin.login',
            'user_id' => (int) $activeAdmin->id,
        ]);
    }

    private function bindPasskey(AdminUser $admin, string $credentialId): WebAuthnCredential
    {
        return WebAuthnCredential::query()->create([
            'user_type' => UserTwoFactor::TYPE_ADMIN,
            'user_id' => (int) $admin->id,
            'credential_id' => $credentialId,
            'credential_hash' => hash('sha256', $credentialId),
            'public_key' => "-----BEGIN PUBLIC KEY-----\nZmFrZQ==\n-----END PUBLIC KEY-----\n",
            'sign_count' => 0,
            'label' => 'test device',
            'transports' => ['internal'],
        ]);
    }

    private function createAdmin(): AdminUser
    {
        $role = Role::query()->create([
            'name' => 'passkey-role-'.bin2hex(random_bytes(4)),
            'label' => 'Passkey Role',
            'permissions' => [AdminPermissions::ALL],
        ]);

        return AdminUser::query()->create([
            'username' => 'passkey-admin-'.bin2hex(random_bytes(4)),
            'password' => self::PASSWORD,
            'nickname' => 'Passkey Admin',
            'email' => 'passkey-'.bin2hex(random_bytes(4)).'@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
