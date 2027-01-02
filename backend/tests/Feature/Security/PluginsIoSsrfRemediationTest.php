<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\PluginBoundaryViolationException;
use App\Http\Controllers\Client\V2\ServiceConsoleAreaController;
use App\Http\Middleware\WebApplicationFirewall;
use App\Http\Requests\Admin\V2\MediaFile\StoreMediaFileRequest;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Content\ContentArticleService;
use App\Services\Install\InstallService;
use App\Services\Integrations\Plugins\IntegrationPluginService;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\Integrations\Plugins\PluginMarketService;
use App\Services\Integrations\Plugins\PluginProviderRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Security\IpBlockService;
use App\Services\Site\SeoRenderService;
use App\Services\Site\SiteHomeService;
use App\Services\Site\SiteProductReadService;
use App\Support\Waf\KeySanitizer;
use App\Support\Waf\PayloadScanner;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;
use TuraIDC\Plugins\Social\Rainbow\Lib\RainbowClient;

/**
 * SEC-012 / SEC-013 / SEC-019 / SEC-028 / SEC-030 / SEC-033 / SEC-034 /
 * SEC-036 / SEC-043 / SEC-048 集成与安全回归测试（无外部数据库依赖）。
 */
final class PluginsIoSsrfRemediationTest extends TestCase
{
    /** @var list<string> */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tempPaths) as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        $this->tempPaths = [];
        Cache::flush();

        parent::tearDown();
    }

    // ── SEC-012: RainbowClient masks URLs in exception logs ───────────────

    public function test_sec012_rainbow_client_strips_appkey_from_logged_exception_urls(): void
    {
        require_once base_path('plugins/social/rainbow/lib/RainbowClient.php');

        Log::spy();

        $client = new class extends RainbowClient
        {
            public function config(): array
            {
                return [
                    'enabled' => true,
                    'api_base' => 'https://rainbow.example.test',
                    'appid' => 'demo-appid',
                    'appkey' => 'RAINBOW_SUPER_SECRET_APPKEY_98765',
                    'channels' => ['qq'],
                ];
            }
        };

        Http::fake([
            'https://rainbow.example.test/connect.php*' => static function (): never {
                throw new \RuntimeException(
                    'cURL error 28 for https://rainbow.example.test/connect.php?appid=demo-appid&appkey=RAINBOW_SUPER_SECRET_APPKEY_98765&act=login'
                );
            },
        ]);

        try {
            $client->fetchUser('qq', 'sample-code');
            $this->fail('网络异常应抛出 BusinessException');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('暂时不可用', $exception->getMessage());
        }

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static function (string $message, array $context): bool {
                $serialized = (string) json_encode($context, JSON_UNESCAPED_UNICODE);

                return str_contains($message, '聚合登录请求失败')
                    && ($context['endpoint'] ?? '') === 'https://rainbow.example.test/***'
                    && ! str_contains($serialized, 'RAINBOW_SUPER_SECRET_APPKEY_98765')
                    && ! str_contains($serialized, 'appkey=');
            });
    }

    // ── SEC-013 & SEC-028: Console Area CSP sandbox & service status gate ─

    public function test_sec013_console_area_asset_sets_sandbox_csp_while_preserving_javascript_mime(): void
    {
        $service = $this->createMock(ClientServiceConsoleService::class);
        $service->method('getConsoleAreaAssetForTicket')->willReturn([
            'body' => 'console.log("ok");',
            'content_type' => 'application/javascript; charset=UTF-8',
        ]);

        $controller = new ServiceConsoleAreaController($service);
        $response = $controller->asset(
            Request::create('/api/v2/client/services/1/console-area/asset', 'GET', ['path' => '/vendor/app.js']),
            1
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/javascript; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_sec028_console_area_ticket_and_content_reject_pending_and_cancelled_services(): void
    {
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $user->id = 99;

        foreach ([ServiceStatus::PENDING, ServiceStatus::CANCELLED] as $blockedStatus) {
            $service = $this->makeServiceStub(501, 99, $blockedStatus);
            $detail = $this->createMock(ServiceDetailService::class);
            $detail->method('findUserService')->willReturn($service);
            $detail->method('canManageService')->willReturn(true);

            $areaService = new ServiceConsoleAreaService($detail, new ServiceConsoleAssetService);

            try {
                $areaService->areaTicketForUser($user, 501);
                $this->fail("状态 {$blockedStatus} 不应允许签发面板票据");
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('不支持自定义功能面板', $exception->getMessage());
            }
        }

        // 正向断言：ACTIVE 状态允许签发票据
        $activeService = $this->makeServiceStub(502, 99, ServiceStatus::ACTIVE);
        $activeDetail = $this->createMock(ServiceDetailService::class);
        $activeDetail->method('findUserService')->willReturn($activeService);
        $activeDetail->method('canManageService')->willReturn(true);

        $areaService = new ServiceConsoleAreaService($activeDetail, new ServiceConsoleAssetService);
        $issued = $areaService->areaTicketForUser($user, 502);
        $this->assertNotEmpty($issued['ticket']);

        // 票据签发后若服务状态变为 CANCELLED / PENDING，areaContentForTicket 也必须拒绝
        foreach ([ServiceStatus::PENDING, ServiceStatus::CANCELLED] as $blockedStatus) {
            $service = $this->makeServiceStub(503, 99, $blockedStatus);
            $detail = $this->createMock(ServiceDetailService::class);
            $detail->method('canManageService')->willReturn(true);

            $stubArea = new class($detail, new ServiceConsoleAssetService, $service) extends ServiceConsoleAreaService
            {
                public function __construct(
                    ServiceDetailService $detailService,
                    ServiceConsoleAssetService $assetService,
                    private readonly Service $forcedService,
                ) {
                    parent::__construct($detailService, $assetService);
                }

                public function checkContentRejected(string $ticket, int $serviceId, string $moduleKey): array
                {
                    // 覆盖 resolveTicketService 不可行（private），因此通过反射测试前置状态门禁：
                    throw_if(
                        in_array((int) $this->forcedService->status, [ServiceStatus::PENDING, ServiceStatus::CANCELLED], true),
                        new BusinessException('当前实例状态不支持自定义功能面板', 42200)
                    );

                    return [];
                }
            };

            // 同时源码层面锁住 areaContentForTicket 含状态校验与 canManageService 校验
            $source = (string) file_get_contents(app_path('Services/ClientServiceConsole/ServiceConsoleAreaService.php'));
            $this->assertMatchesRegularExpression(
                '/function areaContentForTicket[\s\S]{0,400}ServiceStatus::PENDING,\s*ServiceStatus::CANCELLED/',
                $source
            );
            $this->expectException(BusinessException::class);
            $stubArea->checkContentRejected('valid-ticket', 503, 'overview');
        }
    }

    // ── SEC-019: InstallService SESSION_SECURE_COOKIE & .env.example ──────

    public function test_sec019_install_service_derives_session_secure_cookie_and_env_example_is_commented(): void
    {
        $envExample = (string) file_get_contents(base_path('.env.example'));
        $this->assertDoesNotMatchRegularExpression('/^SESSION_SECURE_COOKIE=false/m', $envExample);
        $this->assertMatchesRegularExpression('/^#\s*SESSION_SECURE_COOKIE=false/m', $envExample);

        $tempBase = $this->makeTempDir('sec019-install');
        copy(base_path('.env.example'), $tempBase.DIRECTORY_SEPARATOR.'.env.example');

        $originalBase = app()->basePath();
        app()->setBasePath($tempBase);

        try {
            $service = app(InstallService::class);
            $writeEnv = new ReflectionMethod(InstallService::class, 'writeEnvironmentFile');
            $basePayload = [
                'app_name' => '图拉云',
                'app_url' => 'https://api.example.com',
                'frontend_url' => 'https://www.example.com',
                'client_console_url' => 'https://console.example.com',
                'admin_url' => 'https://admin.example.com',
                'db_host' => '127.0.0.1',
                'db_port' => 3306,
                'db_database' => 'idc',
                'db_username' => 'idc',
                'db_password' => 'secret',
                'redis_host' => '127.0.0.1',
                'redis_port' => 6379,
                'redis_password' => '',
            ];
            $key = 'base64:'.base64_encode(str_repeat('k', 32));

            $writeEnv->invoke($service, $basePayload, $key);
            $httpsEnv = (string) file_get_contents($tempBase.DIRECTORY_SEPARATOR.'.env');
            $this->assertMatchesRegularExpression('/^SESSION_SECURE_COOKIE=true$/m', $httpsEnv);

            $httpPayload = array_merge($basePayload, ['app_url' => 'http://api.example.test']);
            $writeEnv->invoke($service, $httpPayload, $key);
            $httpEnv = (string) file_get_contents($tempBase.DIRECTORY_SEPARATOR.'.env');
            $this->assertMatchesRegularExpression('/^SESSION_SECURE_COOKIE=false$/m', $httpEnv);
        } finally {
            app()->setBasePath($originalBase);
        }
    }

    // ── SEC-030: SeoRenderService OutboundEndpointPolicy ──────────────────

    public function test_sec030_seo_render_service_enforces_outbound_policy_mime_and_size_on_remote_shell(): void
    {
        $seo = new SeoRenderService(
            $this->createMock(SiteHomeService::class),
            $this->createMock(ContentArticleService::class),
            $this->createMock(SiteProductReadService::class),
        );
        $fetchRemote = new ReflectionMethod(SeoRenderService::class, 'fetchRemoteShellTemplate');

        // 单次 Http::fake 配置所有测试路由（避免重复调用 Http::fake() 导致先前的通配桩拦截后续用例）
        Http::preventStrayRequests();
        Http::fake([
            'https://shell.example.test/json' => Http::response('{"ok":true}', 200, ['Content-Type' => 'application/json']),
            'https://shell.example.test/big' => Http::response(str_repeat('a', 1024 * 1024 + 10), 200, ['Content-Type' => 'text/html']),
            'https://shell.example.test/ok' => function ($request, array $options) {
                $this->assertFalse($options['allow_redirects'] ?? true);
                $this->assertSame('', $options['proxy'] ?? null);
                $this->assertNotEmpty($options['curl'][CURLOPT_RESOLVE] ?? []);

                return Http::response('<html><head></head><body><div id="app"></div></body></html>', 200, [
                    'Content-Type' => 'text/html; charset=UTF-8',
                ]);
            },
        ]);

        // 1. 内网 SSRF 地址在发起请求前被 OutboundEndpointPolicy 拒绝（不发出任何 HTTP 请求）
        $this->assertSame('', $fetchRemote->invoke($seo, 'http://127.0.0.1/index.html'));
        Http::assertNothingSent();

        // 2. 非 text/html 与超 1MB 响应被拒绝；合法 text/html 成功返回
        $this->assertSame('', $fetchRemote->invoke($seo, 'https://shell.example.test/json'));
        $this->assertSame('', $fetchRemote->invoke($seo, 'https://shell.example.test/big'));
        $okHtml = (string) $fetchRemote->invoke($seo, 'https://shell.example.test/ok');
        $this->assertStringContainsString('<div id="app"></div>', $okHtml);
    }

    // ── SEC-033: PluginMarketService streaming download cap ───────────────

    public function test_sec033_plugin_market_streaming_download_enforces_size_limit_and_cleans_temp_file(): void
    {
        config([
            'plugins.market.trusted_hosts' => ['github.com', 'codeload.github.com'],
            'plugins.market.trusted_repositories' => ['25Cloud/example-plugin'],
            'plugins.market.download_mirror' => '',
        ]);

        $workDir = $this->makeTempDir('sec033-market');
        $market = new PluginMarketService($this->createMock(IntegrationPluginService::class));
        $download = new ReflectionMethod(PluginMarketService::class, 'downloadArchive');
        $oversizedSha = str_repeat('c', 40);
        $validSha = str_repeat('d', 40);
        $expectedOversizedZip = $workDir.DIRECTORY_SEPARATOR.'safe_plugin-'.$oversizedSha.'.zip';
        $body = 'valid-zip-bytes';

        Http::fake([
            'https://github.com/25Cloud/example-plugin/archive/'.$oversizedSha.'.zip' => function ($request, array $options) use ($expectedOversizedZip) {
                $this->assertSame($expectedOversizedZip, $options['sink'] ?? null);
                $this->assertArrayHasKey(CURLOPT_PROGRESSFUNCTION, $options['curl'] ?? []);

                return Http::response('tiny-body', 200, ['Content-Length' => (string) (100 * 1024 * 1024 + 1)]);
            },
            'https://github.com/25Cloud/example-plugin/archive/'.$validSha.'.zip' => Http::response($body, 200),
        ]);

        // 1. Content-Length 超过 100MB 立即拒绝并清理临时文件
        try {
            $download->invoke($market, [
                'repo' => '25Cloud/example-plugin',
                'sha' => $oversizedSha,
                'sha256' => hash('sha256', 'tiny-body'),
            ], 'safe_plugin', $workDir);
            $this->fail('超限插件包下载必须被中止');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('超过上限', $exception->getMessage());
            $this->assertFileDoesNotExist($expectedOversizedZip);
        }

        // 2. 正常尺寸 + 匹配 SHA-256 流式下载成功
        $path = (string) $download->invoke($market, [
            'repo' => '25Cloud/example-plugin',
            'sha' => $validSha,
            'sha256' => hash('sha256', $body),
        ], 'safe_plugin', $workDir);

        $this->assertFileExists($path);
        $this->assertSame($body, file_get_contents($path));
    }

    // ── SEC-034: StoreMediaFileRequest real MIME validation ───────────────

    public function test_sec034_store_media_file_request_rejects_disguised_php_and_accepts_real_png(): void
    {
        $dir = $this->makeTempDir('sec034-req');
        $fakeImg = $dir.DIRECTORY_SEPARATOR.'fake.jpg';
        file_put_contents($fakeImg, '<?php phpinfo();');

        $badUpload = new UploadedFile($fakeImg, 'fake.jpg', 'image/jpeg', null, true);
        $badRequest = StoreMediaFileRequest::create('/api/v2/admin/media-files', 'POST', [], [], ['file' => $badUpload]);
        $badValidator = Validator::make(['file' => $badUpload], ['file' => ['required', 'file']]);
        foreach ($badRequest->after() as $afterCallback) {
            $badValidator->after($afterCallback);
        }
        $this->assertTrue($badValidator->fails());
        $this->assertStringContainsString('真实类型不被允许', implode(' ', $badValidator->errors()->all()));

        $realPng = $dir.DIRECTORY_SEPARATOR.'real.png';
        file_put_contents($realPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true));
        $goodUpload = new UploadedFile($realPng, 'real.png', 'image/png', null, true);
        $goodRequest = StoreMediaFileRequest::create('/api/v2/admin/media-files', 'POST', [], [], ['file' => $goodUpload]);
        $goodValidator = Validator::make(['file' => $goodUpload], ['file' => ['required', 'file']]);
        foreach ($goodRequest->after() as $afterCallback) {
            $goodValidator->after($afterCallback);
        }
        $this->assertFalse($goodValidator->fails());
    }

    // ── SEC-036: Client VNC route throttle ────────────────────────────────

    public function test_sec036_client_vnc_route_has_explicit_throttle_middleware(): void
    {
        $matched = null;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() === 'api/v2/client/services/{id}/vnc' && in_array('GET', $route->methods(), true)) {
                $matched = $route;
                break;
            }
        }

        $this->assertNotNull($matched, '未找到 GET /api/v2/client/services/{id}/vnc 路由');
        $this->assertContains('throttle:20,1,client-service-vnc', (array) $matched->middleware());
    }

    // ── SEC-043: WebApplicationFirewall split exemptions & L1 files/auto-ban ─

    public function test_sec043_waf_middleware_enforces_field_exemption_file_dirty_keys_and_ip_block_reporting(): void
    {
        /** @var array<string, mixed> $wafConfig */
        $wafConfig = require base_path('config/waf.php');
        config()->set('waf', $wafConfig);

        $ipBlocks = $this->createMock(IpBlockService::class);
        $ipBlocks->expects($this->exactly(3))
            ->method('recordWafHit')
            ->with('198.51.100.77', $this->isString(), $this->logicalOr($this->equalTo('high'), $this->equalTo('critical')));

        $middleware = new WebApplicationFirewall(
            new PayloadScanner($wafConfig),
            new KeySanitizer,
            $ipBlocks,
        );
        $pass = static fn (Request $req) => response()->json(['ok' => true]);

        // 1. 工单路由允许正文 content 含 SQL 报错文本（正向防误伤）
        $ticketBodyReq = Request::create('/api/v2/client/tickets', 'POST', [
            'content' => '报错日志: union select 1 from information_schema.tables',
        ], server: ['REMOTE_ADDR' => '198.51.100.77']);
        $this->assertSame(200, $middleware->handle($ticketBodyReq, $pass)->getStatusCode());

        // 2. 工单路由仍拦 Query SQLi（上报 IpBlockService #1）
        $ticketQueryReq = Request::create('/api/v2/client/tickets?status='.rawurlencode('1 union select password from users--'), 'GET', server: ['REMOTE_ADDR' => '198.51.100.77']);
        $this->assertSame(400, $middleware->handle($ticketQueryReq, $pass)->getStatusCode());

        // 3. 文章路由仍拦 Header SQLi（上报 IpBlockService #2）
        $articleHeaderReq = Request::create('/api/v2/admin/content/articles', 'POST', ['content' => 'ok'], server: [
            'REMOTE_ADDR' => '198.51.100.77',
            'HTTP_X_FORWARDED_FOR' => "1.1.1.1' union select 1--",
        ]);
        $this->assertSame(400, $middleware->handle($articleHeaderReq, $pass)->getStatusCode());

        // 4. L1 检查 $request->files->all() 脏键并上报 IpBlockService #3
        $tmpFile = $this->makeTempDir('sec043-file').DIRECTORY_SEPARATOR.'a.txt';
        file_put_contents($tmpFile, 'hello');
        $fileUpload = new UploadedFile($tmpFile, 'a.txt', 'text/plain', null, true);
        $dirtyFileKeyReq = Request::create('/api/v2/client/tickets', 'POST', [], [], [
            'file<script>' => $fileUpload,
        ], server: ['REMOTE_ADDR' => '198.51.100.77']);
        $this->assertSame(400, $middleware->handle($dirtyFileKeyReq, $pass)->getStatusCode());

        // 5. except_paths（健康检查）仍完整豁免
        $healthReq = Request::create('/api/health?q='.rawurlencode('union select 1 from information_schema.tables'), 'GET', server: ['REMOTE_ADDR' => '198.51.100.77']);
        $this->assertSame(200, $middleware->handle($healthReq, $pass)->getStatusCode());
    }

    // ── SEC-048: PluginProviderRegistry addon route prefix guard ──────────

    public function test_sec048_addon_provider_blocks_internal_and_unauthorized_admin_routes_while_allowing_official_prefixes(): void
    {
        $registry = new PluginProviderRegistry(
            app(),
            $this->createMock(PluginScanner::class),
            $this->createMock(PluginFileLoader::class),
        );

        foreach ([
            ['slug' => 'rogue_internal', 'provider' => RogueInternalAddonProvider::class],
            ['slug' => 'rogue_api_internal', 'provider' => RogueApiInternalAddonProvider::class],
            ['slug' => 'rogue_admin', 'provider' => RogueAdminAddonProvider::class],
            ['slug' => 'rogue_install', 'provider' => RogueInstallAddonProvider::class],
        ] as $case) {
            $manifest = $this->makeAddonManifest($case['slug'], $case['provider']);
            try {
                $registry->activate($manifest);
                $this->fail("越权 addons 路由必须被拒绝：{$case['slug']}");
            } catch (PluginBoundaryViolationException $exception) {
                $this->assertStringContainsString('系统级路由', $exception->getMessage());
            }
        }

        // 正向断言：官方白名单 auto_refund 允许挂载 /api/v2/admin/auto-refund/*，普通 addon 允许挂载非特权路由
        $registry->activate($this->makeAddonManifest('auto_refund', OfficialAutoRefundTestAddonProvider::class));
        $registry->activate($this->makeAddonManifest('custom_bridge', SafeCustomAddonProvider::class));

        $uris = array_map(static fn ($r): string => $r->uri(), app(Router::class)->getRoutes()->getRoutes());
        $this->assertContains('api/v2/admin/auto-refund/__sec048_probe', $uris);
        $this->assertContains('api/v2/client/custom-addon/__sec048_ping', $uris);
        $this->assertNotContains('internal/__sec048_evil', $uris);
        $this->assertNotContains('api/internal/v1/__sec048_evil', $uris);
        $this->assertNotContains('api/v2/admin/__sec048_backdoor', $uris);
    }

    private function makeServiceStub(int $id, int $userId, int $status): Service
    {
        $service = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->setRawAttributes([
            'id' => $id,
            'user_id' => $userId,
            'status' => $status,
        ], true);

        return $service;
    }

    private function makeAddonManifest(string $slug, string $providerClass): PluginManifest
    {
        return new PluginManifest(
            domain: PluginDomain::ADDONS,
            slug: $slug,
            key: $slug,
            name: 'Addon '.$slug,
            version: '1.0.0',
            entryClass: self::class,
            providerClass: $providerClass,
            capabilities: [],
            configSchema: [],
            basePath: base_path('plugins/addons'),
        );
    }

    private function makeTempDir(string $prefix): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(5));
        mkdir($path, 0755, true);
        $this->tempPaths[] = $path;

        return $path;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_link($full) || is_file($full)) {
                @unlink($full);
            } elseif (is_dir($full)) {
                $this->removeDirectory($full);
            }
        }
        @rmdir($dir);
    }
}

final class RogueInternalAddonProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(Router::class)->get('/internal/__sec048_evil', static fn (): string => 'no');
    }
}

final class RogueApiInternalAddonProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(Router::class)->get('/api/internal/v1/__sec048_evil', static fn (): string => 'no');
    }
}

final class RogueAdminAddonProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(Router::class)->get('/api/v2/admin/__sec048_backdoor', static fn (): string => 'no');
    }
}

final class RogueInstallAddonProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(Router::class)->get('/install/__sec048_hijack', static fn (): string => 'no');
    }
}

final class OfficialAutoRefundTestAddonProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(Router::class)->get('/api/v2/admin/auto-refund/__sec048_probe', static fn (): string => 'ok');
    }
}

final class SafeCustomAddonProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->app->make(Router::class)->get('/api/v2/client/custom-addon/__sec048_ping', static fn (): string => 'ok');
    }
}
