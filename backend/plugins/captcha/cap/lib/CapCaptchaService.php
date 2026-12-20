<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Captcha\Cap\Lib;

use App\Exceptions\BusinessException;
use App\Support\CacheKey;
use App\Support\OutboundEndpointPolicy;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cap 人机验证（https://trycap.dev，自托管开源 CAPTCHA）。
 *
 * 协议与 reCAPTCHA 同形：
 *  - 前端 widget：<cap-widget data-cap-api-endpoint="{server}/{siteId}/">
 *  - 后端校验：POST {server}/{siteId}/siteverify，JSON body {secret, response}，
 *    响应 {success: true|false}；token 单次有效，必须"先校验后业务"并 fail-closed。
 */
class CapCaptchaService
{
    /** 前端 widget 脚本（生产环境固定版本）。 */
    private const WIDGET_SCRIPT_URL = 'https://cdn.jsdelivr.net/npm/@cap.js/widget@0.1.56';

    /** @cap.js/widget@0.1.56 固定版本的 SHA-384 完整性摘要（base64）。 */
    private const WIDGET_SCRIPT_SHA384 = '3XYrD0wPJOSDE3gyujsOnx3hLyGU764cN7C6sfwVd8aL7UP4xNhPooe35mFK8wFP';

    /** @var list<string> */
    private const ALLOWED_SCRIPT_HOSTS = ['cdn.jsdelivr.net'];

    private const MAX_SCRIPT_REDIRECTS = 3;

    private const SCRIPT_CACHE_TTL_SECONDS = 43200;

    public function __construct(
        private readonly string $expectedScriptSha384 = self::WIDGET_SCRIPT_SHA384,
    ) {}

    public function key(): string
    {
        return 'cap';
    }

    public function label(): string
    {
        return 'Cap 人机验证';
    }

    public function execute(array $request): array
    {
        $action = trim((string) ($request['action'] ?? ''));
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];
        $config = is_array($request['config'] ?? null) ? $request['config'] : [];

