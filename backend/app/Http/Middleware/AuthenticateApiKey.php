<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Services\OpenApi\OpenApiConfig;
use App\Services\Security\EmailPolicyService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthenticateApiKey
{
    private const USAGE_LOG_CONTEXT_ATTRIBUTE = '_api_key_usage_log_context';

    public function __construct(
        private readonly ApiKeyService $keys,
        private readonly ApiKeyUsageLogService $logs,
        private readonly OpenApiConfig $config,
    ) {}

    /**
     * 中间件参数为所需 scope，如 `api.key:services,write`；不传则仅认证不校验业务域。
     */
    public function handle(Request $request, Closure $next, string $domain = '', string $level = 'read', string $additionalDomain = ''): Response
    {
        $startedAt = microtime(true);
        $ip = (string) $request->ip();
        $apiKey = null;

        try {
            if (! $this->config->enabled()) {
                throw new BusinessException('开放接口已关闭', 40300, 403);
            }

            $secret = $this->extractBearerToken($request);
            $key = $this->keys->resolve($secret);

            if ($domain !== '' && $level !== '') {
                $this->keys->assertScope($key, $domain, $level);
            }
            if ($additionalDomain !== '') {
                $this->keys->assertScope($key, $additionalDomain, $level);
            }
            $this->keys->assertIpAllowed($key, $ip);

            $user = $key->relationLoaded('user')
                ? $key->getRelation('user')
                : User::query()->find((int) $key->user_id);
            if (! $user instanceof User || (int) $user->status !== 1 || $user->trashed()) {
                throw new BusinessException('密钥所属账号不可用', 40300, 403);
            }

            $userEmail = trim((string) ($user->email ?? ''));
            if ($userEmail !== '' && app(EmailPolicyService::class)->isBanned($userEmail)) {
                throw new BusinessException('该邮箱已被永久封禁，无法访问', EmailPolicyService::BANNED_ERROR_CODE, 403);
            }

            $apiKey = $key;
            $request->attributes->set('api_key', $key);
            $request->attributes->set('api_key_user', $user);
            $request->setUserResolver(fn () => $user);

            $this->keys->touchLastUsed($key);

            $response = $next($request);
            $this->stashUsageContext($request, $apiKey, $response->getStatusCode(), $ip, $startedAt);

            return $response;
        } catch (BusinessException $exception) {
            $response = $exception->render();
            $this->stashUsageContext($request, $apiKey, $response->getStatusCode(), $ip, $startedAt);

            return $response;
        } catch (Throwable $exception) {
            // ValidationException / 429 / 5xx 等非业务异常也要进审计：否则无效密钥爆破
            // 与高频滥用只有限流计数兜底，usage 日志里完全不可见。暂存上下文后原样抛出，
            // 在 terminate() 中落库，不阻塞异常响应返回。
            $this->stashUsageContext($request, $apiKey, $this->statusCodeForException($exception), $ip, $startedAt);

            throw $exception;
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        $context = $request->attributes->get(self::USAGE_LOG_CONTEXT_ATTRIBUTE);
        if (! is_array($context)) {
            return;
        }

        $request->attributes->remove(self::USAGE_LOG_CONTEXT_ATTRIBUTE);

        $key = $context['key'] ?? null;
        $statusCode = isset($context['status_code'])
            ? (int) $context['status_code']
            : $response->getStatusCode();
        $ip = (string) ($context['ip'] ?? $request->ip());
        $durationMs = (int) ($context['duration_ms'] ?? 0);

        $this->recordUsage(
            $key instanceof ApiKey ? $key : null,
            $request,
            $statusCode,
            $ip,
            $durationMs,
        );
    }

    private function stashUsageContext(
        Request $request,
        ?ApiKey $key,
        int $statusCode,
        string $ip,
        float $startedAt,
    ): void {
        $request->attributes->set(self::USAGE_LOG_CONTEXT_ATTRIBUTE, [
            'key' => $key,
            'status_code' => $statusCode,
            'ip' => $ip,
            'duration_ms' => max(0, (int) round((microtime(true) - $startedAt) * 1000)),
        ]);
    }

    private function extractBearerToken(Request $request): string
    {
        $header = (string) $request->header('Authorization', '');
        if (preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
            return trim($matches[1]);
        }

        return '';
    }

    private function statusCodeForException(Throwable $exception): int
    {
        if ($exception instanceof ValidationException) {
            return 422;
        }
        if ($exception instanceof ThrottleRequestsException) {
            return 429;
        }
        if ($exception instanceof AuthenticationException) {
            return 401;
        }

        return 500;
    }

    private function recordUsage(?ApiKey $key, Request $request, int $statusCode, string $ip, int $durationMs): void
    {
        try {
            // 认证失败的请求没有可用密钥，用 0 哨兵落库：审计可见「谁在哪个 IP 打了哪个路径」，
            // 这是识别无效密钥爆破的唯一依据；正常请求带真实 key 归属。
            $this->logs->record(
                $key ? (int) $key->id : 0,
                $key ? (int) $key->user_id : 0,
                (string) $request->method(),
                (string) $request->path(),
                $statusCode,
                $ip,
                $durationMs,
            );
        } catch (Throwable $exception) {
            Log::warning('[open-api] 审计写入失败', ['error' => $exception->getMessage()]);
        }
    }
}
