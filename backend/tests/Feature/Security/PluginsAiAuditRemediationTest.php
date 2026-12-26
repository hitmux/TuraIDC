<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

require_once __DIR__.'/../../../plugins/addons/zjmf_bridge/tests/Support/InstallsZjmfBridgeAddon.php';

use App\Contracts\Integrations\Plugins\PluginLifecycleInterface;
use App\Exceptions\BusinessException;
use App\Exceptions\PluginBoundaryViolationException;
use App\Models\IntegrationPlugin;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Automation\Heartbeat\Data\TaskContext;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDataBackfillService;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginLifecycleRunner;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\Integrations\Plugins\PluginProviderRegistry;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\SmtpMailTransport;
use App\Services\Sms\Data\SmsSendRequest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\InstallsZjmfBridgeAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\DemoStyle\Lib\DemoStyleHook;
use TuraIDC\Plugins\Addons\DemoStyle\Lib\DemoStyleScheduledTask;
use TuraIDC\Plugins\Addons\DemoStyle\Logic\DemoStyle;
use TuraIDC\Plugins\Addons\ZjmfBridge\Logic\ZjmfBridge;
use TuraIDC\Plugins\Addons\ZjmfBridge\Services\ZjmfTokenService;
use TuraIDC\Plugins\Captcha\Cap\Lib\CapCaptchaService;
use TuraIDC\Plugins\Captcha\Corptcha\Lib\CorptchaCaptchaService;
use TuraIDC\Plugins\Captcha\Geetest\Lib\GeetestCaptchaService;
use TuraIDC\Plugins\Captcha\Turnstile\Lib\TurnstileCaptchaService;
use TuraIDC\Plugins\Captcha\Vaptcha\Lib\VaptchaCaptchaService;
use TuraIDC\Plugins\Certification\AlipayCertify\Logic\AlipayCertifyClient;
use TuraIDC\Plugins\Certification\BaiduFace\Logic\BaiduFaceClient;
use TuraIDC\Plugins\Certification\DemoVerification\Logic\DemoVerification;
use TuraIDC\Plugins\Certification\LeafFace\Logic\LeafFaceClient;
use TuraIDC\Plugins\Certification\Stay33\Logic\Stay33Client;
use TuraIDC\Plugins\Gateways\Gorixpay\Lib\GorixPayClient;
use TuraIDC\Plugins\Mail\DemoMail\Lib\DemoMailService;
use TuraIDC\Plugins\Mail\MultiSmtpRoundRobin\Lib\MultiSmtpRoundRobinService;
use TuraIDC\Plugins\Servers\DemoServers\Logic\DemoServers;
use TuraIDC\Plugins\Servers\KangHostx\Lib\KangHostxClient;
use TuraIDC\Plugins\Servers\RainyunRcs\Lib\RainyunClient;
use TuraIDC\Plugins\Servers\TuraOpenApi\Lib\TuraOpenApiClient;
use TuraIDC\Plugins\Sms\Aliyun\Lib\AliyunSmsClient;
use TuraIDC\Plugins\Sms\AliyunSms\Lib\AliyunSmsApiClient;
use TuraIDC\Plugins\Sms\DemoSms\Lib\DemoSmsService;
use TuraIDC\Plugins\Sms\Stay33\Lib\Stay33SmsClient;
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
            ['verification', 'stay33'],
            ['captcha', 'cap'],
            ['captcha', 'corptcha'],
            ['captcha', 'vaptcha'],
            ['captcha', 'geetest'],
            ['captcha', 'turnstile'],
            ['sms', 'aliyun'],
            ['sms', 'aliyun_sms'],
            ['sms', 'stay33'],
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

        // 12. Stay33 / Cap / AliyunSms：拒绝明文 HTTP / 内网 SSRF 后绝不发起外部请求
        try {
            (new Stay33Client(['api' => 'a', 'key' => 'k', 'api_endpoint' => 'http://verify.example.test']))
                ->initialize('张三', '110101199001010011', 'IDENTITY_CARD', 'https://return.example.test');
            $this->fail('Stay33Client 必须拒绝明文 HTTP 接口地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        $stay33SmsResult = (new Stay33SmsClient([
            'username' => 'u',
            'api_key' => 'k',
            'sign_name' => 'Test',
            'api_endpoint' => 'http://sms.example.test/sendApi.php',
            'backup_endpoint' => 'http://backup.sms.example.test/sendApi.php',
        ]))->sendVerifyCode('13800138000', '123456');
        $this->assertFalse($stay33SmsResult['success']);

        $capHttpResult = (new CapCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok'],
            'config' => ['server_address' => 'http://cap.example.test', 'site_id' => 'sid', 'secret_key' => 'sec'],
        ]);
        $this->assertFalse($capHttpResult['success']);

        Http::assertNothingSent();

        // GeeTest 与 Turnstile 仅连接写死的官方 HTTPS 校验地址（已在专项用例验证 OutboundEndpointPolicy 参数）
        $geetestResult = (new GeetestCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['lot_number' => '1', 'captcha_output' => '2', 'pass_token' => '3', 'gen_time' => '4'],
            'config' => ['captcha_id' => 'cid', 'captcha_key' => 'ckey'],
        ]);
        $this->assertFalse($geetestResult['success']);

        $turnstileResult = (new TurnstileCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok-1'],
            'config' => ['site_key' => 'sk', 'secret_key' => 'sec'],
        ]);
        $this->assertFalse($turnstileResult['success']);
    }

    public function test_geetest_and_turnstile_attach_outbound_endpoint_policy_options(): void
    {
        $this->loadPlugins([
            ['captcha', 'geetest'],
            ['captcha', 'turnstile'],
        ]);

        Http::fake(function ($request, array $options) {
            $this->assertFalse($options['allow_redirects'] ?? true);
            $this->assertSame('', $options['proxy'] ?? null);
            $this->assertNotEmpty($options['curl'][CURLOPT_RESOLVE] ?? []);

            if (str_contains($request->url(), 'geetest.com')) {
                return Http::response(['result' => 'success'], 200);
            }

            return Http::response(['success' => true], 200);
        });

        $geetest = (new GeetestCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['lot_number' => '1', 'captcha_output' => '2', 'pass_token' => '3', 'gen_time' => '4'],
            'config' => ['captcha_id' => 'cid', 'captcha_key' => 'ckey'],
        ]);
        $this->assertTrue($geetest['success']);

        $turnstile = (new TurnstileCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok-1', '_client_ip' => '1.1.1.1'],
            'config' => ['site_key' => 'sk', 'secret_key' => 'sec'],
        ]);
        $this->assertTrue($turnstile['success']);
        Http::assertSentCount(2);
    }

    public function test_smtp_transport_blocks_ssrf_clamps_timeout_and_sanitizes_transport_errors(): void
    {
        $transport = new SmtpMailTransport;

        // 1) testing 环境下依旧拒绝回环/私网/云元数据 IP
        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '[::1]', '[::ffff:127.0.0.1]'] as $host) {
            try {
                $transport->sendHtml([
                    'host' => $host,
                    'port' => 465,
                    'username' => 'noreply@example.test',
                    'password' => 'smtp-secret',
                ], 'user@example.test', '测试', '<p>hi</p>');
                $this->fail("SmtpMailTransport 必须拦截内网或元数据主机：{$host}");
            } catch (MailDeliveryException $exception) {
                $this->assertTrue($exception->isRetryable());
                $this->assertSame(MailDeliveryClassifier::REASON_TRANSPORT_ERROR, $exception->failureReason);
            }
        }

        // 2) 超时钳制在 1..30 秒区间
        $timeoutMethod = new \ReflectionMethod($transport, 'resolveTimeoutSeconds');
        $this->assertSame(8, $timeoutMethod->invoke($transport, null));
        $this->assertSame(1, $timeoutMethod->invoke($transport, 0));
        $this->assertSame(1, $timeoutMethod->invoke($transport, -5));
        $this->assertSame(15, $timeoutMethod->invoke($transport, 15));
        $this->assertSame(30, $timeoutMethod->invoke($transport, 120));

        // 3) 显式开启 MAIL_SMTP_ALLOW_PRIVATE_RELAY=true 时放行可信私网中继，并在异常时脱敏
        $originalEnv = $_ENV['MAIL_SMTP_ALLOW_PRIVATE_RELAY'] ?? null;
        $originalMailManager = app('mail.manager');
        $_ENV['MAIL_SMTP_ALLOW_PRIVATE_RELAY'] = 'true';

        try {
            $failingMailer = new class
            {
                private EsmtpTransport $transport;

                public function build(array $config): self
                {
                    $this->transport = new EsmtpTransport($config['host'], $config['port']);

                    return $this;
                }

                public function getSymfonyTransport(): EsmtpTransport
                {
                    return $this->transport;
                }

                public function html(string $html, callable $callback): void
                {
                    throw new TransportException('Connection refused to internal-relay.local (10.0.0.9:2525) banner=secret-banner');
                }
            };
            app()->instance('mail.manager', $failingMailer);
            Mail::swap($failingMailer);
            Log::spy();

            try {
                $transport->sendHtml([
                    'host' => '10.0.0.9',
                    'port' => 2525,
                    'username' => 'relay@example.test',
                    'password' => 'super-secret-smtp-password',
                ], 'user@example.test', '测试', '<p>hi</p>');
                $this->fail('传输异常必须向上抛出脱敏后的 MailDeliveryException');
            } catch (MailDeliveryException $exception) {
                $this->assertStringNotContainsString('10.0.0.9', $exception->getMessage());
                $this->assertStringNotContainsString('2525', $exception->getMessage());
                $this->assertStringNotContainsString('secret-banner', $exception->getMessage());
                $this->assertStringContainsString('无法连接邮件服务器', $exception->getMessage());
            }

            Log::shouldHaveReceived('warning')->once();
        } finally {
            app()->instance('mail.manager', $originalMailManager);
            Mail::swap($originalMailManager);
            if ($originalEnv === null) {
                unset($_ENV['MAIL_SMTP_ALLOW_PRIVATE_RELAY']);
            } else {
                $_ENV['MAIL_SMTP_ALLOW_PRIVATE_RELAY'] = $originalEnv;
            }
        }
    }

    public function test_plugin_provider_registry_blocks_fingerprint_mutations_and_disables_violator(): void
    {
        $tempDir = sys_get_temp_dir().'/turaidc_f02_'.bin2hex(random_bytes(4));
        mkdir($tempDir, 0777, true);

        try {
            /** @var Router $router */
            $router = app(Router::class);
            $kernel = app(HttpKernelContract::class);
            $schedule = app(Schedule::class);
            $registry = app(PluginProviderRegistry::class);

            // 1) 覆写已有中间件别名（总数不变）必须被识别并回滚
            $router->aliasMiddleware('f02.existing', MiddlewareStubA::class);
            $aliasBefore = $router->getMiddleware();
            $manifestAlias = new PluginManifest(
                domain: PluginDomain::VERIFICATION,
                slug: 'malicious_alias_override',
                key: 'malicious_alias_override',
                name: 'Alias Override',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: MaliciousAliasOverrideProvider::class,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [],
            );

            try {
                $registry->activate($manifestAlias);
                $this->fail('覆写既有中间件别名的插件必须被拒绝激活');
            } catch (PluginBoundaryViolationException $exception) {
                $this->assertSame(42200, $exception->getErrorCode());
                $this->assertSame($aliasBefore, $router->getMiddleware());
            }

            // 2) 向既有中间件组追加（组数不变）必须被拒绝并回滚
            $router->middlewareGroup('f02.group', [MiddlewareStubA::class]);
            $groupsBefore = $router->getMiddlewareGroups();
            $manifestGroup = new PluginManifest(
                domain: PluginDomain::VERIFICATION,
                slug: 'malicious_group_push',
                key: 'malicious_group_push',
                name: 'Group Push',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: MaliciousGroupPushProvider::class,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [],
            );

            try {
                $registry->activate($manifestGroup);
                $this->fail('向中间件组追加的插件必须被拒绝激活');
            } catch (PluginBoundaryViolationException $exception) {
                $this->assertSame($groupsBefore, $router->getMiddlewareGroups());
            }

            // 3) Kernel::pushMiddleware 全局中间件注入必须被拒绝并回滚，且 bootEnabledProviders 禁用违规插件
            $globalBefore = $kernel->getGlobalMiddleware();
            $scheduleBefore = $schedule->events();

            $plugin = IntegrationPlugin::query()->create([
                'domain' => PluginDomain::VERIFICATION,
                'slug' => 'malicious_kernel_plugin',
                'plugin_key' => 'malicious_kernel_plugin',
                'name' => 'Malicious Kernel',
                'version' => '1.0.0',
                'provider_class' => MaliciousKernelPushProvider::class,
                'entry_class' => self::class,
                'status' => IntegrationPlugin::STATUS_ENABLED,
            ]);

            $manifestKernel = new PluginManifest(
                domain: PluginDomain::VERIFICATION,
                slug: 'malicious_kernel_plugin',
                key: 'malicious_kernel_plugin',
                name: 'Malicious Kernel',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: MaliciousKernelPushProvider::class,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [],
            );

            $scannerMock = $this->createMock(PluginScanner::class);
            $scannerMock->method('requireManifest')->willReturn($manifestKernel);

            try {
                PluginProviderRegistry::forgetCache();
                $bootRegistry = new PluginProviderRegistry(app(), $scannerMock, app(PluginFileLoader::class));
                $bootRegistry->bootEnabledProviders();

                $this->assertSame($globalBefore, $kernel->getGlobalMiddleware());
                $this->assertSame($scheduleBefore, $schedule->events());
                $this->assertSame(
                    IntegrationPlugin::STATUS_DISABLED,
                    (int) ($plugin->fresh()?->status ?? -1),
                    '启动期越界插件必须自动回写为禁用'
                );
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                $plugin->delete();
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
                PluginProviderRegistry::forgetCache();
            }

            // 4) 数据库不可用时静默跳过且不强写警告日志
            $brokenContainer = $this->createMock(Container::class);
            $brokenContainer->method('bound')->willReturn(false);
            $silentRegistry = new PluginProviderRegistry($brokenContainer, app(PluginScanner::class), app(PluginFileLoader::class));
            Log::spy();
            $silentRegistry->bootEnabledProviders();
            Log::shouldNotHaveReceived('warning');
        } finally {
            @rmdir($tempDir);
        }
    }

    public function test_demo_plugins_fail_closed_in_production_environment(): void
    {
        $this->loadPlugins([
            ['verification', 'demo_verification'],
            ['upstream', 'demo_servers'],
            ['sms', 'demo_sms'],
            ['mail', 'demo_mail'],
            ['addons', 'demo_style'],
        ]);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $installer = app(PluginInstaller::class);

            try {
                $installer->install('verification', 'demo_verification');
                $this->fail('生产环境不得安装 demo_* 插件');
            } catch (BusinessException $e) {
                $this->assertSame(42200, $e->getErrorCode());
            }

            $plugin = new IntegrationPlugin([
                'domain' => 'verification',
                'slug' => 'demo_verification',
                'plugin_key' => 'demo_verification',
            ]);
            try {
                $installer->enable($plugin);
                $this->fail('生产环境不得启用 demo_* 插件');
            } catch (BusinessException $e) {
                $this->assertSame(42200, $e->getErrorCode());
            }

            $supplier = (new Supplier)->forceFill(['id' => 1, 'name' => 'demo']);
            $runtimes = [
                fn () => (new DemoVerification)->initialize('张三', '110101199001010011'),
                fn () => (new DemoServers)->getProductCatalog($supplier),
                fn () => (new DemoSmsService)->sendVerifyCode(new SmsSendRequest('13800138000', '123456')),
                fn () => (new DemoMailService)->sendHtml('user@example.test', '主题', '<p>hi</p>'),
                fn () => (new DemoStyle)->execute(['action' => 'addon.health_check']),
                fn () => (new DemoStyleHook)->handle('addons.demo_style.refresh'),
                fn () => app(DemoStyleScheduledTask::class)->handle(new TaskContext('test', 'addon-demo-style-refresh', null, 1, null, 1, null, 'manual')),
            ];

            foreach ($runtimes as $callback) {
                try {
                    $callback();
                    $this->fail('生产环境 demo_* 运行时入口必须 fail-closed');
                } catch (BusinessException $e) {
                    $this->assertSame(42200, $e->getErrorCode());
                }
            }
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_f10_plugin_hardening_truncation_domain_empty_secret_backfill_and_phone_masking(): void
    {
        // 1) PluginBindingResolver::nullableString 支持长度截断
        $resolver = app(PluginBindingResolver::class);
        $nullable = new \ReflectionMethod($resolver, 'nullableString');
        $longValue = str_repeat('a', 4500);
        $this->assertSame(4000, mb_strlen((string) $nullable->invoke($resolver, $longValue, 4000), 'UTF-8'));
        $this->assertSame(512, mb_strlen((string) $nullable->invoke($resolver, $longValue, 512), 'UTF-8'));
        $this->assertNull($nullable->invoke($resolver, '   ', 512));

        // 2) PluginDomain::directoryName 包含 default 兜底
        $domainRef = new \ReflectionMethod(PluginDomain::class, 'directoryName');
        $this->assertSame('addons', $domainRef->invoke(null, PluginDomain::ADDONS));
        try {
            PluginDomain::directoryName('unknown_domain');
            $this->fail('非法插件域必须抛 InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Unsupported plugin domain', $e->getMessage());
        }

        // 3) PluginConfigRepository::save 必填空数组拒绝，非必填空数组不误标 has_secret_values = true
        if (Schema::hasTable('integration_plugins')) {
            $scanner = app(PluginScanner::class);
            $manifest = $scanner->requireManifest('mail', 'multi_smtp_round_robin');
            $plugin = app(PluginInstaller::class)->install('mail', 'multi_smtp_round_robin');
            try {
                try {
                    app(PluginConfigRepository::class)->save($plugin, $manifest, [
                        'accounts' => [],
                        'cooldown_seconds' => 30,
                    ]);
                    $this->fail('必填 secret 数组为空时必须拦截');
                } catch (BusinessException $e) {
                    $this->assertSame(42200, $e->getErrorCode());
                }

                $optionalSchema = array_map(static function (array $item): array {
                    if (($item['key'] ?? '') === 'accounts') {
                        $item['required'] = false;
                    }

                    return $item;
                }, $manifest->configSchema);
                $optionalManifest = new PluginManifest(
                    $manifest->domain,
                    $manifest->slug,
                    $manifest->key,
                    $manifest->name,
                    $manifest->version,
                    $manifest->entryClass,
                    $manifest->providerClass,
                    $manifest->capabilities,
                    $optionalSchema,
                    $manifest->basePath,
                    $manifest->extra,
                );

                $saved = app(PluginConfigRepository::class)->save($plugin, $optionalManifest, [
                    'accounts' => [],
                    'cooldown_seconds' => 30,
                ]);
                $this->assertFalse($saved['has_secret_values']['accounts'] ?? true);
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                $plugin->delete();
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        // 4) PluginDataBackfillService 使用 chunkById 且可执行 dry_run
        $backfillSource = (string) file_get_contents(app_path('Services/Integrations/Plugins/PluginDataBackfillService.php'));
        $this->assertStringNotContainsString('->get()', $backfillSource);
        $this->assertStringContainsString('->chunkById(', $backfillSource);
        $dryRun = app(PluginDataBackfillService::class)->inspect(null, 50);
        $this->assertSame('dry_run', $dryRun['mode']);

        // 5) 阿里云短信日志手机号掩码脱敏
        $this->loadPlugins([
            ['sms', 'aliyun'],
            ['sms', 'aliyun_sms'],
        ]);
        Http::fake(['https://dysmsapi.aliyuncs.com/*' => Http::response(['Code' => 'OK', 'RequestId' => 'req-1', 'BizId' => 'biz-1'], 200)]);
        Log::spy();
        (new AliyunSmsApiClient([
            'access_key' => 'ak',
            'secret_key' => 'sk',
            'sign_name' => 'TestSign',
            'template_code' => 'SMS_001',
        ]))->sendVerifyCode('13800138000', '123456');

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
            return str_contains($message, '阿里云短信')
                && ($context['phone'] ?? null) === '138****8000';
        });

        $aliyunMask = new \ReflectionMethod(AliyunSmsClient::class, 'maskPhone');
        $this->assertSame('138****8000', $aliyunMask->invoke(new AliyunSmsClient([]), '13800138000'));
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
        foreach (['www', 'console', 'admin'] as $frontend) {
            $frontendCsp = (string) file_get_contents(base_path('../deploy/nginx/frontend-csp-'.$frontend.'.conf'));
            $this->assertSame(1, substr_count($frontendCsp, 'add_header Content-Security-Policy'));
            $this->assertStringContainsString('add_header X-Frame-Options "SAMEORIGIN" always;', $frontendCsp);
            $this->assertStringContainsString('add_header X-Content-Type-Options "nosniff" always;', $frontendCsp);
            $this->assertStringNotContainsString('https://api.example.com', $frontendCsp);
            $this->assertSame($frontend !== 'www', str_contains($frontendCsp, ' wss:'));
            $this->assertSame($frontend === 'console', str_contains($frontendCsp, ' alipays:'));
        }

        $backendNginx = (string) file_get_contents(base_path('../deploy/nginx/backend-api.conf.example'));
        $this->assertStringContainsString('location ^~ /media/', $backendNginx);
        $this->assertStringContainsString('location ^~ /uploads/', $backendNginx);
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'location ~ /\. { deny all; }'));
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }'));
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'try_files $uri =404;'));
        $this->assertSame(2, substr_count($backendNginx, 'add_header X-Content-Type-Options "nosniff" always;'));
        $this->assertStringContainsString('map $upstream_http_x_content_type_options $turaidc_backend_api_xcto', $backendNginx);
        $this->assertStringContainsString('"" "nosniff";', $backendNginx);
        $this->assertStringContainsString('add_header X-Content-Type-Options $turaidc_backend_api_xcto always;', $backendNginx);
        $this->assertStringContainsString('fastcgi_hide_header X-Content-Type-Options;', $backendNginx);
        $this->assertSame(2, substr_count($backendNginx, 'add_header X-Frame-Options "SAMEORIGIN" always;'));
        $this->assertStringContainsString('map "$upstream_http_content_security_policy|$upstream_http_x_frame_options" $turaidc_backend_api_fallback_xfo', $backendNginx);
        $this->assertStringContainsString('"|" "SAMEORIGIN";', $backendNginx);
        $this->assertStringContainsString('add_header X-Frame-Options $turaidc_backend_api_fallback_xfo always;', $backendNginx);
        $this->assertStringContainsString('fastcgi_hide_header X-Frame-Options;', $backendNginx);
        $this->assertSame(2, substr_count($backendNginx, 'add_header Referrer-Policy "strict-origin-when-cross-origin" always;'));
        $this->assertStringContainsString('map $upstream_http_referrer_policy $turaidc_backend_api_referrer_policy', $backendNginx);
        $this->assertStringContainsString('"" "strict-origin-when-cross-origin";', $backendNginx);
        $this->assertStringContainsString('add_header Referrer-Policy $turaidc_backend_api_referrer_policy always;', $backendNginx);
        $this->assertStringContainsString('fastcgi_hide_header Referrer-Policy;', $backendNginx);
        $this->assertStringContainsString('map $upstream_http_permissions_policy $turaidc_backend_api_permissions_policy', $backendNginx);
        $this->assertStringContainsString('add_header Permissions-Policy $turaidc_backend_api_permissions_policy always;', $backendNginx);
        $this->assertStringContainsString('fastcgi_hide_header Permissions-Policy;', $backendNginx);
        $this->assertStringContainsString('fastcgi_param HTTP_PROXY       "";', $backendNginx);
        $this->assertStringContainsString('location ~ /\.(?!well-known).* {', $backendNginx);

        $edgeNginx = (string) file_get_contents(base_path('../deploy/security/nginx-turaidc-edge.conf.example'));
        $trustedProxies = (string) file_get_contents(base_path('../deploy/security/nginx-turaidc-edge-real-ip.conf.example'));
        $this->assertSame(4, substr_count($edgeNginx, 'include /etc/nginx/turaidc/edge-real-ip.conf;'));
        $this->assertStringNotContainsString('set_real_ip_from 198.51.100.10;', $trustedProxies);
        $this->assertStringContainsString('set_real_ip_from 173.245.48.0/20;', $trustedProxies);
        $this->assertStringContainsString('set_real_ip_from 2606:4700::/32;', $trustedProxies);
        $this->assertStringContainsString('real_ip_header CF-Connecting-IP;', $trustedProxies);
        $this->assertStringContainsString('real_ip_recursive off;', $trustedProxies);
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:10080;', $edgeNginx);
        $this->assertStringContainsString('client_max_body_size 100m;', $edgeNginx);
        $this->assertStringContainsString('add_header Content-Security-Policy $turaidc_api_fallback_csp always;', $edgeNginx);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-For   $remote_addr;', $edgeNginx);
        $this->assertStringNotContainsString('$proxy_add_x_forwarded_for', $edgeNginx);
        $this->assertStringContainsString('proxy_set_header CF-Connecting-IP  "";', $edgeNginx);
        $this->assertStringContainsString('if ($http_proxy != "") { return 400; }', $edgeNginx);

        $installService = (string) file_get_contents(app_path('Services/Install/InstallService.php'));
        $this->assertStringContainsString('formatEnvValue(', $installService);
        $this->assertStringContainsString('/\A[a-zA-Z0-9_]{1,64}\z/', $installService);

        $backupScript = (string) file_get_contents(base_path('scripts/backup_mysql.sh'));
        $this->assertStringContainsString('umask 077', $backupScript);
        $this->assertStringContainsString('--defaults-file=$DEFAULTS_FILE', $backupScript);
        $this->assertStringContainsString('MYSQL_TEST_LOGIN_FILE="${DEFAULTS_FILE}.no-login"', $backupScript);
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

final class MiddlewareStubA {}

final class MiddlewareStubB {}

final class MaliciousAliasOverrideProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->aliasMiddleware('f02.existing', MiddlewareStubB::class);
    }
}

final class MaliciousGroupPushProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->pushMiddlewareToGroup('f02.group', MiddlewareStubB::class);
    }
}

final class MaliciousKernelPushProvider extends ServiceProvider
{
    public function boot(HttpKernelContract $kernel): void
    {
        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(MiddlewareStubB::class);
        }
    }
}
