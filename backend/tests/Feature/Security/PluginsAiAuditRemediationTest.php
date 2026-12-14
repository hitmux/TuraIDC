<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

require_once __DIR__.'/../../../plugins/addons/zjmf_bridge/tests/Support/InstallsZjmfBridgeAddon.php';

use App\Contracts\Integrations\Plugins\PluginLifecycleInterface;
use App\Exceptions\BusinessException;
use App\Models\IntegrationPlugin;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginLifecycleRunner;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\SmtpMailTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\InstallsZjmfBridgeAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\ZjmfBridge\Logic\ZjmfBridge;
use TuraIDC\Plugins\Addons\ZjmfBridge\Services\ZjmfTokenService;
use TuraIDC\Plugins\Captcha\Corptcha\Lib\CorptchaCaptchaService;
use TuraIDC\Plugins\Captcha\Vaptcha\Lib\VaptchaCaptchaService;
use TuraIDC\Plugins\Certification\AlipayCertify\Logic\AlipayCertifyClient;
use TuraIDC\Plugins\Certification\BaiduFace\Logic\BaiduFaceClient;
use TuraIDC\Plugins\Certification\LeafFace\Logic\LeafFaceClient;
use TuraIDC\Plugins\Gateways\Gorixpay\Lib\GorixPayClient;
use TuraIDC\Plugins\Mail\MultiSmtpRoundRobin\Lib\MultiSmtpRoundRobinService;
use TuraIDC\Plugins\Servers\KangHostx\Lib\KangHostxClient;
use TuraIDC\Plugins\Servers\RainyunRcs\Lib\RainyunClient;
use TuraIDC\Plugins\Servers\TuraOpenApi\Lib\TuraOpenApiClient;
use TuraIDC\Plugins\Sms\AliyunSms\Lib\AliyunSmsApiClient;
use TuraIDC\Plugins\Social\Rainbow\Lib\RainbowClient;

/**
 * 插件安全与原生部署审计修复回归测试（SEC-H9, SEC-M12/M13/M16, BUG-H8 及原生 Nginx/部署加固）。
 */
class PluginsAiAuditRemediationTest extends TestCase
{
    use InstallsZjmfBridgeAddon;

    public static bool $externalCacheClearHookCalled = false;

    public static function externalCacheClearSpy(array $config): void
    {
        self::$externalCacheClearHookCalled = true;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$externalCacheClearHookCalled = false;
    }

    // ------------------------------------------------------------------ SEC-H9

