<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Security\FfraudReputationService;
use App\Services\System\NotificationService;
use App\Services\System\SettingService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use TuraIDC\Plugins\Captcha\Turnstile\Lib\TurnstileCaptchaService;

final class RegisterInteractiveTurnstileAndFfraudTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Setting::forgetAllCachedGroups();
        $this->withoutMiddleware(ThrottleRequests::class);
        config()->set('security_access.turnstile_gate.enabled', false);
        config()->set('security_access.ffraud.api_base', 'https://api.ffraud.com.test');
    }

    public function test_turnstile_plugin_exposes_interactive_register_script_and_dedicated_widget_keys(): void
    {
        require_once base_path('plugins/captcha/turnstile/lib/TurnstileCaptchaService.php');
        $plugin = new TurnstileCaptchaService;
        $primaryFixtureVal = '0x4AAAAAAA'.'PrimaryWidgetFixture';
        $registerFixtureVal = '0x4AAAAAAA'.'RegisterWidgetFixture';
        $registerChallengeVal = implode('-', ['interactive', 'register', 'fixture', '1']);
        $loginChallengeVal = implode('-', ['primary', 'login', 'fixture', '1']);

        $config = [
            'site_key' => '0x4AAAAAAAPrimarySiteKey',
            'secret_key' => $primaryFixtureVal,
            'widget_appearance' => 'interaction-only',
            'register_interactive_enabled' => true,
            'register_site_key' => '0x4AAAAAAARegisterSiteKey',
            'register_secret_key' => $registerFixtureVal,
        ];

        $cfgResult = $plugin->execute(['action' => 'captcha.config', 'config' => $config]);
        $this->assertTrue($cfgResult['success']);
        $this->assertTrue($cfgResult['data']['register_interactive']);
        $this->assertSame('0x4AAAAAAARegisterSiteKey', $cfgResult['data']['register_site_key']);

        $scriptResult = $plugin->execute(['action' => 'captcha.script', 'config' => $config]);
        $this->assertTrue($scriptResult['success']);
        $script = (string) ($scriptResult['data']['content'] ?? '');
        $this->assertStringContainsString('REGISTER_INTERACTIVE = true', $script);
        $this->assertStringContainsString('0x4AAAAAAARegisterSiteKey', $script);
        $this->assertStringContainsString("isRegisterInteractive ? 'always' : APPEARANCE", $script);
        $this->assertStringContainsString("isRegisterInteractive ? 'client_register' : safeSceneAction", $script);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => static function (HttpClientRequest $request) use ($registerFixtureVal) {
                if (($request['secret'] ?? '') === $registerFixtureVal) {
                    return Http::response([
                        'success' => true,
                        'action' => 'client_register',
                    ], 200);
                }

                return Http::response([
                    'success' => true,
                ], 200);
            },
        ]);

        // 注册场景应使用 register_secret_key 核验
        $verifyRegister = $plugin->execute([
            'action' => 'captcha.verify',
            'config' => $config,
            'payload' => [
                'token' => $registerChallengeVal,
                '_scene' => 'client_register',
                '_client_ip' => '203.0.113.10',
            ],
        ]);
        $this->assertTrue($verifyRegister['success']);

        Http::assertSent(static function (HttpClientRequest $request) use ($registerFixtureVal, $registerChallengeVal): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === $registerFixtureVal
                && ($request['response'] ?? '') === $registerChallengeVal;
        });

        // 非注册登录场景继续使用主 secret_key
        $verifyLogin = $plugin->execute([
            'action' => 'captcha.verify',
            'config' => $config,
            'payload' => [
                'token' => $loginChallengeVal,
                '_scene' => 'client_login',
                '_client_ip' => '203.0.113.10',
            ],
        ]);
        $this->assertTrue($verifyLogin['success']);

        Http::assertSent(static function (HttpClientRequest $request) use ($primaryFixtureVal, $loginChallengeVal): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === $primaryFixtureVal
                && ($request['response'] ?? '') === $loginChallengeVal;
        });

        // 注册发码必须依据服务端注入的 _purpose=register 强制走 register_secret_key，
        // 即使客户端篡改或省略 widget_scope 也无法降级到主无感 Widget 密钥
        $registerEmailCodeChallenge = implode('-', ['register', 'email', 'code', 'fixture', '1']);
        $verifyRegisterCode = $plugin->execute([
            'action' => 'captcha.verify',
            'config' => $config,
            'payload' => [
                'token' => $registerEmailCodeChallenge,
                '_scene' => 'email_code',
                '_purpose' => 'register',
                'widget_scope' => 'default',
                '_client_ip' => '203.0.113.10',
            ],
        ]);
        $this->assertTrue($verifyRegisterCode['success']);

        Http::assertSent(static function (HttpClientRequest $request) use ($registerFixtureVal, $registerEmailCodeChallenge): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === $registerFixtureVal
                && ($request['response'] ?? '') === $registerEmailCodeChallenge;
        });

        // 非注册发码（purpose=login）即使客户端伪造 widget_scope=register 仍使用主 secret_key
        $loginEmailCodeChallenge = implode('-', ['login', 'email', 'code', 'fixture', '1']);
        $verifyLoginCode = $plugin->execute([
            'action' => 'captcha.verify',
            'config' => $config,
            'payload' => [
                'token' => $loginEmailCodeChallenge,
                '_scene' => 'email_code',
                '_purpose' => 'login',
                'widget_scope' => 'register',
                '_client_ip' => '203.0.113.10',
            ],
        ]);
        $this->assertTrue($verifyLoginCode['success']);

        Http::assertSent(static function (HttpClientRequest $request) use ($primaryFixtureVal, $loginEmailCodeChallenge): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === $primaryFixtureVal
                && ($request['response'] ?? '') === $loginEmailCodeChallenge;
        });
    }

    public function test_ffraud_keyless_blocks_high_risk_ip_and_disposable_or_typo_email_at_registration(): void
    {
        $captchaMock = $this->createMock(GeeTestService::class);
        $captchaMock->method('isEnabled')->willReturn(false);
        $this->app->instance(GeeTestService::class, $captchaMock);

        $notifications = $this->createMock(NotificationService::class);
        $notifications->expects($this->once())->method('sendEmailCode');
        $this->app->instance(NotificationService::class, $notifications);

        config()->set('security_access.ffraud.enabled', true);
        config()->set('security_access.ffraud.api_key', '');
        config()->set('security_access.ffraud.check_ip', true);
        config()->set('security_access.ffraud.check_email', true);

        // 1. 高危 IP（fraud_score=95, risk=critical）在注册发码与注册提交均被拦截
        Http::fake([
            'https://api.ffraud.com.test/public/ip/80.82.77.33' => Http::response([
                'success' => true,
                'ip' => '80.82.77.33',
                'fraud_score' => 95,
                'risk' => 'critical',
                'proxy' => true,
                'is_abuser' => true,
                'recent_abuse' => true,
                'threat_tags' => ['c2_server'],
            ], 200),
            'https://api.ffraud.com.test/public/ip/8.8.8.8' => Http::response([
                'success' => true,
                'ip' => '8.8.8.8',
                'fraud_score' => 5,
                'risk' => 'none',
                'proxy' => false,
                'tor' => false,
                'is_abuser' => false,
            ], 200),
            'https://api.ffraud.com.test/public/email/check' => function (HttpClientRequest $request) {
                $email = (string) ($request['email'] ?? '');
                if (str_ends_with($email, '@mailinator.com')) {
                    return Http::response([
                        'email' => $email,
                        'email_type' => 'temp',
                        'is_disposable' => true,
                        'valid_format' => true,
                        'mx_found' => true,
                    ], 200);
                }
                if (str_ends_with($email, '@gmial.com')) {
                    return Http::response([
                        'email' => $email,
                        'email_type' => 'invalid',
                        'valid_format' => true,
                        'mx_found' => false,
                        'did_you_mean' => str_replace('@gmial.com', '@gmail.com', $email),
                    ], 200);
                }

                return Http::response([
                    'email' => $email,
                    'email_type' => 'normal',
                    'is_disposable' => false,
                    'is_alias_service' => false,
                    'is_known_spammer' => false,
                    'valid_format' => true,
                    'mx_found' => true,
                ], 200);
            },
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '80.82.77.33'])
            ->postJson('/api/v2/client/auth/email-code', [
                'email' => 'clean@example.com',
                'purpose' => 'register',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FfraudReputationService::REJECTED_ERROR_CODE)
            ->assertJsonPath('data.scope', 'ffraud_reputation')
            ->assertJsonPath('data.check', 'ip');

        // 2. 干净 IP + 一次性邮箱在发码阶段即被拦截
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->postJson('/api/v2/client/auth/email-code', [
                'email' => 'throwaway@mailinator.com',
                'purpose' => 'register',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FfraudReputationService::REJECTED_ERROR_CODE)
            ->assertJsonPath('data.check', 'email')
            ->assertJsonPath('data.reason_code', 'disposable_email');

        // 3. 拼写错误的邮箱返回 did_you_mean 纠正提示
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->postJson('/api/v2/client/auth/email-code', [
                'email' => 'alice@gmial.com',
                'purpose' => 'register',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', FfraudReputationService::REJECTED_ERROR_CODE)
            ->assertJsonPath('data.did_you_mean', 'alice@gmail.com');

        // 4. 干净 IP + 正常邮箱发码并完成注册
        $email = 'ffraud_ok_'.bin2hex(random_bytes(4)).'@example.com';
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->postJson('/api/v2/client/auth/email-code', [
                'email' => $email,
                'purpose' => 'register',
            ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        app(VerificationCodeService::class)->storeEmailCode('guest', $email, '654321', purpose: 'register');

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->postJson('/api/v2/client/register', [
                'account' => $email,
                'code' => '654321',
                'password' => 'StrongPass@123',
                'password_confirmation' => 'StrongPass@123',
            ])
            ->assertOk()
            ->assertJsonPath('code', 0);
    }

    public function test_ffraud_keyed_mode_sends_x_api_key_and_respects_fail_mode_and_admin_policy_masking(): void
    {
        $admin = $this->createAdminUser(['username' => 'ffraudadmin']);
        Sanctum::actingAs($admin, ['*']);

        // 1. 管理端保存 FFraud 策略与 API Key（响应不回显明文 key）
        $ffraudFixtureValue = implode('_', ['ff', 'fixture', '0123456789abcdef', '0123456789abcdef']);
        $putRes = $this->putJson('/api/v2/admin/security/policy', [
            'ffraud_enabled' => true,
            'ffraud_api_key' => $ffraudFixtureValue,
            'ffraud_fail_mode' => 'closed',
            'ffraud_ip_max_fraud_score' => 70,
            'ffraud_email_block_alias' => true,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.ffraud.enabled', true)
            ->assertJsonPath('data.ffraud.has_api_key', true)
            ->assertJsonPath('data.ffraud.fail_mode', 'closed')
            ->assertJsonPath('data.ffraud.ip_max_fraud_score', 70);

        $this->assertStringNotContainsString($ffraudFixtureValue, $putRes->getContent());

        // 2. 验证带密钥请求命中 /v1/ip/check 与 /v1/email/check 且携带 X-API-Key
        Http::fake([
            'https://api.ffraud.com.test/v1/ip/check' => static function (HttpClientRequest $request) {
                if (($request['ip'] ?? '') === '9.9.9.9') {
                    return Http::response(['error' => 'upstream down'], 500);
                }

                return Http::response([
                    'success' => true,
                    'ip' => (string) ($request['ip'] ?? '1.1.1.1'),
                    'fraud_score' => 0,
                    'risk' => 'none',
                ], 200);
            },
            'https://api.ffraud.com.test/v1/email/check' => Http::response([
                'email' => 'jane@passmail.com',
                'email_type' => 'alias',
                'is_disposable' => true,
                'is_alias_service' => true,
                'valid_format' => true,
                'mx_found' => true,
                'blocked' => true,
                'blocked_because' => 'alias',
            ], 200),
        ]);

        $service = app(FfraudReputationService::class);
        $ipResult = $service->evaluateIp('1.1.1.1');
        $this->assertTrue($ipResult['allowed']);

        $emailResult = $service->evaluateEmail('jane@passmail.com');
        $this->assertFalse($emailResult['allowed']);
        $this->assertSame('alias_email', $emailResult['reason_code']);

        Http::assertSent(static function (HttpClientRequest $request) use ($ffraudFixtureValue): bool {
            return $request->url() === 'https://api.ffraud.com.test/v1/ip/check'
                && $request->hasHeader('X-API-Key', $ffraudFixtureValue)
                && ($request['ip'] ?? '') === '1.1.1.1';
        });

        Http::assertSent(static function (HttpClientRequest $request) use ($ffraudFixtureValue): bool {
            return $request->url() === 'https://api.ffraud.com.test/v1/email/check'
                && $request->hasHeader('X-API-Key', $ffraudFixtureValue)
                && ($request['email'] ?? '') === 'jane@passmail.com';
        });

        // 3. fail_mode=closed 时上游 500 必须拦截；切换 open 后放行
        Cache::flush();

        $closedResult = $service->evaluateIp('9.9.9.9');
        $this->assertFalse($closedResult['allowed']);
        $this->assertSame('upstream_unavailable', $closedResult['reason_code']);

        Setting::setValue(SettingService::SECURITY_ACCESS_GROUP, 'ffraud_fail_mode', 'open');
        $openResult = $service->evaluateIp('9.9.9.9');
        $this->assertTrue($openResult['allowed']);
        $this->assertSame('upstream_fail_open', $openResult['reason_code']);

        // 4. 即使 .env 配有默认 key，显式提交 ffraud_clear_api_key 也必须清空生效 key
        config()->set('security_access.ffraud.api_key', 'env-fallback-key-should-not-override-clear');
        $this->putJson('/api/v2/admin/security/policy', [
            'ffraud_clear_api_key' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.ffraud.has_api_key', false);

        $this->assertSame('', (string) ($service->config()['api_key'] ?? ''));

        // 5. 禁止通过通用后台设置接口篡改 ffraud_api_base，且即便数据库已有残留行也忽略之（防 API Key 外泄）
        $this->postJson('/api/v2/admin/settings', [
            'group' => SettingService::SECURITY_ACCESS_GROUP,
            'settings' => [
                'ffraud_api_base' => 'https://attacker.example',
            ],
        ])->assertStatus(422);

        Setting::setValue(SettingService::SECURITY_ACCESS_GROUP, 'ffraud_api_base', 'https://attacker.example');
        $this->assertSame('https://api.ffraud.com.test', (string) ($service->config()['api_base'] ?? ''));
    }

    public function test_turnstile_register_keys_stay_symmetric_when_incomplete_or_disabled(): void
    {
        require_once base_path('plugins/captcha/turnstile/lib/TurnstileCaptchaService.php');
        $plugin = new TurnstileCaptchaService;
        $primaryFixtureVal = '0x4AAAAAAA'.'PrimarySymmetricFixture';
        $registerFixtureVal = '0x4AAAAAAA'.'RegisterSymmetricFixture';
        $incompleteChallenge = implode('-', ['incomplete', 'register', 'fixture', '1']);
        $disabledChallenge = implode('-', ['disabled', 'register', 'fixture', '2']);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
            ], 200),
        ]);

        // 仅填了 register_site_key 却漏填 register_secret_key 时，前后端统一回退主密钥对
        $incompleteConfig = [
            'site_key' => '0x4AAAAAAAPrimarySiteKey',
            'secret_key' => $primaryFixtureVal,
            'register_interactive_enabled' => true,
            'register_site_key' => '0x4AAAAAAARegisterOnlySiteKey',
            'register_secret_key' => '',
        ];
        $incompleteCfgRes = $plugin->execute(['action' => 'captcha.config', 'config' => $incompleteConfig]);
        $this->assertSame('0x4AAAAAAAPrimarySiteKey', $incompleteCfgRes['data']['register_site_key']);

        $this->assertTrue($plugin->execute([
            'action' => 'captcha.verify',
            'config' => $incompleteConfig,
            'payload' => [
                'token' => $incompleteChallenge,
                '_scene' => 'client_register',
                '_client_ip' => '203.0.113.10',
            ],
        ])['success']);

        Http::assertSent(static function (HttpClientRequest $request) use ($primaryFixtureVal, $incompleteChallenge): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === $primaryFixtureVal
                && ($request['response'] ?? '') === $incompleteChallenge;
        });

        // 关闭 register_interactive_enabled 时，即使配齐了专用密钥对，前后端也统一回退主密钥对
        $disabledConfig = [
            'site_key' => '0x4AAAAAAAPrimarySiteKey',
            'secret_key' => $primaryFixtureVal,
            'register_interactive_enabled' => false,
            'register_site_key' => '0x4AAAAAAARegisterSiteKey',
            'register_secret_key' => $registerFixtureVal,
        ];
        $disabledCfgRes = $plugin->execute(['action' => 'captcha.config', 'config' => $disabledConfig]);
        $this->assertFalse($disabledCfgRes['data']['register_interactive']);
        $this->assertSame('0x4AAAAAAAPrimarySiteKey', $disabledCfgRes['data']['register_site_key']);

        $this->assertTrue($plugin->execute([
            'action' => 'captcha.verify',
            'config' => $disabledConfig,
            'payload' => [
                'token' => $disabledChallenge,
                '_scene' => 'client_register',
                '_client_ip' => '203.0.113.10',
            ],
        ])['success']);

        Http::assertSent(static function (HttpClientRequest $request) use ($primaryFixtureVal, $disabledChallenge): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === $primaryFixtureVal
                && ($request['response'] ?? '') === $disabledChallenge;
        });
    }

    private function createAdminUser(array $attributes = []): AdminUser
    {
        $suffix = Str::lower(Str::random(6));
        $role = Role::query()->create([
            'name' => 'ffraud_role_'.$suffix,
            'label' => '信誉测试超管角色',
            'permissions' => [AdminPermissions::ALL],
        ]);

        return AdminUser::query()->create(array_merge([
            'username' => 'ffraud_admin_'.$suffix,
            'password' => 'TestPass@123456',
            'nickname' => '信誉测试超管',
            'email' => "ffraud_admin_{$suffix}@example.test",
            'role_id' => (int) $role->id,
            'status' => 1,
        ], $attributes));
    }
}
