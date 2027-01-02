<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Models\AdminUser;
use App\Models\ApiKey;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\UserTwoFactorRecoveryCode;
use App\Models\WebAuthnCredential;
use App\Services\Auth\AuthService;
use App\Services\Auth\SocialLoginPluginResolver;
use App\Services\Auth\SocialLoginService;
use App\Services\Auth\TwoFactor\LoginChallengeService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use App\Services\User\UserService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * SEC-001 / SEC-002 / SEC-003 / SEC-006 / SEC-007 / SEC-008 / SEC-022 / SEC-023
 * 数据库与完整 HTTP 链路回归测试（供 CI MySQL 环境执行）。
 */
final class AuthAccessRemediationTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'Temp@123456';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Cache::store('redis_volatile')->flush();
        Setting::forgetAllCachedGroups();
    }

    public function test_sec_001_client_passkey_step_up_granular_revocation_and_admin_revoke(): void
    {
        if (! Schema::hasTable('webauthn_credentials')) {
            $this->markTestSkipped('webauthn_credentials 表不存在');
        }

        $user = $this->createClientUser();
        $cred = $this->bindPasskey($user);

        // 1. 客户端注册挑战、Step-Up 挑战路由与删除均要求正确授权与 Step-Up
        Sanctum::actingAs($user);
        $this->postJson('/api/v2/client/auth/passkey/step-up/options')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonStructure(['data' => ['publicKey' => ['challenge', 'allowCredentials'], 'challenge_token']]);

        $this->postJson('/api/v2/client/auth/passkey/register/options', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
        $this->deleteJson('/api/v2/client/auth/passkey/'.$cred->id, [])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 凭密码通过 Step-Up
        $this->postJson('/api/v2/client/auth/passkey/register/options', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 无密码用户凭一次性 Passkey Step-Up Proof 也可通过（不死锁）
        $proof = app(WebAuthnService::class)->issueStepUpProof(UserTwoFactor::TYPE_CLIENT, (int) $user->id, 'Symfony');
        $this->withHeader('User-Agent', 'Symfony')
            ->postJson('/api/v2/client/auth/passkey/register/options', ['step_up_token' => $proof])
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 2. 临时冻结（toggleStatus）不得物理删除 Passkey
        app(UserService::class)->toggleStatus($user);
        $this->assertSame(0, (int) $user->fresh()->status);
        $this->assertTrue(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());
        app(UserService::class)->toggleStatus($user->fresh());
        $this->assertSame(1, (int) $user->fresh()->status);

        // 3. 自助改密默认保留 Passkey，显式 revoke_passkeys=true 时撤销
        app(AuthService::class)->updateClientPassword($user->fresh(), self::PASSWORD, 'NewPass@123456', ['ip_address' => '127.0.0.1']);
        $this->assertTrue(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());

        app(AuthService::class)->updateClientPassword($user->fresh(), 'NewPass@123456', self::PASSWORD, ['ip_address' => '127.0.0.1', 'revoke_passkeys' => true]);
        $this->assertFalse(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());

        // 4. 忘记密码重置必须物理撤销全部 Passkey
        $this->bindPasskey($user);
        app(AuthService::class)->resetClientPassword($user->fresh(), 'ResetPass@123456');
        $this->assertFalse(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());

        // 5. 管理员改密默认撤销 Passkey；显式 revoke_passkeys=false 可保留
        $this->bindPasskey($user);
        app(UserService::class)->update($user->fresh(), ['password' => 'KeepPasskey@123', 'revoke_passkeys' => false]);
        $this->assertTrue(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());

        app(UserService::class)->update($user->fresh(), ['password' => 'RevokePasskey@123']);
        $this->assertFalse(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());

        // 6. 管理端独立端点 DELETE /api/v2/admin/users/{user}/passkeys 撤销 Passkey 与会话
        $this->bindPasskey($user);
        $user->createToken('client-token');
        $admin = $this->createAdmin([AdminPermissions::USER_MANAGE]);
        Sanctum::actingAs($admin);

        $this->deleteJson('/api/v2/admin/users/'.$user->id.'/passkeys')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.passkeys_revoked', 1);

        $this->assertFalse(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_sec_002_and_sec_003_generic_settings_permission_matrix_and_zero_price_guard(): void
    {
        $superAdmin = $this->createAdmin([AdminPermissions::ALL]);
        $settingsOnlyAdmin = $this->createAdmin([
            AdminPermissions::SETTINGS_VIEW,
            AdminPermissions::SETTINGS_MANAGE,
            AdminPermissions::SETTINGS_SECRET_REVEAL,
        ]);

        // 专用分组即便是超管在通用 /settings 上也被硬拒 403
        Sanctum::actingAs($superAdmin);
        foreach (['ticket_upstream', 'ticket_pre_reply', 'open_api', 'ai', 'nonexistent_group'] as $group) {
            $this->getJson('/api/v2/admin/settings?group='.$group)
                ->assertForbidden()
                ->assertJsonPath('code', 40300);

            $this->postJson('/api/v2/admin/settings', ['group' => $group, 'settings' => ['k' => 'v']])
                ->assertForbidden()
                ->assertJsonPath('code', 40300);

            $this->getJson('/api/v2/admin/settings/'.$group.'/secrets/api_key')
                ->assertForbidden()
                ->assertJsonPath('code', 40300);
        }

        // 仅持 SETTINGS_* 权限的管理员无权经通用 /settings 访问商品域、财务域、站点与安全域
        Sanctum::actingAs($settingsOnlyAdmin);
        foreach (['traffic_package_catalog', 'traffic_package', 'product_display', 'finance', 'security', 'home_hero'] as $restrictedGroup) {
            $this->postJson('/api/v2/admin/settings', [
                'group' => $restrictedGroup,
                'settings' => ['items' => '[]'],
            ])->assertForbidden()->assertJsonPath('code', 40300);
        }

        // 只读 settings.view 访客无权经通用 /settings 读取 finance 与 security 分组
        $visitorAdmin = $this->createAdmin([AdminPermissions::SETTINGS_VIEW]);
        Sanctum::actingAs($visitorAdmin);
        foreach (['finance', 'security'] as $sensitiveGroup) {
            $this->getJson('/api/v2/admin/settings?group='.$sensitiveGroup)
                ->assertForbidden()
                ->assertJsonPath('code', 40300);
        }

        // SEC-003：超管尝试保存已启用且 price=0 的流量包必须被 422 拒绝
        Sanctum::actingAs($superAdmin);
        $this->postJson('/api/v2/admin/settings', [
            'group' => 'traffic_package_catalog',
            'settings' => [
                'items' => json_encode([[
                    'category_id' => 1,
                    'product_type' => 'dcimcloud',
                    'target_value' => 1024,
                    'price' => 0,
                    'enabled' => 1,
                ]]),
            ],
        ])->assertStatus(422)->assertJsonPath('code', 42200);
    }

    public function test_sec_006_email_registration_drops_unverified_phone(): void
    {
        $email = 'sec006-'.bin2hex(random_bytes(4)).'@example.test';
        app(VerificationCodeService::class)->storeEmailCode('guest', $email, '123456', purpose: 'register');

        $response = $this->postJson('/api/v2/client/register', [
            'account' => $email,
            'email' => $email,
            'phone' => '13912345678',
            'code' => '123456',
            'password' => 'StrongPass@123',
            'password_confirmation' => 'StrongPass@123',
        ])->assertOk()->assertJsonPath('code', 0);

        $user = User::query()->findOrFail((int) $response->json('data.user.id'));
        $this->assertSame($email, (string) $user->email);
        $this->assertNull($user->phone);
    }

    public function test_sec_007_social_redirect_and_callback_enforce_nonce_cookie(): void
    {
        config([
            'app.url' => 'https://api.example.test',
            'app.client_console_url' => 'https://console.example.test',
        ]);

        $provider = Mockery::mock(SocialLoginProvider::class);
        $provider->shouldReceive('isEnabled')->andReturn(true);
        $provider->shouldReceive('autoRegisterEnabled')->andReturn(false);
        $provider->shouldReceive('key')->andReturn(SocialLoginService::PROVIDER_RAINBOW);
        $provider->shouldReceive('authorizeUrl')->andReturn('https://rainbow.example.test/connect');
        $provider->shouldReceive('fetchUser')->andReturn([
            'social_uid' => 'uid-sec007-'.bin2hex(random_bytes(4)),
            'nickname' => '测试',
            'avatar' => '',
        ]);
        $this->mock(SocialLoginPluginResolver::class)->shouldReceive('resolve')->andReturn($provider);

        $redirectRes = $this->postJson('/api/v2/client/auth/social/qq/redirect', [
            'redirect_uri' => 'https://console.example.test/client/login',
        ])->assertOk();

        $state = (string) $redirectRes->json('data.state');
        $nonceCookie = collect($redirectRes->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === 'social_state_nonce');
        $this->assertNotNull($nonceCookie);

        // 缺少 cookie 回调必须 422 拒绝
        $this->postJson('/api/v2/client/auth/social/qq/callback', [
            'code' => 'auth-code',
            'state' => $state,
        ])->assertStatus(422)->assertJsonPath('code', 42200);
    }

    public function test_sec_008_refund_service_cancels_service_on_full_refund(): void
    {
        $user = $this->createClientUser();
        $product = Product::query()->first();
        if (! $product instanceof Product) {
            $this->markTestSkipped('无可用商品测试夹具');
        }

        $order = Order::query()->create([
            'order_no' => 'ORDSEC008'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'billing_cycle' => 'monthly',
            'amount' => '50.00',
            'paid_amount' => '50.00',
            'status' => OrderStatus::PAID,
            'paid_at' => now(),
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'INVSEC008'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'amount' => '50.00',
            'paid_amount' => '50.00',
            'status' => InvoiceStatus::PAID,
            'paid_at' => now(),
            'due_date' => now()->addDay(),
        ]);

        Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'gateway_key' => PaymentGatewayCode::ALIPAY,
            'amount' => '50.00',
            'status' => PaymentStatus::SUCCESS,
            'paid_at' => now(),
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'product_id' => (int) $product->id,
            'name' => 'sec008-srv',
            'status' => ServiceStatus::PENDING,
            'billing_cycle' => 'monthly',
            'amount' => '50.00',
        ]);

        $result = app(UserService::class)->refundService($user->fresh(), (int) $service->id, [
            'refund_method' => 'balance',
            'amount' => '50.00',
            'remark' => 'SEC-008 full refund cancellation test',
        ], ['operator_id' => 1, 'operator_name' => 'admin'], false);

        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->fresh()->status);
        $this->assertSame(ServiceStatus::CANCELLED, (int) $result['service_status']);
    }

    public function test_sec_023_delete_user_revokes_all_credentials_atomically(): void
    {
        $user = $this->createClientUser();
        $user->createToken('client-token');
        $initialVersion = (int) ($user->api_access_version ?? 0);

        if (Schema::hasTable('api_keys')) {
            ApiKey::query()->create([
                'user_id' => (int) $user->id,
                'name' => 'sec023-key',
                'key_prefix' => 'tk_sec023',
                'secret_hash' => hash('sha256', 'sec023-secret-'.bin2hex(random_bytes(8))),
                'secret_last4' => '1234',
                'status' => ApiKey::STATUS_ENABLED,
            ]);
        }

        if (Schema::hasTable('webauthn_credentials')) {
            $this->bindPasskey($user);
        }

        if (Schema::hasTable('user_two_factors')) {
            UserTwoFactor::query()->create([
                'user_type' => UserTwoFactor::TYPE_CLIENT,
                'user_id' => (int) $user->id,
                'secret_cipher' => 'JBSWY3DPEHPK3PXP',
                'enabled_at' => now(),
                'failed_attempts' => 0,
            ]);
        }

        $challenge = app(LoginChallengeService::class)->issue(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
            'password',
            '127.0.0.1',
            'TestUA'
        );

        app(UserService::class)->deleteUser($user, ['operator_id' => 1, 'operator_name' => 'admin']);

        $deleted = User::withTrashed()->findOrFail((int) $user->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame(0, $deleted->tokens()->count());
        if (Schema::hasColumn('users', 'api_access_version')) {
            $this->assertSame($initialVersion + 1, (int) $deleted->api_access_version);
        }
        if (Schema::hasTable('api_keys')) {
            $this->assertSame(0, ApiKey::query()->where('user_id', (int) $user->id)->where('status', ApiKey::STATUS_ENABLED)->count());
        }
        if (Schema::hasTable('webauthn_credentials')) {
            $this->assertFalse(WebAuthnCredential::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());
        }
        if (Schema::hasTable('user_two_factors')) {
            $this->assertFalse(UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());
        }
        if (Schema::hasTable('user_two_factor_recovery_codes')) {
            $this->assertFalse(UserTwoFactorRecoveryCode::query()->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)->exists());
        }
        $this->assertNull(app(LoginChallengeService::class)->resolve($challenge['challenge_token'], UserTwoFactor::TYPE_CLIENT, 'TestUA'));
    }

    private function createClientUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->create([
            'email' => 'sec-remediation-'.$suffix.'@example.test',
            'password' => self::PASSWORD,
            'phone' => '137'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'sec-remediation-'.$suffix,
            'label' => 'Sec Remediation',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'sec-remediation-'.$suffix,
            'password' => self::PASSWORD,
            'role_id' => (int) $role->id,
            'email' => 'sec-remediation-admin-'.$suffix.'@example.test',
            'status' => 1,
        ]);
    }

    private function bindPasskey(User $user): WebAuthnCredential
    {
        return WebAuthnCredential::query()->create([
            'user_type' => UserTwoFactor::TYPE_CLIENT,
            'user_id' => (int) $user->id,
            'credential_id' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'credential_hash' => hash('sha256', bin2hex(random_bytes(8))),
            'public_key' => 'test-public-key',
            'sign_count' => 0,
            'label' => '测试设备',
            'transports' => ['internal'],
        ]);
    }
}
