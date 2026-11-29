<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\BusinessException;
use App\Services\Auth\BrowserSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class BrowserSessionController extends Controller
{
    public function __construct(private readonly BrowserSessionService $sessions) {}

    public function show(Request $request)
    {
        if (! $this->sessions->isBrowser($request)) {
            return $this->error(42200, '需要浏览器会话请求');
        }
        $role = $this->sessions->role($request);
        $user = $request->user('sanctum');
        $authenticated = $role !== null && $this->sessions->matchesRole($user, $role);
        $response = $this->success([
            'authenticated' => $authenticated,
            'csrf_token' => $authenticated ? $this->sessions->csrfToken($role, (string) $request->bearerToken()) : null,
        ]);
        // 浏览器携带了该角色的失效 HttpOnly Cookie 时主动下发过期响应，避免前端无法清除坏 Cookie。
        // 仅在请求确实携带该角色 Cookie 且未使用显式 Authorization 头时清理，避免干扰其他标签页新建的会话。
        if (! $authenticated
            && $role !== null
            && ! $request->attributes->get('browser_session_explicit_authorization')
            && $request->cookies->has($this->sessions->cookieName($role))) {
            $response->headers->setCookie($this->sessions->cookie($request, $role, null));
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function migrate(Request $request)
    {
        $role = $this->sessions->role($request);
        $user = $request->user('sanctum');
        if (! $this->sessions->isBrowser($request) || $role === null || ! $this->sessions->matchesRole($user, $role)
            || ! $request->attributes->get('browser_session_explicit_authorization')) {
            return $this->error(40300, '浏览器会话主体不匹配');
        }
        $accessToken = $user->currentAccessToken();
        if (! $accessToken instanceof PersonalAccessToken) {
            return $this->error(40100, '登录凭据已失效');
        }
        // 与改密保持 user → token 锁序。只有迁移指定的这一枚 PAT 被替换，
        // 错误来源、并发重复迁移以及等待期间被吊销的 token 都不能签发新会话。
        [$token, $expiresAt] = DB::transaction(function () use ($user, $accessToken): array {
            $lockedUser = $user->newQuery()->lockForUpdate()->find((int) $user->id);
            $previous = $lockedUser?->tokens()->whereKey($accessToken->getKey())->lockForUpdate()->first();
            if (! $lockedUser || (int) $lockedUser->status !== 1 || ! $previous instanceof PersonalAccessToken) {
                throw new BusinessException('登录凭据已失效，请重新登录', 40100, 401);
            }
            $expiresAt = $previous->expires_at;
            $expirationMinutes = (int) config('sanctum.expiration', 1440);
            if ($expirationMinutes > 0) {
                $globalExpiry = $previous->created_at->copy()->addMinutes($expirationMinutes);
                $expiresAt = $expiresAt === null || $expiresAt->gt($globalExpiry) ? $globalExpiry : $expiresAt;
            }
            if ($expiresAt !== null && $expiresAt->isPast()) {
                throw new BusinessException('登录凭据已失效，请重新登录', 40100, 401);
            }
            $replacement = $lockedUser->createToken((string) $previous->name, (array) $previous->abilities, $expiresAt);
            $previous->delete();

            return [$replacement->plainTextToken, $expiresAt];
        });
        $response = $this->success(['authenticated' => true, 'csrf_token' => $this->sessions->csrfToken($role, $token)]);
        $response->headers->setCookie($this->sessions->cookie($request, $role, $token, $expiresAt));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