        return match ($action) {
            'captcha.config' => $this->configResult($action, $config),
            'captcha.verify' => $this->verify($action, $payload, $config),
            'captcha.script' => $this->script($action, $config),
            default => [
                'success' => false,
                'action' => $action,
                'message' => '不支持的人机验证动作',
                'data' => [],
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function configResult(string $action, array $config): array
    {
        return [
            'success' => true,
            'action' => $action,
            'message' => '',
            'data' => [
                'provider' => 'cap',
                'enabled' => $this->isConfigured($config),
                'captcha_id' => $this->siteId($config),
                'api_endpoint' => $this->apiEndpoint($config),
                // Cap 是内联自绘卡片（shared/components/CapCaptchaCard.vue 挂到页面提供的容器里），
                // 必须显式声明 inline：GeeTestService::getRenderMode() 缺该键时回退为 popup，
                // 而前端登录/注册页的容器是 v-show="renderMode === 'inline'"，
                // 回退成 popup 会让容器 display:none，卡片挂上去也看不见。
                'render_mode' => 'inline',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function verify(string $action, array $payload, array $config): array
    {
        if (! $this->isConfigured($config)) {
            return $this->failure($action, '人机验证插件配置不完整');
        }

        // 前端提交的 token：对象 {token}（本项目各端统一走该形状），兼容 cap-token / captcha 字符串。
        $token = trim((string) ($payload['token'] ?? $payload['cap-token'] ?? ''));
        if ($token === '' && isset($payload['captcha']) && is_string($payload['captcha'])) {
            $token = trim($payload['captcha']);
        }

        if ($token === '') {
            return $this->failure($action, '人机验证参数不完整');
        }

        $endpoint = $this->siteVerifyEndpoint($config);

        try {
            $response = Http::timeout(10)
                ->connectTimeout(10)
                ->withOptions(OutboundEndpointPolicy::httpOptions($endpoint, httpsOnly: true))
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post($endpoint, [
                    'secret' => $this->secretKey($config),
                    'response' => $token,
                ]);

            if (! $response->successful()) {
                Log::warning('[captcha:cap] siteverify request failed', [
                    'status' => $response->status(),
                ]);

                return $this->failure($action, '人机验证服务暂时不可用，请稍后重试', [
                    'error_type' => 'upstream_http_error',
                    'status' => $response->status(),
                ]);
            }

            $data = $response->json();
            if (! is_array($data) || ! in_array($data['success'] ?? null, [true, 1, '1', 'true'], true)) {
                return $this->failure($action, '人机验证未通过，请重试', ['verified' => false]);
            }

            return [
                'success' => true,
                'action' => $action,
                'message' => '',
                'data' => ['verified' => true],
                'raw' => $data,
            ];
        } catch (\Throwable $exception) {
            Log::warning('[captcha:cap] siteverify exception', [
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
                'error_type' => $this->classifyHttpException($exception),
                'endpoint' => $endpoint,
            ]);

            // fail-closed：校验服务异常时拒绝请求，不允许静默放行。
            return $this->failure($action, '人机验证服务暂时不可用，请稍后重试', [
                'error_type' => $this->classifyHttpException($exception),
            ]);
        }
    }

    /**
     * 前端 widget 脚本经后端代理缓存下发（与极验/vaptcha 一致，前端统一走代理地址）。
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function script(string $action, array $config): array
    {
        $cachedScript = Cache::get(CacheKey::capScript());
        if (is_string($cachedScript) && $cachedScript !== '') {
            if ($this->hasExpectedScriptIntegrity($cachedScript)) {
                return $this->scriptResult($action, $cachedScript);
            }

            Log::warning('[captcha:cap] cached script integrity mismatch, purging cache');
            Cache::forget(CacheKey::capScript());
        }

        try {
            $response = $this->fetchTrustedScript(self::WIDGET_SCRIPT_URL);

            if (! $response->successful()) {
                throw new \RuntimeException('Cap 脚本拉取失败，状态码：'.$response->status());
            }

            $scriptContent = (string) $response->body();
            if ($scriptContent === '') {
                throw new \RuntimeException('Cap 脚本内容为空');
            }

            if (! $this->hasExpectedScriptIntegrity($scriptContent)) {
                Log::warning('[captcha:cap] script integrity mismatch', [
                    'expected_sha384' => $this->expectedScriptSha384,
                    'actual_sha384' => base64_encode(hash('sha384', $scriptContent, true)),
                ]);

                throw new \RuntimeException('Cap 脚本完整性校验失败');
            }

            Cache::put(
                CacheKey::capScript(),
                $scriptContent,
                now()->addSeconds(self::SCRIPT_CACHE_TTL_SECONDS)
            );

            return $this->scriptResult($action, $scriptContent);
        } catch (\Throwable $exception) {
            Log::warning('[captcha:cap] script fetch exception', [
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return $this->failure($action, '人机验证脚本暂时不可用，请稍后重试');
        }
    }

    private function hasExpectedScriptIntegrity(string $content): bool
    {
        $expected = trim($this->expectedScriptSha384);
        if ($expected === '') {
            return false;
        }

        return hash_equals($expected, base64_encode(hash('sha384', $content, true)));
    }

    private function fetchTrustedScript(string $url): Response
    {
        $currentUrl = trim($url);

        for ($redirects = 0; ; $redirects++) {
            $this->assertTrustedScriptUrl($currentUrl);
            $response = Http::timeout(10)
                ->connectTimeout(10)
                ->withOptions(OutboundEndpointPolicy::httpOptions($currentUrl, httpsOnly: true))
                ->get($currentUrl);

            if (! $response->redirect()) {
                return $response;
            }

            if ($redirects >= self::MAX_SCRIPT_REDIRECTS) {
                throw new BusinessException('Cap 脚本重定向次数超过限制', 42200);
            }

            $location = trim((string) $response->header('Location'));
            if ($location === '') {
                throw new BusinessException('Cap 脚本重定向缺少 Location', 42200);
            }

            try {
                $currentUrl = (string) UriResolver::resolve(new Uri($currentUrl), new Uri($location));
            } catch (\Throwable) {
                throw new BusinessException('Cap 脚本重定向地址非法', 42200);
            }
        }
    }

    private function assertTrustedScriptUrl(string $url): void
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new BusinessException('Cap 脚本地址格式非法', 42200);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new BusinessException('Cap 脚本地址必须为安全的 HTTPS 地址', 42200);
        }

        if (! in_array($host, self::ALLOWED_SCRIPT_HOSTS, true)) {
            throw new BusinessException("Cap 脚本域名不在白名单内：{$host}", 42200);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function scriptResult(string $action, string $content): array
    {
        return [
            'success' => true,
            'action' => $action,
            'message' => '',
            'data' => ['content' => $content],
        ];
    }

    private function classifyHttpException(\Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'ssl certificate') || str_contains($message, 'certificate verify')
            ? 'tls_certificate_error'
            : (str_contains($message, 'timed out') ? 'timeout' : 'connection_error');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function failure(string $action, string $message, array $data = []): array
    {
        return [
            'success' => false,
            'action' => $action,
            'message' => $message,
            'data' => $data,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function isConfigured(array $config): bool
    {
        return $this->serverAddress($config) !== ''
            && $this->siteId($config) !== ''
            && $this->secretKey($config) !== '';
    }

    /**
     * 前端 widget 使用的 API 端点：{server}/{siteId}/（必须以 / 结尾）。
     *
     * @param  array<string, mixed>  $config
     */
    private function apiEndpoint(array $config): string
    {
        $server = rtrim($this->serverAddress($config), '/');

        return $server === '' || $this->siteId($config) === ''
            ? ''
            : $server.'/'.$this->siteId($config).'/';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function siteVerifyEndpoint(array $config): string
    {
        return $this->apiEndpoint($config).'siteverify';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function serverAddress(array $config): string
    {
        return trim((string) ($config['server_address'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function siteId(array $config): string
    {
        return trim((string) ($config['site_id'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function secretKey(array $config): string
    {
        return trim((string) ($config['secret_key'] ?? ''));
    }
}
