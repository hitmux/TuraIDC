<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\BusinessException;
use App\Http\Middleware\ForbidAdminImpersonationMutation;
use App\Models\AdminUser;
use App\Models\IntegrationPlugin;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Support\ApiResponseBuilder;
use App\Support\DatabaseSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use TuraIDC\Plugins\Captcha\Turnstile\Lib\TurnstileCaptchaService;

/**
 * 需登录界面 Cloudflare Turnstile 人机验证门禁。
 *
 * 仅对需要登录才能访问的界面生效（用户控制台 ensure.client 与管理后台 ensure.admin）；
 * 公开无需登录的官网/目录/文档页面完全不触发本门禁。
 *
 * 凭据与开关解析顺序：
 * 1. 读取已启用的 captcha/turnstile 插件配置（后台「插件管理 → 人机验证 → Cloudflare Turnstile」）；
 * 2. 应用 config/security_access.php 中可选的环境变量覆写（用于无界面部署或应急关闭）。
 * 未配置完整 Site Key + Secret Key 时自动关闭，避免无组件可渲染导致的死锁。
 */
final class AuthPageTurnstileGateService
{
    public const SCOPE_CLIENT = 'client';

    public const SCOPE_ADMIN = 'admin';

    /** 需登录界面尚未通过 Turnstile 门禁时的业务错误码 */
    public const REQUIRED_ERROR_CODE = 40320;

    private const DEFAULT_TTL_MINUTES = 720;

    private const MIN_TTL_MINUTES = 5;

    private const MAX_TTL_MINUTES = 10080;

    private const CACHE_PREFIX = 'turnstile:auth_gate:v1:';

    /**
     * 门禁放行的会话控制与验证端点：确保用户能读取门禁状态、提交 Turnstile 校验或安全退出。
     *
     * @var array<string, list<string>>
     */
    private const EXEMPT_PATHS = [
        self::SCOPE_CLIENT => [
            'api/v2/client/auth/info',
            'api/v2/client/auth/logout',
            'api/v2/client/auth/browser-session',
            'api/v2/client/auth/turnstile-gate',
            'api/v2/client/auth/turnstile-verify',
        ],
        self::SCOPE_ADMIN => [
            'api/v2/admin/auth/info',
            'api/v2/admin/auth/logout',
            'api/v2/admin/auth/browser-session',
            'api/v2/admin/auth/turnstile-gate',
            'api/v2/admin/auth/turnstile-verify',
        ],
    ];

    public function __construct(
        private readonly PluginConfigRepository $configRepository,
    ) {}

    /**
     * 当前作用域（client / admin）是否已启用并配置完整需登录界面 Turnstile 门禁。
     */
    public function isEnabledForScope(string $scope): bool
    {
        $resolved = $this->resolveConfig($scope);

        return $resolved['enabled'];
    }

    /**
     * 返回当前认证请求在指定作用域下的门禁状态（只包含公开参数，绝不含 secret_key）。
     *
     * @return array{
     *     enabled: bool,
     *     required: bool,
     *     verified: bool,
     *     scope: string,
     *     site_key: string,
     *     appearance: string,
     *     theme: string,
     *     size: string,
     *     language: string,
     *     sdk_timeout: int,
     *     ttl_minutes: int,
     *     verified_until: string|null
     * }
     */
    public function statusFor(Request $request, string $scope): array
    {
        $resolved = $this->resolveConfig($scope);
        if (! $resolved['enabled']) {
            return [
                'enabled' => false,
                'required' => false,
                'verified' => true,
                'scope' => $scope,
                'site_key' => '',
                'appearance' => $resolved['appearance'],
                'theme' => $resolved['theme'],
                'size' => $resolved['size'],
                'language' => $resolved['language'],
                'sdk_timeout' => $resolved['sdk_timeout'],
                'ttl_minutes' => $resolved['ttl_minutes'],
                'verified_until' => null,
            ];
        }

        // 管理员代登录客户会话时不重复对客户控制台拦截
        if ($this->isAdminImpersonation($request, $scope)) {
            return [
                'enabled' => true,
                'required' => false,
                'verified' => true,
                'scope' => $scope,
                'site_key' => $resolved['site_key'],
                'appearance' => $resolved['appearance'],
                'theme' => $resolved['theme'],
                'size' => $resolved['size'],
                'language' => $resolved['language'],
                'sdk_timeout' => $resolved['sdk_timeout'],
                'ttl_minutes' => $resolved['ttl_minutes'],
                'verified_until' => null,
            ];
        }

        $verifiedUntil = $this->readVerifiedUntil($request, $scope);
        $verified = $verifiedUntil !== null;

        return [
            'enabled' => true,
            'required' => ! $verified,
            'verified' => $verified,
            'scope' => $scope,
            'site_key' => $resolved['site_key'],
            'appearance' => $resolved['appearance'],
            'theme' => $resolved['theme'],
            'size' => $resolved['size'],
            'language' => $resolved['language'],
            'sdk_timeout' => $resolved['sdk_timeout'],
            'ttl_minutes' => $resolved['ttl_minutes'],
            'verified_until' => $verifiedUntil,
        ];
    }