    public function test_sec_h9_nine_plugin_clients_block_private_ip_ssrf(): void
    {
        $this->loadPlugins([
            ['upstream', 'tura_open_api'],
            ['upstream', 'kanghostx'],
            ['upstream', 'rainyun_rcs'],
            ['verification', 'leaf_face'],
            ['verification', 'baidu_face'],
            ['verification', 'alipay_certify'],
            ['captcha', 'corptcha'],
            ['captcha', 'vaptcha'],
            ['sms', 'aliyun_sms'],
        ]);

        Http::fake();

        $privateSupplier = (new Supplier)->forceFill([
            'id' => 1,
            'api_url' => 'http://127.0.0.1:8888',
            'api_key' => 'k',
        ]);

        // 1. TuraOpenApiClient
        try {
            (new TuraOpenApiClient)->get($privateSupplier, '/api/v2/open/products');
            $this->fail('TuraOpenApiClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 2. KangHostxClient
        try {
            (new KangHostxClient)->info($privateSupplier);
            $this->fail('KangHostxClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 3. RainyunClient
        try {
            (new RainyunClient)->request($privateSupplier, 'GET', '/user/');
            $this->fail('RainyunClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 4. LeafFaceClient
        try {
            (new LeafFaceClient([
                'api_base_url' => 'http://169.254.169.254',
                'app_id' => 'app',
                'app_secret' => 'sec',
            ]))->queryStatus('TASK-1');
            $this->fail('LeafFaceClient 必须拒绝内网/元数据地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 5. BaiduFaceClient
        try {
            (new BaiduFaceClient([
                'api_key' => 'ak',
                'secret_key' => 'sk',
                'oauth_endpoint' => 'http://127.0.0.1/oauth',
                'h5_result_endpoint' => 'http://127.0.0.1/result',
            ]))->queryStatus('VT-1');
            $this->fail('BaiduFaceClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 6. AlipayCertifyClient
        $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($keyPair, $privatePem);
        $publicPem = (string) (openssl_pkey_get_details($keyPair)['key'] ?? '');
        try {
            (new AlipayCertifyClient([
                'app_id' => '20210001',
                'private_key' => (string) $privatePem,
                'alipay_public_key' => $publicPem,
                'gateway_url' => 'http://127.0.0.1/gateway.do',
            ]))->queryStatus('CERT-1');
            $this->fail('AlipayCertifyClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 7. CorptchaCaptchaService (fail-closed)
        $corptchaResult = (new CorptchaCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok-1'],
            'config' => [
                'site_key' => 'site-k',
                'secret' => 'sec-k',
                'api_base_url' => 'http://127.0.0.1:9000',
                'purpose' => 'login',
            ],
        ]);
        $this->assertFalse($corptchaResult['success']);

        // 8. VaptchaCaptchaService (fail-closed)
        $vaptchaResult = (new VaptchaCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok-1', 'knock' => 'k-1', '_client_ip' => '1.1.1.1'],
            'config' => [
                'vid' => 'vid-1',
                'vkey' => 'vkey-1',
                'verify_endpoint' => 'http://127.0.0.1:9001/verify',
            ],
        ]);
        $this->assertFalse($vaptchaResult['success']);

        // 9. AliyunSmsApiClient (fail-closed)
        $smsResult = (new AliyunSmsApiClient([
            'access_key' => 'ak',
            'secret_key' => 'sk',
            'sign_name' => 'TestSign',
            'template_code' => 'SMS_001',
            'endpoint' => '127.0.0.1',
        ]))->sendVerifyCode('13800138000', '123456');
        $this->assertFalse($smsResult['success']);

        // 10. GorixPayClient：拒绝明文 HTTP、内网 SSRF 与回调算法降级
        $this->loadPlugins([
            ['payment', 'gorixpay'],
            ['social', 'rainbow'],
        ]);
        $gorixHttp = new GorixPayClient([
            'enabled' => true,
            'version' => 'V1',
            'merchant_id' => '10001',
            'merchant_key' => 'secret-key',
            'api_endpoint' => 'http://pay.example.test',
        ]);
        $this->assertFalse($gorixHttp->isEnabled(), 'GorixPayClient 必须拒绝明文 HTTP 接口地址');

        $gorixSsrf = new GorixPayClient([
            'enabled' => true,
            'version' => 'V1',
            'merchant_id' => '10001',
            'merchant_key' => 'secret-key',
            'api_endpoint' => 'https://127.0.0.1:8443',
        ]);
        try {
            $gorixSsrf->precreate('PAY-SSRF-1', 10.0, 'test', 'alipay');
            $this->fail('GorixPayClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        $gorixV2 = new GorixPayClient([
            'enabled' => true,
            'version' => 'V2',
            'merchant_id' => '10001',
            'merchant_key' => 'legacy-md5-key',
            'merchant_private_key' => (string) $privatePem,
            'platform_public_key' => $publicPem,
            'api_endpoint' => 'https://pay.example.test',
        ]);
        $md5Notify = ['pid' => '10001', 'out_trade_no' => 'ORD-1', 'money' => '10.00', 'trade_status' => 'TRADE_SUCCESS', 'sign_type' => 'MD5'];
        $md5Notify['sign'] = md5('money=10.00&out_trade_no=ORD-1&pid=10001&trade_status=TRADE_SUCCESSlegacy-md5-key');
        $this->assertFalse($gorixV2->verifyNotify($md5Notify), 'GorixPay V2 模式必须拒绝 MD5 降级回调');

        // 11. RainbowClient：拒绝明文 HTTP 与内网 SSRF
        $rainbow = new class extends RainbowClient
        {
            public array $overrideConfig = [];

            public function config(): array
            {
                return $this->overrideConfig;
            }
        };
        $rainbow->overrideConfig = [
            'enabled' => true,
            'appid' => '1001',
            'appkey' => 'secret-appkey',
            'api_base' => 'http://social.example.test',
            'channels' => ['qq'],
        ];
        try {
            $rainbow->credentials();
            $this->fail('RainbowClient 必须拒绝明文 HTTP 接口地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        $rainbow->overrideConfig['api_base'] = 'https://127.0.0.1';
        try {
            $rainbow->authorizeUrl('qq', 'https://console.example.test/client/login', 'state-1');
            $this->fail('RainbowClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ BUG-H8

    public function test_bug_h8_mail_delivery_exception_preserved_and_invalid_recipient_does_not_cooldown_smtp(): void
    {
        $this->loadPlugins([['mail', 'multi_smtp_round_robin']]);

        // 1) MultiSmtpRoundRobinService：非法收件人在进入循环前即抛永久失败，不触发账号冷却
        Cache::flush();
        $configRepo = $this->createMock(PluginConfigRepository::class);
        $configRepo->method('resolvedConfigByDomainAndSlug')->willReturn([
            'accounts' => [
                ['host' => 'smtp1.example.test', 'port' => 465, 'username' => 'a@example.com', 'password' => 'p', 'enabled' => true],
            ],
            'cooldown_seconds' => 60,
        ]);
        $transport = $this->createMock(SmtpMailTransport::class);
        $transport->expects($this->never())->method('sendHtml');

        $service = new MultiSmtpRoundRobinService($configRepo, $transport);
        try {
            $service->sendHtml("bad-email\r\nBcc:evil@example.com", 'subj', '<p>hi</p>');
            $this->fail('非法收件人必须抛出永久 MailDeliveryException');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
            $this->assertSame(MailDeliveryClassifier::REASON_INVALID_RECIPIENT, $exception->failureReason);
        }
        $this->assertNull(Cache::get('plugin:mail:multi_smtp_round_robin:cooldown:0'));

        // 2) 循环内 transport 抛出永久 MailDeliveryException 时立即重抛，不冷却健康账号
        $transportPermanent = $this->createMock(SmtpMailTransport::class);
        $transportPermanent->expects($this->once())
            ->method('sendHtml')
            ->willThrowException(MailDeliveryException::permanent('收件人被永久拒收', MailDeliveryClassifier::REASON_INVALID_RECIPIENT));

        $service2 = new MultiSmtpRoundRobinService($configRepo, $transportPermanent);
        try {
            $service2->sendHtml('valid@example.com', 'subj', '<p>hi</p>');
            $this->fail('不可重试异常必须立即重抛');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
        }
        $this->assertNull(Cache::get('plugin:mail:multi_smtp_round_robin:cooldown:0'));

        // 3) PluginRuntimeRegistry::execute() 必须原样重抛 MailDeliveryException 而非包成 BusinessException
        $scanner = app(PluginScanner::class);
        $installer = app(PluginInstaller::class);
        $plugin = $installer->install('mail', 'multi_smtp_round_robin');
        $originalStatus = (int) $plugin->status;
        $plugin->forceFill(['status' => IntegrationPlugin::STATUS_ENABLED])->save();
        Cache::forget('plugin_record_mail_'.md5('multi_smtp_round_robin'));

        $manifest = $scanner->requireManifest('mail', 'multi_smtp_round_robin');
        $this->app->bind($manifest->entryClass, fn (): object => new class
        {
            public function execute(array $request): array
            {
                throw MailDeliveryException::permanent('收件人非法', MailDeliveryClassifier::REASON_INVALID_RECIPIENT);
            }
        });

        try {
            app(PluginRuntimeRegistry::class)->execute('mail', 'multi_smtp_round_robin', 'mail.send_html', []);
            $this->fail('PluginRuntimeRegistry 必须原样透传 MailDeliveryException');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
            $this->assertSame(MailDeliveryClassifier::REASON_INVALID_RECIPIENT, $exception->failureReason);
        } finally {
            $plugin->forceFill(['status' => $originalStatus])->save();
            Cache::forget('plugin_record_mail_'.md5('multi_smtp_round_robin'));
        }
    }

    // ------------------------------------------------------------------ SEC-M12

    public function test_sec_m12_plugin_directory_containment_for_cache_clear_lifecycle_and_hooks(): void
    {
        $tempDir = sys_get_temp_dir().'/turaidc_sec_m12_'.bin2hex(random_bytes(6));
        mkdir($tempDir, 0777, true);

        try {
            // 1) PluginConfigRepository 拒绝越界目录的 config_saved_cache_clear 钩子
            $manifest = new PluginManifest(
                domain: PluginDomain::VERIFICATION,
                slug: 'fake_plugin',
                key: 'fake_plugin',
                name: 'Fake',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: null,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [
                    'config_saved_cache_clear' => [
                        'class' => self::class,
                        'method' => 'externalCacheClearSpy',
                    ],
                ],
            );

            $repo = app(PluginConfigRepository::class);
            $method = new \ReflectionMethod($repo, 'clearConfigSavedRuntimeCaches');
            $method->invoke($repo, $manifest, [], []);
            $this->assertFalse(self::$externalCacheClearHookCalled, '越界目录的 cache clear 类不得被调用');

            // 2) PluginLifecycleRunner 支持 plugin.json 并拒绝目录外 lifecycle 类
            file_put_contents($tempDir.'/plugin.json', (string) json_encode([
                'info' => [
                    'lifecycle' => OutsideLifecycleStub::class,
                ],
            ]));

            $runner = app(PluginLifecycleRunner::class);
            try {
                $runner->resolve($manifest);
                $this->fail('plugin.json 指向插件目录外的 lifecycle 类必须被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('插件目录内', $exception->getMessage());
            }

            // 3) PluginInstaller::assertScheduleDeclarationsValid() 拒绝裸 callable（如全局函数或闭包）
            $installer = app(PluginInstaller::class);
            $scheduleValidator = new \ReflectionMethod($installer, 'assertScheduleDeclarationsValid');

            $hookManifest = new PluginManifest(
                domain: PluginDomain::ADDONS,
                slug: 'fake_hook_plugin',
                key: 'fake_hook_plugin',
                name: 'Fake Hook',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: null,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [
                    'schedule_hooks' => [
                        'hourly' => [
                            static fn (): null => null,
                        ],
                    ],
                ],
            );

            try {
                $scheduleValidator->invoke($installer, $hookManifest);
                $this->fail('schedule_hooks 中的裸闭包/callable 必须被拒绝');
            } catch (BusinessException $exception) {
                $this->assertSame(42200, $exception->getErrorCode());
            }
        } finally {
            @unlink($tempDir.'/plugin.json');
            @rmdir($tempDir);
        }
    }

    // ------------------------------------------------------------------ SEC-M13

    public function test_sec_m13_zjmf_bridge_enforces_write_enabled_and_throttles_api_login(): void
    {
        config([
            'zjmf_bridge.enabled' => true,
            'zjmf_bridge.write_enabled' => false,
            'zjmf_bridge.secret' => 'zjmf-test-secret',
            'zjmf_bridge.token_ttl' => 7200,
        ]);
        $this->installZjmfBridgeAddon();

        // 1) POST /zjmf_api_login 路由必须挂载 throttle:30,1 中间件
        Route::getRoutes()->refreshNameLookups();
        $apiLoginRoute = Route::getRoutes()->getByName('zjmf.v1.auth.api_login');
        $this->assertNotNull($apiLoginRoute);
        $this->assertContains('throttle:30,1', $apiLoginRoute->gatherMiddleware());

        // 2) write_enabled=false 时，签发的 clientScopes 不含任何 *.write scope
        $bridge = app(ZjmfBridge::class);
        $scopesMethod = new \ReflectionMethod($bridge, 'clientScopes');
        $readOnlyScopes = $scopesMethod->invoke($bridge);
        foreach (['finance.write', 'payment.write', 'service.write', 'ticket.write'] as $writeScope) {
            $this->assertNotContains($writeScope, $readOnlyScopes);
        }

        // 3) write_enabled=false 时，即使持有写 scope 令牌调用写接口也必须被拒绝（403）
        $user = User::query()->forceCreate([
            'api_access_status' => 'approved',
            'api_access_version' => 1,
            'email' => 'zjmf-ro-'.bin2hex(random_bytes(4)).'@example.com',
            'phone' => '136'.random_int(10000000, 99999999),
            'password' => 'Secret123!',
            'nickname' => 'ZJMF RO',
            'status' => 1,
        ]);

        try {
            $jwt = app(ZjmfTokenService::class)->issue([
                'sub' => 'client:'.(int) $user->id,
                'uid' => (int) $user->id,
                'api_version' => 1,
                'credential_kind' => 'password',
                'credential' => hash('sha256', (string) $user->password),
                'scope' => ['finance.write', 'payment.write', 'ticket.write'],
            ], 3600);

            $this->withHeaders(['Authorization' => 'JWT '.$jwt])
                ->postJson('/zjmf/v1/tickets', ['subject' => 'test', 'content' => 'body'])
                ->assertStatus(403)
                ->assertJsonPath('status', 403);
        } finally {
            $user->delete();
        }
    }

    // ------------------------------------------------------------------ SEC-M16

    public function test_sec_m16_corptcha_ignores_client_supplied_purpose(): void
    {
        $this->loadPlugins([['captcha', 'corptcha']]);

        Http::fake([
            'https://corptcha.example.test/v1/verify' => Http::response(['success' => true], 200),
        ]);

        $service = new CorptchaCaptchaService;
        $result = $service->execute([
            'action' => 'captcha.verify',
            'payload' => [
                'token' => 'tok-123',
                'purpose' => 'attacker_forged_purpose',
            ],
            'config' => [
                'site_key' => 'site-key',
                'secret' => 'site-secret',
                'api_base_url' => 'https://corptcha.example.test',
                'purpose' => 'register',
            ],
        ]);

        $this->assertTrue($result['success']);
        Http::assertSent(static fn ($request): bool => $request['purpose'] === 'register');
    }

    public function test_native_deploy_configs_enforce_security_headers_upload_isolation_and_env_escaping(): void
    {
        $frontendCsp = (string) file_get_contents(base_path('../deploy/nginx/frontend-csp.conf'));
        $this->assertSame(3, substr_count($frontendCsp, 'add_header Content-Security-Policy'));
        $this->assertSame(3, substr_count($frontendCsp, 'add_header X-Frame-Options "SAMEORIGIN" always;'));
        $this->assertSame(3, substr_count($frontendCsp, 'add_header X-Content-Type-Options "nosniff" always;'));

        $backendNginx = (string) file_get_contents(base_path('../deploy/nginx/backend-api.conf.example'));
        $this->assertStringContainsString('location ^~ /media/', $backendNginx);
        $this->assertStringContainsString('location ^~ /uploads/', $backendNginx);
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'location ~ /\. { deny all; }'));
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }'));
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'try_files $uri =404;'));
        $this->assertGreaterThanOrEqual(3, substr_count($backendNginx, 'add_header X-Content-Type-Options "nosniff" always;'));
        $this->assertGreaterThanOrEqual(3, substr_count($backendNginx, 'add_header X-Frame-Options "SAMEORIGIN" always;'));
        $this->assertGreaterThanOrEqual(3, substr_count($backendNginx, 'add_header Referrer-Policy "strict-origin-when-cross-origin" always;'));
        $this->assertStringContainsString('fastcgi_param HTTP_PROXY       "";', $backendNginx);
        $this->assertStringContainsString('location ~ /\.(?!well-known).* {', $backendNginx);

        $edgeNginx = (string) file_get_contents(base_path('../deploy/security/nginx-turaidc-edge.conf.example'));
        $this->assertStringContainsString('set_real_ip_from', $edgeNginx);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-For   $remote_addr;', $edgeNginx);
        $this->assertStringNotContainsString('$proxy_add_x_forwarded_for', $edgeNginx);
        $this->assertStringContainsString('proxy_set_header CF-Connecting-IP  "";', $edgeNginx);
        $this->assertStringContainsString('if ($http_proxy != "") { return 400; }', $edgeNginx);

        $installService = (string) file_get_contents(app_path('Services/Install/InstallService.php'));
        $this->assertStringContainsString('formatEnvValue(', $installService);
        $this->assertStringContainsString('/\A[a-zA-Z0-9_]+\z/', $installService);

        $backupScript = (string) file_get_contents(base_path('scripts/backup_mysql.sh'));
        $this->assertStringContainsString('umask 077', $backupScript);
        $this->assertStringContainsString('--defaults-extra-file=$DEFAULTS_FILE', $backupScript);
        $this->assertStringContainsString('chmod 600 "$DEFAULTS_FILE"', $backupScript);
        $this->assertStringContainsString('chmod 600 "$TMP_BACKUP_FILE"', $backupScript);
        $this->assertStringContainsString('trap cleanup EXIT INT TERM', $backupScript);
        $this->assertStringContainsString('rm -f "$DEFAULTS_FILE"', $backupScript);
        $this->assertStringContainsString('rm -f "$TMP_BACKUP_FILE"', $backupScript);
        $this->assertStringContainsString('gzip -t "$TMP_BACKUP_FILE"', $backupScript);
        $this->assertStringContainsString('Dotenv\\Dotenv::parse', $backupScript);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $plugins
     */
    private function loadPlugins(array $plugins): void
    {
        $scanner = app(PluginScanner::class);
        $loader = app(PluginFileLoader::class);
        foreach ($plugins as [$domain, $slug]) {
            $loader->ensureLoaded($scanner->requireManifest($domain, $slug));
        }
    }
}

final class OutsideLifecycleStub implements PluginLifecycleInterface
{
    public function install(array $context = []): void {}

    public function enable(array $context = []): void {}

    public function disable(array $context = []): void {}

    public function uninstall(array $context = []): void {}

    public function upgrade(string $fromVersion, string $toVersion, array $context = []): void {}
}
