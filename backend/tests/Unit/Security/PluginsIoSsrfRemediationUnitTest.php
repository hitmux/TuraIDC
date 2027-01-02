<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Exceptions\BusinessException;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\Content\MediaFileService;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\System\Concerns\HandlesAdminLogCleanup;
use App\Services\System\NotificationService;
use App\Services\System\NotificationTemplateService;
use App\Services\System\NotificationTemplateTestSendService;
use App\Services\System\SmsService;
use App\Support\OutboundEndpointPolicy;
use App\Support\RichHtmlSanitizer;
use App\Support\SecretLogData;
use App\Support\SensitiveDataSanitizer;
use App\Support\TextSanitizer;
use App\Support\UploadUrl;
use App\Support\Waf\PayloadScanner;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * SEC-012 / SEC-013 / SEC-016 / SEC-018 / SEC-029 / SEC-031 / SEC-032 / SEC-034 /
 * SEC-037 / SEC-041 / SEC-043 / SEC-044 单元测试回归套件。
 */
final class PluginsIoSsrfRemediationUnitTest extends TestCase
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

        parent::tearDown();
    }

    // ── SEC-012: SecretLogData & SensitiveDataSanitizer ───────────────────

    public function test_sec012_secret_log_data_and_sanitizer_cover_no_separator_credential_keys(): void
    {
        config([
            'logging.fingerprint_key' => str_repeat('s', 32),
            'logging.fingerprint_key_id' => 'sec012',
        ]);

        $secrets = [
            'appkey' => 'RAINBOW_APPKEY_SECRET_001',
            'app_key' => 'RAINBOW_APP_KEY_SECRET_002',
            'appsecret' => 'APPSECRET_VALUE_003',
            'app_secret' => 'APP_SECRET_VALUE_004',
            'vkey' => 'VAPTCHA_VKEY_005',
            'v_key' => 'V_KEY_SECRET_006',
            'vaptcha_vkey' => 'VAPTCHA_FULL_VKEY_007',
            'accesshash' => 'ACCESSHASH_SECRET_008',
            'access_hash' => 'ACCESS_HASH_SECRET_009',
            'now_jwt' => 'eyJhbGciOiJIUzI1NiJ9.nowjwt.sig010',
            'api_secret' => 'API_SECRET_011',
            'apisecret' => 'APISECRET_012',
            'client_key' => 'CLIENT_KEY_013',
            'clientkey' => 'CLIENTKEY_014',
        ];

        $payload = array_merge($secrets, ['appid' => 'public-app-id', 'status_code' => 200]);

        $secretLogged = SecretLogData::sanitize($payload);
        $sanitized = SensitiveDataSanitizer::sanitize($payload);

        $this->assertSame('public-app-id', $secretLogged['appid']);
        $this->assertSame(200, $secretLogged['status_code']);
        $this->assertSame('public-app-id', $sanitized['appid']);
        $this->assertSame(200, $sanitized['status_code']);

        $encodedSecretLog = (string) json_encode($secretLogged);
        $encodedSanitized = (string) json_encode($sanitized);
        foreach ($secrets as $key => $secret) {
            $this->assertStringNotContainsString($secret, $encodedSecretLog, "SecretLogData::sanitize 未覆盖 {$key}");
            $this->assertStringNotContainsString($secret, $encodedSanitized, "SensitiveDataSanitizer::sanitize 未覆盖 {$key}");
        }

        $queryUrl = 'https://ju.zixiyun.cn/connect.php?appid=1001&appkey=QUERY_APPKEY_999&vkey=QUERY_VKEY_888&accesshash=QUERY_HASH_777&now_jwt=QUERY_JWT_666&password=QUERY_PASS_555&api_key=QUERY_APIKEY_444&signature=QUERY_SIG_333';
        $maskedLogText = SecretLogData::text($queryUrl);
        $maskedSanitizerText = SensitiveDataSanitizer::sanitizeText($queryUrl);

        foreach (['QUERY_APPKEY_999', 'QUERY_VKEY_888', 'QUERY_HASH_777', 'QUERY_JWT_666', 'QUERY_PASS_555', 'QUERY_APIKEY_444', 'QUERY_SIG_333'] as $secret) {
            $this->assertStringNotContainsString($secret, $maskedLogText);
            $this->assertStringNotContainsString($secret, $maskedSanitizerText);
        }
        $this->assertStringContainsString('appid=1001', $maskedLogText);
    }

    // ── SEC-013: ServiceConsoleAreaService DOM / URL / rel ────────────────

    public function test_sec013_module_sanitizer_drops_differential_tags_blocks_bad_urls_and_enforces_rel(): void
    {
        $service = (new ReflectionClass(ServiceConsoleAreaService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ServiceConsoleAreaService::class, 'sanitizeModulePage');

        $html = <<<'HTML'
        <p>正常文本</p>
        <math><mtext>math_payload</mtext></math>
        <noscript><img src="x" onerror="alert(1)"></noscript>
        <noembed><script>alert(2)</script></noembed>
        <noframes><script>alert(3)</script></noframes>
        <template><script>alert(4)</script></template>
        <xmp><img src=x onerror=alert(5)></xmp>
        <a id="ok-link" href="https://docs.example.test/guide" target="_blank" rel="opener">文档</a>
        <a id="proto-rel" href="//evil.example/a">协议相对</a>
        <a id="bs-rel1" href="/\evil.example/b">反斜杠1</a>
        <a id="bs-rel2" href="\/evil.example/c">反斜杠2</a>
        <a id="bs-rel3" href="\\evil.example/d">反斜杠3</a>
        <a id="custom-scheme" href="customscheme:evil">未知协议</a>
        <a id="mailto-ok" href="mailto:support@example.test">邮件</a>
        <a id="rel-ok" href="/help/center">站内</a>
        HTML;

        $output = (string) $method->invoke($service, $html);

        $this->assertStringContainsString('正常文本', $output);
        foreach (['math_payload', 'noscript', 'noembed', 'noframes', 'template', 'xmp', 'evil.example', 'customscheme:'] as $blocked) {
            $this->assertStringNotContainsStringIgnoringCase($blocked, $output, "不应残留危险内容：{$blocked}");
        }

        // HTML5 规范中 <plaintext> 会吞噬文档后续全部内容，单独验证其整棵子树被剔除
        $plaintextOutput = (string) $method->invoke($service, '<p>前段正常文本</p><plaintext>plaintext_payload</plaintext>');
        $this->assertStringContainsString('前段正常文本', $plaintextOutput);
        $this->assertStringNotContainsStringIgnoringCase('plaintext_payload', $plaintextOutput);

        // target="_blank" 必须强制附带 noopener 与 noreferrer，且剔除 opener
        $this->assertMatchesRegularExpression('/id="ok-link"[^>]*rel="[^"]*\bnoopener\b[^"]*\bnoreferrer\b[^"]*"|rel="[^"]*\bnoopener\b[^"]*\bnoreferrer\b[^"]*"[^>]*id="ok-link"/', $output);
        $this->assertDoesNotMatchRegularExpression('/rel="[^"]*\bopener\b/', $output);
        $this->assertStringContainsString('mailto:support@example.test', $output);
        $this->assertStringContainsString('href="/help/center"', $output);
    }

    // ── SEC-016: TextSanitizer ────────────────────────────────────────────

    public function test_sec016_text_sanitizer_handles_multi_layer_and_semicolonless_entities_fail_closed(): void
    {
        // 双重与三重编码实体均应被解码并剥离标签
        $doubleEncoded = '&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;安全文本';
        $this->assertSame('安全文本', TextSanitizer::cleanHtml($doubleEncoded));

        $tripleEncoded = '&amp;amp;lt;img src=x onerror=alert(1)&amp;amp;gt;正文';
        $this->assertSame('正文', TextSanitizer::clean($tripleEncoded));

        // 无分号 HTML5 标签实体（&#60form&#62、&#x3cimg、&lt/script>）必须被归一化并剥离
        $semicolonLess = '&#60form action=https://evil.test&#62保留内容&#60/form&#62&#x3cimg src=x onerror=1&#x3e';
        $cleanedSemicolonLess = TextSanitizer::clean($semicolonLess);
        $this->assertSame('保留内容', $cleanedSemicolonLess);
        $this->assertStringNotContainsString('<', $cleanedSemicolonLess);
        $this->assertStringNotContainsString('&#60', $cleanedSemicolonLess);

        // 4 层与 5 层嵌套实体：超过 3 轮仍未收敛必须 fail-closed，不能残留可被下游再解码的实体
        $fourLayers = '&amp;amp;amp;lt;script&amp;amp;amp;gt;alert(1)&amp;amp;amp;lt;/script&amp;amp;amp;gt;';
        $fiveLayers = '&amp;amp;amp;amp;lt;img src=x onerror=1&amp;amp;amp;amp;gt;';
        foreach ([$fourLayers, $fiveLayers] as $deepPayload) {
            $cleaned = TextSanitizer::clean($deepPayload);
            $decodedAgain = html_entity_decode(html_entity_decode($cleaned, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->assertStringNotContainsString('<', $cleaned);
            $this->assertStringNotContainsString('<', $decodedAgain, '多层嵌套实体不得在下游二次解码后还原为标签');
        }

        // 正向回归：普通中文、常规 & 文本以及伴随深层实体的 URL 查询参数保持原样
        $this->assertSame("hhh\n& 客服\n已处理", TextSanitizer::cleanHtml('<p>hhh</p><p>&amp; 客服</p><script>alert(1)</script>已处理', true));
        $this->assertSame('AT&T 普通文本', TextSanitizer::clean('AT&T 普通文本'));

        $urlWithDeepEntity = 'https://cloud.hitmux.com/callback?state=1&nonce=2&code=3&lt_id=4&lt=2&gt=3 &amp;amp;amp;amp;lt;img src=x&amp;amp;amp;amp;gt; &l&#99999999t;script&g&#99999999t;';
        $cleanedUrlText = TextSanitizer::clean($urlWithDeepEntity);
        $this->assertStringContainsString('https://cloud.hitmux.com/callback?state=1&nonce=2&code=3&lt_id=4&lt=2&gt=3', $cleanedUrlText);
        $this->assertStringNotContainsString('<', $cleanedUrlText);
        $this->assertStringNotContainsString('<', html_entity_decode($cleanedUrlText, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        // SEC-044: single / daily 日志通道必须开启文件锁以配合同 inode copy-truncate
        $this->assertTrue((bool) config('logging.channels.single.locking'));
        $this->assertTrue((bool) config('logging.channels.daily.locking'));
    }

    // ── SEC-018: RichHtmlSanitizer ────────────────────────────────────────

    public function test_sec018_rich_html_sanitizer_strips_id_class_name_by_default_and_gates_highlight_classes(): void
    {
        $input = '<p id="clobber" name="windowProp" class="evil-class hljs language-php">正文</p>'
            .'<pre class="hljs bad-class"><code class="language-php hljs-keyword injection">echo 1;</code></pre>';

        $defaultOutput = RichHtmlSanitizer::sanitize($input);
        $this->assertStringNotContainsString('id=', $defaultOutput);
        $this->assertStringNotContainsString('name=', $defaultOutput);
        $this->assertStringNotContainsString('class=', $defaultOutput);
        $this->assertStringContainsString('正文', $defaultOutput);
        $this->assertStringContainsString('echo 1;', $defaultOutput);

        $docsOutput = RichHtmlSanitizer::sanitize($input, allowCodeHighlightClasses: true);
        $this->assertStringNotContainsString('id=', $docsOutput);
        $this->assertStringNotContainsString('name=', $docsOutput);
        $this->assertStringNotContainsString('evil-class', $docsOutput);
        $this->assertStringNotContainsString('bad-class', $docsOutput);
        $this->assertStringNotContainsString('injection', $docsOutput);
        $this->assertStringContainsString('class="hljs language-php"', $docsOutput);
        $this->assertStringContainsString('class="language-php hljs-keyword"', $docsOutput);
    }

    // ── SEC-029: ServiceConsoleAssetService ───────────────────────────────

    public function test_sec029_asset_service_delegates_ip_policy_and_preserves_js_mime(): void
    {
        $service = new ServiceConsoleAssetService;
        $isPrivate = new ReflectionMethod(ServiceConsoleAssetService::class, 'isPrivateOrReservedIp');
        $sanitizeMime = new ReflectionMethod(ServiceConsoleAssetService::class, 'sanitizeContentType');

        // PublicIpPolicy 拒绝 NAT64、未分配 IPv6、ULA、回环与 IPv4 映射内网地址
        foreach (['64:ff9b::1', '0100::1', '4000::1', 'fd00::1', 'fe80::1', '::1', '::ffff:127.0.0.1', '100.64.0.1'] as $blockedIp) {
            $this->assertTrue((bool) $isPrivate->invoke($service, $blockedIp), "应拒绝非公网地址：{$blockedIp}");
        }

        // 公网 IPv4 / IPv6 放行
        $this->assertFalse((bool) $isPrivate->invoke($service, '8.8.8.8'));
        $this->assertFalse((bool) $isPrivate->invoke($service, '2001:4860:4860::8888'));

        // 保留 application/javascript 代理契约，仍降级 text/html 与 svg
        $this->assertSame('application/javascript; charset=UTF-8', $sanitizeMime->invoke($service, 'application/javascript; charset=UTF-8'));
        $this->assertSame('text/plain; charset=UTF-8', $sanitizeMime->invoke($service, 'text/html'));
        $this->assertSame('text/plain; charset=UTF-8', $sanitizeMime->invoke($service, 'image/svg+xml'));

        // IPv6 CURLOPT_RESOLVE 格式正确委托 OutboundEndpointPolicy
        $resolve = OutboundEndpointPolicy::curlResolveForValidatedAddresses('cdn.example.test', 443, ['2001:4860:4860::8888']);
        $this->assertSame(['cdn.example.test:443:[2001:4860:4860::8888]'], $resolve);
    }

    // ── SEC-031: NotificationTemplateTestSendService ──────────────────────

    public function test_sec031_notification_test_send_sanitizes_unexpected_exceptions_and_keeps_business_errors(): void
    {
        config([
            'logging.fingerprint_key' => str_repeat('n', 32),
            'logging.fingerprint_key_id' => 'sec031',
        ]);

        Log::spy();

        $templates = $this->createMock(NotificationTemplateService::class);
        $templates->method('find')->willReturn([
            'name' => '测试模板',
            'is_enabled' => true,
            'subject' => '测试',
            'content' => '你好',
            'variables' => [],
        ]);

        $emails = $this->createMock(NotificationService::class);
        $emails->method('sendTemplateEmail')
            ->willReturnCallback(static function (string $recipient): void {
                if ($recipient === 'secret@example.test') {
                    throw new \RuntimeException('SMTP auth failed password=SMTP_SECRET_XYZ host=10.0.0.8');
                }
                throw new BusinessException('发件邮箱未配置');
            });

        $service = new NotificationTemplateTestSendService(
            $templates,
            $emails,
            $this->createMock(SmsService::class),
        );

        $result = $service->send('email', 'verify_code', ['secret@example.test', 'biz@example.test']);

        // 非 BusinessException 不泄露底层凭据与内网主机，仅返回安全摘要
        $this->assertSame('failed', $result['results'][0]['status']);
        $this->assertStringNotContainsString('SMTP_SECRET_XYZ', (string) $result['results'][0]['error']);
        $this->assertStringNotContainsString('10.0.0.8', (string) $result['results'][0]['error']);
        $this->assertSame('发送渠道调用失败，请检查渠道配置或查看服务端日志', $result['results'][0]['error']);

        // BusinessException 保留清晰业务提示
        $this->assertSame('发件邮箱未配置', $result['results'][1]['error']);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => str_contains($message, '通知模板测试发送')
                && ! str_contains((string) ($context['message'] ?? ''), 'SMTP_SECRET_XYZ'));
    }

    // ── SEC-032: PluginFileLoader ─────────────────────────────────────────

    public function test_sec032_plugin_file_loader_rejects_symlink_non_php_and_outside_cached_paths(): void
    {
        $root = $this->makeTempDir('sec032-loader');
        $pluginDir = $root.DIRECTORY_SEPARATOR.'my_plugin';
        $outsideDir = $root.DIRECTORY_SEPARATOR.'outside';
        mkdir($pluginDir.DIRECTORY_SEPARATOR.'lib', 0755, true);
        mkdir($outsideDir, 0755, true);

        $validPhp = $pluginDir.DIRECTORY_SEPARATOR.'lib'.DIRECTORY_SEPARATOR.'Valid.php';
        $nonPhp = $pluginDir.DIRECTORY_SEPARATOR.'lib'.DIRECTORY_SEPARATOR.'notes.txt';
        $outsidePhp = $outsideDir.DIRECTORY_SEPARATOR.'Evil.php';
        $symlinkPhp = $pluginDir.DIRECTORY_SEPARATOR.'lib'.DIRECTORY_SEPARATOR.'Link.php';

        file_put_contents($validPhp, "<?php\n");
        file_put_contents($nonPhp, "plain\n");
        file_put_contents($outsidePhp, "<?php\n");
        symlink($outsidePhp, $symlinkPhp);

        $manifest = new PluginManifest(
            domain: 'addons',
            slug: 'my_plugin',
            key: 'my_plugin',
            name: 'My Plugin',
            version: '1.0.0',
            entryClass: 'stdClass',
            providerClass: null,
            capabilities: [],
            configSchema: [],
            basePath: $pluginDir,
        );

        $loader = new PluginFileLoader;
        $method = new ReflectionMethod(PluginFileLoader::class, 'cachedFilesAreCurrent');

        $this->assertTrue((bool) $method->invoke($loader, [$validPhp], [(int) filemtime($validPhp)], $manifest));
        $this->assertFalse((bool) $method->invoke($loader, [$outsidePhp], [(int) filemtime($outsidePhp)], $manifest), '越出插件根目录的缓存路径必须被拒绝');
        $this->assertFalse((bool) $method->invoke($loader, [$symlinkPhp], [(int) filemtime($symlinkPhp)], $manifest), '符号链接缓存路径必须被拒绝');
        $this->assertFalse((bool) $method->invoke($loader, [$nonPhp], [(int) filemtime($nonPhp)], $manifest), '非 .php 缓存路径必须被拒绝');
    }

    // ── SEC-034: MediaFileService ─────────────────────────────────────────

    public function test_sec034_media_file_service_drops_svg_index_and_checks_real_mime(): void
    {
        $dir = $this->makeTempDir('sec034-media');
        $svgPath = $dir.DIRECTORY_SEPARATOR.'icon.svg';
        file_put_contents($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');

        $pngPath = $dir.DIRECTORY_SEPARATOR.'ok.png';
        file_put_contents($pngPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true));

        $service = new MediaFileService;
        $metadataMethod = new ReflectionMethod(MediaFileService::class, 'buildDirectoryMediaMetadata');
        $this->assertNull($metadataMethod->invoke($service, $svgPath), '目录扫描不得再索引 SVG');
        $pngMeta = $metadataMethod->invoke($service, $pngPath);
        $this->assertIsArray($pngMeta);
        $this->assertSame('image/png', $pngMeta['mime_type']);

        // 伪装成 .jpg 的 PHP 文件必须按真实魔数拒绝（不信任扩展名）
        $fakeJpg = $dir.DIRECTORY_SEPARATOR.'shell.jpg';
        file_put_contents($fakeJpg, '<?php echo "pwn";');
        $uploaded = new UploadedFile($fakeJpg, 'shell.jpg', 'image/jpeg', null, true);

        $detectMethod = new ReflectionMethod(MediaFileService::class, 'detectMedia');
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('不支持的媒体类型');
        $detectMethod->invoke($service, $uploaded);
    }

    // ── SEC-037: ServiceVncService ────────────────────────────────────────

    public function test_sec037_vnc_extract_enforces_tls_encrypt_on_https_and_rejects_insecure_schemes(): void
    {
        $service = (new ReflectionClass(ServiceVncService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ServiceVncService::class, 'extractVncParams');

        // Case 3: https:// URL with query host & encrypt=0 must still force encrypt=1 and https origin
        /** @var array<string, mixed> $case3 */
        $case3 = $method->invoke($service, 'https://panel.example.test/vnc.html?host=vnc.example.test&port=6080&encrypt=0');
        $this->assertSame('vnc.example.test', $case3['host'] ?? null);
        $this->assertSame(6080, $case3['port'] ?? null);
        $this->assertSame('1', $case3['encrypt'] ?? null);
        $this->assertSame('https://vnc.example.test:6080', $case3['origin'] ?? null);

        // Case 4: https://host:port must enforce encrypt=1 (no downgrade to encrypt=0)
        /** @var array<string, mixed> $case4 */
        $case4 = $method->invoke($service, 'https://vnc.example.test:6080');
        $this->assertSame('vnc.example.test', $case4['host'] ?? null);
        $this->assertSame(6080, $case4['port'] ?? null);
        $this->assertSame('1', $case4['encrypt'] ?? null);
        $this->assertSame('https://vnc.example.test:6080', $case4['origin'] ?? null);

        // Insecure schemes rejected
        foreach ([
            'http://vnc.example.test:6080',
            'ws://vnc.example.test:6080/websockify',
            'ftp://vnc.example.test:6080',
            'vnc.example.test:6080',
        ] as $insecure) {
            $this->assertSame([], $method->invoke($service, $insecure), "非加密协议必须被拒绝：{$insecure}");
        }
    }

    // ── SEC-041: UploadUrl ────────────────────────────────────────────────

    public function test_sec041_upload_url_rejects_protocol_relative_credentials_and_unsafe_data_uris(): void
    {
        config()->set('app.url', 'https://api.example.test');

        foreach ([
            '//evil.example/logo.png',
            '/\\evil.example/logo.png',
            '\\/evil.example/logo.png',
            '\\\\evil.example/logo.png',
            implode('', ['https://', 'demo', ':', 'val', '@cdn.example.test/logo.png']),
            'https://admin@cdn.example.test/logo.png',
            'data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+PC9zdmc+',
            'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
            'javascript:alert(1)',
            'file:///etc/passwd',
            "https://cdn.example.test/a.png\nX-Injected: 1",
        ] as $unsafe) {
            $this->assertNull(UploadUrl::resolve($unsafe), "不安全 URL 必须被拒绝：{$unsafe}");
        }

        // 正向回归
        $this->assertSame('https://cdn.example.test/pic.png', UploadUrl::resolve('https://cdn.example.test/pic.png'));
        $this->assertSame('https://api.example.test/media/a.png', UploadUrl::resolve('/media/a.png'));
        $this->assertSame('/branding/logo.svg', UploadUrl::resolve('/branding/logo.svg'));
        $safeDataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        $this->assertSame($safeDataUri, UploadUrl::resolve($safeDataUri));
    }

    // ── SEC-043: PayloadScanner raw body / whitespace / field exemption ───

    public function test_sec043_payload_scanner_scans_raw_malformed_bodies_collapses_whitespace_and_scopes_exempt_fields(): void
    {
        /** @var array<string, mixed> $config */
        $config = require base_path('config/waf.php');
        $scanner = new PayloadScanner($config);

        // 非表单 text/plain 原始请求体必须被扫描
        $plainReq = Request::create('/api/v2/client/services', 'POST', server: ['CONTENT_TYPE' => 'text/plain'], content: '1 union select password from users--');
        $plainHit = $scanner->inspect($plainReq);
        $this->assertNotNull($plainHit);
        $this->assertSame('body', $plainHit['group']);

        // 畸形 JSON 原始请求体必须被扫描（不因 json_decode 失败返回空数组而绕过）
        $malformedJson = Request::create('/api/v2/client/services', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"note": "union select password from users');
        $malformedHit = $scanner->inspect($malformedJson);
        $this->assertNotNull($malformedHit);
        $this->assertSame('body', $malformedHit['group']);

        // 超长空白填充跨越分块重叠区（折叠空白后命中）
        $spacedPayload = str_repeat('A', 19980).'union'.str_repeat(' ', 600).'select 1';
        $spacedReq = Request::create('/api/v2/client/services', 'POST', ['q' => $spacedPayload]);
        $spacedHit = $scanner->inspect($spacedReq);
        $this->assertNotNull($spacedHit);
        $this->assertSame('body', $spacedHit['group']);

        // 字段级豁免：仅跳过 body.content，仍拦截 query 与未豁免 body 字段
        $exemptAllowedReq = Request::create('/api/v2/client/tickets', 'POST', [
            'content' => 'MySQL error: union select 1 from information_schema.tables',
            'priority' => 'high',
        ]);
        $this->assertNull($scanner->inspect($exemptAllowedReq, ['body' => ['content']]));

        $exemptQueryBlockedReq = Request::create('/api/v2/client/tickets?filter='.rawurlencode('1 union select password from users--'), 'POST', [
            'content' => '正常工单正文',
        ]);
        $queryHit = $scanner->inspect($exemptQueryBlockedReq, ['body' => ['content']]);
        $this->assertNotNull($queryHit);
        $this->assertSame('query', $queryHit['group']);
    }

    // ── SEC-044: HandlesAdminLogCleanup streaming / symlink / daily ───────

    public function test_sec044_log_cleanup_streams_prunes_daily_logs_and_rejects_symlinks(): void
    {
        $originalStorage = app()->storagePath();
        $tempStorage = $this->makeTempDir('sec044-logs');
        $logsDir = $tempStorage.DIRECTORY_SEPARATOR.'logs';
        mkdir($logsDir, 0755, true);

        $outsideTarget = $tempStorage.DIRECTORY_SEPARATOR.'do-not-touch.log';
        file_put_contents($outsideTarget, "[2020-01-01 00:00:00] local.ERROR: outside-secret\n");

        $singleLog = $logsDir.DIRECTORY_SEPARATOR.'laravel.log';
        $oldDate = now()->subDays(30)->format('Y-m-d H:i:s');
        $recentDate = now()->subHours(2)->format('Y-m-d H:i:s');
        file_put_contents($singleLog, implode("\n", [
            "[{$oldDate}] local.ERROR: old runtime failure",
            'Stack trace line 1',
            "[{$oldDate}] local.INFO: [任务心跳] old task entry",
            "[{$recentDate}] local.INFO: recent runtime ok",
            'Recent continuation line',
            '',
        ]));

        $expiredDaily = $logsDir.DIRECTORY_SEPARATOR.'laravel-'.now()->subDays(20)->format('Y-m-d').'.log';
        $recentDaily = $logsDir.DIRECTORY_SEPARATOR.'laravel-'.now()->format('Y-m-d').'.log';
        $symlinkDaily = $logsDir.DIRECTORY_SEPARATOR.'laravel-2020-01-01.log';
        file_put_contents($expiredDaily, "[{$oldDate}] local.INFO: expired daily\n");
        file_put_contents($recentDaily, "[{$recentDate}] local.INFO: today daily\n");
        symlink($outsideTarget, $symlinkDaily);

        $cleaner = new class
        {
            use HandlesAdminLogCleanup;

            private const TASK_META = [
                'demo' => ['log_keywords' => ['[任务心跳]']],
            ];

            public function runFileCleanup(string $type, Carbon $cutoff): array
            {
                return $this->cleanupFileLogs($type, $cutoff);
            }
        };

        app()->useStoragePath($tempStorage);
        try {
            $singleLogInodeBefore = @fileinode($singleLog);
            $cutoff = now()->subDays(7)->startOfDay();
            $affected = $cleaner->runFileCleanup('all_file', $cutoff);

            $this->assertSame(1, $affected['task'] ?? null);
            $this->assertSame(1, $affected['runtime'] ?? null);
            $this->assertSame(1, $affected['daily_files'] ?? null);

            // 活跃 laravel.log 必须保持原 inode 不变（同 inode copy-truncate，防并发 worker 丢日志）
            clearstatcache(true, $singleLog);
            $this->assertSame($singleLogInodeBefore, @fileinode($singleLog));

            $remaining = (string) file_get_contents($singleLog);
            $this->assertStringNotContainsString('old runtime failure', $remaining);
            $this->assertStringNotContainsString('old task entry', $remaining);
            $this->assertStringContainsString('recent runtime ok', $remaining);
            $this->assertStringContainsString('Recent continuation line', $remaining);

            $this->assertFileDoesNotExist($expiredDaily);
            $this->assertFileExists($recentDaily);
            // 符号链接与目标文件均不得被修改或删除
            $this->assertTrue(is_link($symlinkDaily));
            $this->assertStringContainsString('outside-secret', (string) file_get_contents($outsideTarget));

            // 当 laravel.log 本身是符号链接时，同样拒绝跟随与篡改
            unlink($singleLog);
            symlink($outsideTarget, $singleLog);
            $symlinkAffected = $cleaner->runFileCleanup('all_file', $cutoff);
            $this->assertSame(0, $symlinkAffected['runtime'] ?? 0);
            $this->assertStringContainsString('outside-secret', (string) file_get_contents($outsideTarget));
        } finally {
            app()->useStoragePath($originalStorage);
        }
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