    /**
     * 供认证中间件调用：若当前需登录界面门禁启用且未通过验证，返回 40320 响应；否则返回 null。
     */
    public function denyIfRequired(Request $request, string $scope): ?Response
    {
        if ($this->isExemptRequest($request, $scope)) {
            return null;
        }

        $status = $this->statusFor($request, $scope);
        if (! $status['required']) {
            return null;
        }

        return ApiResponseBuilder::error(
            self::REQUIRED_ERROR_CODE,
            '请先完成 Cloudflare Turnstile 人机验证后访问',
            [
                'scope' => 'turnstile_auth_gate',
                'turnstile_required' => true,
                'gate' => $status,
            ],
            403
        );
    }

    /**
     * 校验浏览器提交的 Turnstile token，通过后为当前会话令牌写入服务端放行凭据。
     *
     * @return array<string, mixed>
     */
    public function verifyToken(Request $request, string $scope, string $token): array
    {
        $resolved = $this->resolveConfig($scope);
        if (! $resolved['enabled']) {
            return $this->statusFor($request, $scope);
        }

        $trimmedToken = trim($token);
        if ($trimmedToken === '' || strlen($trimmedToken) > 4096) {
            throw new BusinessException('人机验证凭据缺失或格式无效', CaptchaPolicyService::VERIFY_FAILED_ERROR_CODE, 422);
        }

        $expectedAction = $scope === self::SCOPE_ADMIN ? 'admin_console' : 'client_console';
        $service = $this->makeTurnstileService();
        $result = $service->execute([
            'action' => 'captcha.verify',
            'payload' => [
                'token' => $trimmedToken,
                '_client_ip' => trim((string) $request->ip()),
                '_expected_action' => $expectedAction,
            ],
            'config' => [
                'site_key' => $resolved['site_key'],
                'secret_key' => $resolved['secret_key'],
                'request_timeout' => $resolved['request_timeout'],
                'replay_ttl' => $resolved['replay_ttl'],
            ],
        ]);

        if (! (bool) ($result['success'] ?? false) || ! (bool) ($result['data']['verified'] ?? false)) {
            throw new BusinessException(
                (string) ($result['message'] ?? '人机验证未通过，请重试'),
                CaptchaPolicyService::VERIFY_FAILED_ERROR_CODE,
                422
            );
        }

        $cacheKey = $this->resolveCacheKey($request, $scope);
        if ($cacheKey !== null) {
            $expiresAt = now()->addMinutes($resolved['ttl_minutes']);
            Cache::put($cacheKey, $expiresAt->toIso8601String(), $expiresAt);
        }

        return $this->statusFor($request, $scope);
    }

    /**
     * 登录请求本身已通过 Cloudflare Turnstile 验证时，同步为刚签发的会话令牌预置放行，
     * 避免用户登录成功 1 秒后紧接着被重复挑战。
     */
    public function markVerifiedForPlainToken(string $scope, int $userId, string $plainTextToken): void
    {
        $resolved = $this->resolveConfig($scope);
        if (! $resolved['enabled'] || $userId <= 0) {
            return;
        }

        $tokenId = $this->extractTokenId($plainTextToken);
        if ($tokenId === null) {
            return;
        }

        $expiresAt = now()->addMinutes($resolved['ttl_minutes']);
        Cache::put($this->buildCacheKey($scope, $userId, 'pat:'.$tokenId), $expiresAt->toIso8601String(), $expiresAt);
    }

