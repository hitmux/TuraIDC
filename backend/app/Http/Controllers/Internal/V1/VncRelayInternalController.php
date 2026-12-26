<?php

declare(strict_types=1);

namespace App\Http\Controllers\Internal\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Support\ApiResponseBuilder;
use App\Support\PublicUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * 供同仓 Go `turaidc-edge vnc-relay` 调用的控制面内部端点（薄控制器）。
 *
 * 安全约束：
 * - 仅挂载于 `internal.subsystem`（环回白名单 + HMAC-SHA256 + Nonce 防重放）；
 * - 响应严格剔除 VNC 明文密码，仅返回中转建连所需字段。
 */
final class VncRelayInternalController extends Controller
{
    public function __construct(
        private readonly ClientServiceConsoleService $consoleService,
    ) {}

    public function consume(Request $request): JsonResponse
    {
        // 严格只从已签名的 JSON Body 解码输入，绝不回退读取 query 参数。
        $rawPayload = json_decode((string) $request->getContent(), true);
        if (! is_array($rawPayload)) {
            return ApiResponseBuilder::error(42200, '请求体必须为合法 JSON 对象', null, 422);
        }

        $validated = Validator::make($rawPayload, [
            'token' => ['required', 'string', 'max:256'],
            'origin' => ['nullable', 'string', 'max:512'],
        ])->validate();

        $token = trim((string) $validated['token']);
        $origin = trim((string) ($validated['origin'] ?? ''));

        try {
            $preview = $this->consoleService->previewVncToken($token);
        } catch (BusinessException $exception) {
            return ApiResponseBuilder::error(41000, $exception->getMessage(), null, 410);
        }

        $resolvedAllowedOrigin = $this->resolveAllowedOrigin($preview);
        if (! $this->isAllowedOrigin($origin, $resolvedAllowedOrigin)) {
            return ApiResponseBuilder::error(40300, 'VNC 请求来源未获授权', null, 403);
        }

        try {
            $params = $this->consoleService->resolveVncToken($token);
        } catch (BusinessException $exception) {
            return ApiResponseBuilder::error(41000, $exception->getMessage(), null, 410);
        }

        return ApiResponseBuilder::success($this->projectRelayParams($params, $resolvedAllowedOrigin));
    }

    public function refresh(Request $request): JsonResponse
    {
        $rawPayload = json_decode((string) $request->getContent(), true);
        if (! is_array($rawPayload)) {
            return ApiResponseBuilder::error(42200, '请求体必须为合法 JSON 对象', null, 422);
        }

        $validated = Validator::make($rawPayload, [
            'params' => ['required', 'array'],
        ])->validate();

        /** @var array<string, mixed> $params */
        $params = $validated['params'];
        $refreshed = $this->consoleService->refreshUpstreamVncParams($params);

        return ApiResponseBuilder::success($this->projectRelayParams($refreshed, $this->resolveAllowedOrigin($refreshed)));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function projectRelayParams(array $params, string $resolvedAllowedOrigin = ''): array
    {
        // 防御性剥离敏感凭据，确保密码绝不经由内部中转控制面流向数据面。
        unset($params['password'], $params['vnc_password'], $params['token']);

        $allowedOrigin = trim((string) ($params['allowed_origin'] ?? ''));
        if ($allowedOrigin === '' && $resolvedAllowedOrigin !== '') {
            $allowedOrigin = $resolvedAllowedOrigin;
        }

        return [
            'host' => trim((string) ($params['host'] ?? '')),
            'port' => (int) ($params['port'] ?? 0),
            'path' => (string) ($params['path'] ?? ''),
            'encrypt' => (string) ($params['encrypt'] ?? '0'),
            'origin' => trim((string) ($params['origin'] ?? '')),
            'allowed_origin' => $allowedOrigin,
            'service_id' => (int) ($params['service_id'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function resolveAllowedOrigin(array $params): string
    {
        $allowedOrigin = $this->normalizeOrigin((string) ($params['allowed_origin'] ?? ''));
        if ($allowedOrigin !== '') {
            return $allowedOrigin;
        }

        return $this->normalizeOrigin(PublicUrl::console());
    }

    private function isAllowedOrigin(string $origin, string $allowedOrigin): bool
    {
        $actualOrigin = $this->normalizeOrigin($origin);
        if ($actualOrigin === '' || $allowedOrigin === '') {
            return false;
        }

        return strcasecmp($allowedOrigin, $actualOrigin) === 0;
    }

    private function normalizeOrigin(string $origin): string
    {
        $origin = trim($origin);
        if ($origin === '') {
            return '';
        }

        $parts = parse_url($origin);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return '';
        }

        $port = (int) ($parts['port'] ?? 0);
        $defaultPort = $scheme === 'https' ? 443 : 80;

        if ($port > 0 && $port !== $defaultPort) {
            return sprintf('%s://%s:%d', $scheme, $host, $port);
        }

        return sprintf('%s://%s', $scheme, $host);
    }
}
