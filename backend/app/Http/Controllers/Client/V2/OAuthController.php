<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ForbidAdminImpersonationMutation;
use App\Http\Requests\Client\V2\OAuth\ExchangeOAuthCodeRequest;
use App\Http\Requests\Client\V2\OAuth\StartOAuthRequest;
use App\Models\OAuthProvider;
use App\Models\User;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\OAuth\OAuthLoginService;
use App\Support\ApiResponseBuilder;
use App\Support\SecretLogData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * 配置驱动的第三方登录。
 *
 * 与既有的插件式 /auth/social/{channel}/* 并存：插件走插件，配置表走这里。
 * 回调不直接带 token 回前端，而是 302 到控制台并只带一个一次性 exchange code，
 * 由前端用 XHR 换取正式 token（浏览器会话自动下发 HttpOnly Cookie）——URL 会进浏览器历史、Referer 与日志。
 */
class OAuthController extends Controller
{
    private const OAUTH_NONCE_COOKIE = 'oauth_state_nonce';

    private const OAUTH_NONCE_COOKIE_PATH = '/api/v2/client/auth/social/oauth';

    private const DEFAULT_LOGIN_PATH = '/client/login';

    public function __construct(
        private readonly BrowserSessionService $browserSessions,
    ) {}

    /**
     * 登录页第三方按钮的数据来源：只回启用且配齐凭据的，草稿不露脸。
     */
    public function providers(): JsonResponse
    {
        $list = OAuthProvider::query()
            ->enabled()
            ->ordered()
            ->get()
            ->filter(fn (OAuthProvider $provider): bool => $provider->isConfigured())
            ->values()
            ->map(fn (OAuthProvider $provider): array => [
                'code' => $provider->code,
                'name' => $provider->name,
                'driver' => $provider->driver,
                'icon' => $provider->icon,
                'auto_register' => (bool) $provider->auto_register,
            ])->all();

        return $this->success(['list' => $list]);
    }

    public function start(StartOAuthRequest $request, string $provider): JsonResponse
    {
        $intent = (string) ($request->validated('intent') ?? 'login');
        $user = $request->user('sanctum') ?? $request->user();

        if ($intent === 'bind') {
            if (! $user instanceof User) {
                return ApiResponseBuilder::error(40100, '绑定第三方账号需要先登录', null, 401);
            }

            if ((int) $user->status !== 1 || $user->trashed()) {
                return ApiResponseBuilder::error(40300, '账号已被禁用', null, 403);
            }

            if (ForbidAdminImpersonationMutation::isImpersonation($user->currentAccessToken())) {
                return ApiResponseBuilder::error(40300, '代登录会话禁止执行敏感账户变更', null, 403);
            }
        }

        $redirectTo = $this->sanitizeRelativeRedirect((string) ($request->validated('redirect_to') ?? ''));
        $browserNonce = Str::random(48);

        try {
            $result = app(OAuthLoginService::class)->start(
                $provider,
                [
                    'intent' => $intent,
                    // 绑定意图必须来自已登录客户端用户；登录意图下恒为 null
                    'user_id' => $intent === 'bind' && $user instanceof User ? (int) $user->id : null,
                    'redirect_to' => $redirectTo,
                    'browser_nonce' => $browserNonce,
                ],
                app(OAuthLoginService::class)->callbackUrl(),
            );
        } catch (BusinessException $exception) {
            return $exception->render();
        }

        return $this->success($result)->withCookie($this->makeNonceCookie($request, $browserNonce));
    }

    /**
     * 服务商回调。这里必须返回浏览器跳转（而不是 JSON），
     * 因为调用方是第三方服务商的整页重定向，不是 XHR。
     */
    public function callback(Request $request): RedirectResponse
    {
        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');
        $error = (string) $request->query('error', '');
        $browserNonce = (string) $request->cookie(self::OAUTH_NONCE_COOKIE, '');
        $clearNonceCookie = $this->makeNonceCookie($request, null);

        $consoleUrl = rtrim((string) (config('app.client_console_url') ?: config('idc.client_console_url', '')), '/');

        if ($error !== '') {
            // 用户在服务商页面点了拒绝：回到登录页并带上错误原因
            return redirect()
                ->away($consoleUrl.$this->appendQueryParam(self::DEFAULT_LOGIN_PATH, 'social_error', $error))
                ->withCookie($clearNonceCookie);
        }

        if ($code === '' || $state === '') {
            return redirect()
                ->away($consoleUrl.$this->appendQueryParam(self::DEFAULT_LOGIN_PATH, 'social_error', 'missing_code'))
                ->withCookie($clearNonceCookie);
        }

        try {
            $result = app(OAuthLoginService::class)->handleCallback(
                $code,
                $state,
                (string) $request->ip(),
                $request->userAgent(),
                $browserNonce,
            );
        } catch (\Throwable $exception) {
            Log::warning('OAuth 回调处理失败', SecretLogData::sanitize([
                'exception' => $exception,
            ]));

            return redirect()
                ->away($consoleUrl.$this->appendQueryParam(self::DEFAULT_LOGIN_PATH, 'social_error', 'exchange_failed'))
                ->withCookie($clearNonceCookie);
        }

        // 绑定流程发起时带了合法站内相对路径 redirect_to：回发起页（个人中心），code 仍走一次性 exchange
        $redirectTo = $this->sanitizeRelativeRedirect((string) ($result['redirect_to'] ?? ''));

        if ($redirectTo !== '') {
            return redirect()
                ->away($consoleUrl.$this->appendQueryParam($redirectTo, 'social_exchange', (string) $result['code']))
                ->withCookie($clearNonceCookie);
        }

        return redirect()
            ->away($consoleUrl.$this->appendQueryParam(self::DEFAULT_LOGIN_PATH, 'social_exchange', (string) $result['code']))
            ->withCookie($clearNonceCookie);
    }

    public function exchange(ExchangeOAuthCodeRequest $request): JsonResponse
    {
        $payload = app(OAuthLoginService::class)->exchange(
            (string) $request->validated('code'),
            (string) $request->ip(),
            $request->userAgent(),
        );

        return $this->browserSessions->attachLoginResponse($request, $this->success($payload), 'client');
    }

    private function makeNonceCookie(Request $request, ?string $nonce): Cookie
    {
        $secure = $request->isSecure()
            || strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME)) === 'https';

        return new Cookie(
            name: self::OAUTH_NONCE_COOKIE,
            value: $nonce ?? '',
            expire: $nonce === null ? 1 : now()->addMinutes(10),
            path: self::OAUTH_NONCE_COOKIE_PATH,
            domain: null,
            secure: $secure,
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }

    private function appendQueryParam(string $path, string $key, string $value): string
    {
        $separator = str_contains($path, '?') ? '&' : '?';

        return $path.$separator.$key.'='.rawurlencode($value);
    }

    /**
     * 仅允许安全的站内相对路径（拒绝 //evil.com、/\evil.com 及控制字符），阻断开放重定向。
     */
    private function sanitizeRelativeRedirect(string $redirectTo): string
    {
        $redirectTo = trim($redirectTo);
        if ($redirectTo === '') {
            return '';
        }

        if (preg_match('#^/(?!/|\\\\)[^\r\n\x00-\x1f]*$#', $redirectTo) !== 1) {
            return '';
        }

        return $redirectTo;
    }
}