    /**
     * 登出时清理当前会话的 Turnstile 门禁缓存。
     */
    public function clearForRequest(Request $request, string $scope): void
    {
        $cacheKey = $this->resolveCacheKey($request, $scope);
        if ($cacheKey !== null) {
            Cache::forget($cacheKey);
        }
    }

    /**
     * 返回管理端安全策略摘要（只含脱敏元数据，绝不返回 secret_key）。
     *
     * @return array<string, mixed>
     */
    public function policySummary(): array
    {
        $client = $this->resolveConfig(self::SCOPE_CLIENT);
        $admin = $this->resolveConfig(self::SCOPE_ADMIN);

        return [
            'configured' => $client['site_key'] !== '' && $client['secret_key'] !== '',
            'client_enabled' => $client['enabled'],
            'admin_enabled' => $admin['enabled'],
            'appearance' => $client['appearance'],
            'ttl_minutes' => $client['ttl_minutes'],
        ];
    }

    /**
     * @return array{
     *     enabled: bool,
     *     site_key: string,
     *     secret_key: string,
     *     appearance: string,
     *     theme: string,
     *     size: string,
     *     language: string,
     *     ttl_minutes: int,
     *     request_timeout: int,
     *     sdk_timeout: int,
     *     replay_ttl: int
     * }
     */
    private function resolveConfig(string $scope): array
    {
        $envConfig = (array) config('security_access.turnstile_gate', []);
        $pluginConfig = $this->activeTurnstilePluginConfig();

        $siteKey = trim((string) ($envConfig['site_key'] ?? ''));
        if ($siteKey === '') {
            $siteKey = trim((string) ($pluginConfig['site_key'] ?? ''));
        }

        $secretKey = trim((string) ($envConfig['secret_key'] ?? ''));
        if ($secretKey === '') {
            $secretKey = trim((string) ($pluginConfig['secret_key'] ?? ''));
        }

        $configured = $siteKey !== '' && $secretKey !== '';

        $scopeKey = $scope === self::SCOPE_ADMIN ? 'admin_enabled' : 'client_enabled';
        $pluginSwitchKey = $scope === self::SCOPE_ADMIN ? 'auth_pages_admin_enabled' : 'auth_pages_client_enabled';

        $envGlobal = $envConfig['enabled'] ?? null;
        $envScope = $envConfig[$scopeKey] ?? null;

        if ($envGlobal === false || $envScope === false) {
            $enabled = false;
        } elseif ($envGlobal === true || $envScope === true) {
            $enabled = $configured;
        } else {
            // 跟随已启用的 Turnstile 插件；插件未启用时默认不拦
            $enabled = $pluginConfig !== null
                && $configured
                && $this->truthyWithDefault($pluginConfig[$pluginSwitchKey] ?? null, true);
        }

        $appearance = trim((string) ($envConfig['appearance'] ?? ''));
        if ($appearance === '') {
            $appearance = trim((string) ($pluginConfig['auth_pages_appearance'] ?? 'always'));
        }
        if (! in_array($appearance, ['always', 'interaction-only', 'execute'], true)) {
            $appearance = 'always';
        }

        $theme = trim((string) ($envConfig['theme'] ?? ''));
        if ($theme === '') {
            $theme = trim((string) ($pluginConfig['widget_theme'] ?? 'auto'));
        }
        if (! in_array($theme, ['auto', 'light', 'dark'], true)) {
            $theme = 'auto';
        }

        $size = trim((string) ($envConfig['size'] ?? ''));
        if ($size === '') {
            $size = trim((string) ($pluginConfig['widget_size'] ?? 'normal'));
        }
        if (! in_array($size, ['normal', 'flexible', 'compact'], true)) {
            $size = 'normal';
        }

        $language = trim((string) ($envConfig['language'] ?? ''));
        if ($language === '') {
            $language = trim((string) ($pluginConfig['widget_language'] ?? 'zh-cn'));
        }
        if ($language === '') {
            $language = 'zh-cn';
        }

        $rawTtl = $envConfig['ttl_minutes'] ?? ($pluginConfig['auth_pages_ttl_minutes'] ?? self::DEFAULT_TTL_MINUTES);
        $ttlMinutes = max(self::MIN_TTL_MINUTES, min(self::MAX_TTL_MINUTES, (int) $rawTtl));

        $requestTimeout = max(3, min(30, (int) ($pluginConfig['request_timeout'] ?? ($envConfig['request_timeout'] ?? 10))));
        $sdkTimeout = max(5, min(60, (int) ($pluginConfig['sdk_timeout'] ?? ($envConfig['sdk_timeout'] ?? 15))));
        $replayTtl = max(60, min(1800, (int) ($pluginConfig['replay_ttl'] ?? 300)));

        return [
            'enabled' => $enabled,
            'site_key' => $siteKey,
            'secret_key' => $secretKey,
            'appearance' => $appearance,
            'theme' => $theme,
            'size' => $size,
            'language' => $language,
            'ttl_minutes' => $ttlMinutes,
            'request_timeout' => $requestTimeout,
            'sdk_timeout' => $sdkTimeout,
            'replay_ttl' => $replayTtl,
        ];
    }

