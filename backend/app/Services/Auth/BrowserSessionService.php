<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AdminUser;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/** 浏览器只持有不可读 Cookie，继续复用 Sanctum PAT 的吊销与过期边界。 */
final class BrowserSessionService
{
    public function role(Request $request): ?string
    {
        if ($request->is('api/v2/client', 'api/v2/client/*')) {
            return 'client';
        }

        return $request->is('api/v2/admin', 'api/v2/admin/*') ? 'admin' : null;
    }

    public function isBrowser(Request $request): bool
    {
        return $request->header('X-Browser-Session') === 'v1';
    }

    public function cookieName(string $role): string
    {
        return ($this->configuredSecure() ? '__Host-' : '').'tura_'.$role.'_session_v1';
    }

    public function token(Request $request, string $role): ?string
    {
        $value = $request->cookie($this->cookieName($role));
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            $payload = json_decode(Crypt::decryptString($value), true, 512, JSON_THROW_ON_ERROR);

            return is_array($payload) && ($payload['role'] ?? null) === $role
                && is_string($payload['token'] ?? null) && $payload['token'] !== ''
                ? $payload['token'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function csrfToken(string $role, string $token): string
    {
        $key = (string) config('app.key');
        if (trim($key) === '') {
            throw new LogicException('Browser session key is not configured');
        }

        return hash_hmac('sha256', 'browser-session/v1|'.$role.'|'.$token, $key);
    }

    public function cookie(Request $request, string $role, ?string $token, ?DateTimeInterface $expiresAt = null): Cookie
    {
        $cookieExpiry = 1;
        if ($token !== null) {
            $cookieExpiry = now()->addMinutes(max(1, (int) config('sanctum.expiration', 1440)));

            // 若未显式传入 PAT 过期时间，自动按当前令牌的实际 expires_at 封顶（如 2 小时代登录令牌）。
            if ($expiresAt === null && str_contains($token, '|')) {
                try {
                    $expiresAt = PersonalAccessToken::findToken($token)?->expires_at;
                } catch (Throwable) {
                    $expiresAt = null;
                }
            }

            if ($expiresAt !== null && $expiresAt->getTimestamp() < $cookieExpiry->getTimestamp()) {
                $cookieExpiry = $expiresAt;
            }
        }

        return new Cookie(
            $this->cookieName($role),
            $token === null ? '' : Crypt::encryptString(json_encode(['role' => $role, 'token' => $token], JSON_THROW_ON_ERROR)),
            $cookieExpiry,
            $this->configuredSecure() ? '/' : '/api/v2/'.$role,
            null,
            $request->isSecure() || $this->configuredSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );
    }

    private function configuredSecure(): bool
    {
        return strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME)) === 'https';
    }

    public function matchesRole(mixed $user, string $role): bool
    {
        return ($role === 'admin' ? $user instanceof AdminUser : $user instanceof User)
            && (int) $user->status === 1;
    }

    public function trustedOrigin(Request $request): bool
    {
        // Origin 存在时不能回退 Referer，否则不可信来源可借可信 Referer 绕过校验。
        $source = $request->headers->has('Origin') ? $request->header('Origin') : $request->header('Referer');
        $origin = $this->origin(is_string($source) ? $source : '');
        if ($origin === '') {
            return false;
        }
        // CORS 允许跨源 API 不等于授权共享浏览器身份；管理域与客户域独立。
        $allowed = $this->role($request) === 'admin'
            ? [(string) config('app.admin_url')]
            : [(string) config('app.frontend_url'), (string) config('app.client_console_url')];
        $allowed[] = (string) config('app.url');
        foreach ($allowed as $url) {
            if ($origin === $this->origin($url)) {
                return true;
            }
        }

        return false;
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return $scheme.'://'.strtolower($parts['host']).':'.$port;
    }

    /**
     * 为新登录出口（2FA 第二步、Passkey、OAuth exchange）统一补齐浏览器 HttpOnly Cookie 会话：
     * - 仅当请求携带 `X-Browser-Session: v1` 且 Origin 受信任时生效；
     * - 剥离响应体中的明文 token，写入加密 HttpOnly Cookie 与 `browser_session.csrf_token`；
     * - 非浏览器 API 客户端不受影响，继续返回明文 token。
     */
    public function attachLoginResponse(
        Request $request,
        JsonResponse $response,
        string $role,
        string $tokenField = 'token',
    ): JsonResponse {
        if (! $this->isBrowser($request) || ! $this->trustedOrigin($request)) {
            return $response;
        }

        $payload = $response->getData(true);
        if (! is_array($payload) || ($payload['code'] ?? null) !== 0) {
            return $response;
        }

        $token = $payload['data'][$tokenField] ?? null;
        if (! is_string($token) || $token === '') {
            return $response;
        }

        if ($tokenField === 'login_token') {
            $payload['data']['login_token'] = null;
        } else {
            unset($payload['data'][$tokenField]);
        }

        $payload['data']['browser_session'] = [
            'authenticated' => true,
            'csrf_token' => $this->csrfToken($role, $token),
        ];

        $response->setData($payload);
        $response->headers->setCookie($this->cookie($request, $role, $token));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * 在主动吊销全部会话的接口（如关闭 2FA）上同步清理浏览器 HttpOnly Cookie。
     */
    public function clearCookieOnResponse(Request $request, JsonResponse $response, string $role): JsonResponse
    {
        if (! $this->isBrowser($request) || ! $this->trustedOrigin($request)) {
            return $response;
        }

        $payload = $response->getData(true);
        if (is_array($payload) && ($payload['code'] ?? null) === 0) {
            $response->headers->setCookie($this->cookie($request, $role, null));
        }

        return $response;
    }
}