    /**
     * 仅当 captcha/turnstile 插件已安装且处于启用态时返回其解析配置，否则返回 null。
     *
     * @return array<string, mixed>|null
     */
    private function activeTurnstilePluginConfig(): ?array
    {
        try {
            if (! DatabaseSchema::hasTable('integration_plugins')) {
                return null;
            }

            $plugin = IntegrationPlugin::query()
                ->where('domain', PluginDomain::CAPTCHA)
                ->where('slug', 'turnstile')
                ->where('is_enabled', true)
                ->first();

            if (! $plugin instanceof IntegrationPlugin) {
                return null;
            }

            return $this->configRepository->resolvedConfig($plugin);
        } catch (\Throwable $exception) {
            Log::warning('[turnstile:auth-gate] 读取 Turnstile 插件配置失败', [
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function isExemptRequest(Request $request, string $scope): bool
    {
        $path = ltrim($request->path(), '/');

        return in_array($path, self::EXEMPT_PATHS[$scope] ?? [], true);
    }

    private function isAdminImpersonation(Request $request, string $scope): bool
    {
        if ($scope !== self::SCOPE_CLIENT) {
            return false;
        }

        $user = $request->user();

        return $user instanceof User
            && ForbidAdminImpersonationMutation::isImpersonation($user->currentAccessToken());
    }

    private function readVerifiedUntil(Request $request, string $scope): ?string
    {
        $cacheKey = $this->resolveCacheKey($request, $scope);
        if ($cacheKey === null) {
            return null;
        }

        $value = Cache::get($cacheKey);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function resolveCacheKey(Request $request, string $scope): ?string
    {
        $user = $request->user();
        if (! $user instanceof User && ! $user instanceof AdminUser) {
            return null;
        }

        $userId = (int) $user->getKey();
        if ($userId <= 0) {
            return null;
        }

        $accessToken = $user->currentAccessToken();
        if ($accessToken instanceof PersonalAccessToken && (int) $accessToken->getKey() > 0) {
            return $this->buildCacheKey($scope, $userId, 'pat:'.(int) $accessToken->getKey());
        }

        $bearer = trim((string) $request->bearerToken());
        if ($bearer !== '') {
            return $this->buildCacheKey($scope, $userId, 'bearer:'.hash('sha256', $bearer));
        }

        return $this->buildCacheKey($scope, $userId, 'transient');
    }

    private function buildCacheKey(string $scope, int $userId, string $tokenKey): string
    {
        return self::CACHE_PREFIX.$scope.':'.$userId.':'.$tokenKey;
    }

    private function extractTokenId(string $plainTextToken): ?int
    {
        $parts = explode('|', trim($plainTextToken), 2);
        if (count($parts) === 2 && ctype_digit($parts[0]) && (int) $parts[0] > 0) {
            return (int) $parts[0];
        }

        return null;
    }

    private function truthyWithDefault(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    private function makeTurnstileService(): TurnstileCaptchaService
    {
        if (! class_exists(TurnstileCaptchaService::class)) {
            $file = base_path('plugins/captcha/turnstile/lib/TurnstileCaptchaService.php');
            if (is_file($file)) {
                require_once $file;
            }
        }

        return new TurnstileCaptchaService;
    }
}
