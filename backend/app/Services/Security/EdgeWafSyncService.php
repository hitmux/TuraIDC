<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Support\OutboundEndpointPolicy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 边缘 WAF（SafeLine 雷池 / Cloudflare IP Lists）异步回推服务。
 *
 * 严格遵循安全开发规范第 3 节「密钥空值即拒绝」：
 * 任一必要凭据或目标 ID 缺失时直接返回未配置并拒绝发起请求，绝不携带空令牌发包。
 */
class EdgeWafSyncService
{
    /**
     * 向已启用的边缘防护层同步封禁目标（IP 或 CIDR）。
     *
     * @return array{
     *     synced: bool,
     *     safeline: array{attempted: bool, ok: bool, message: string},
     *     cloudflare: array{attempted: bool, ok: bool, message: string}
     * }
     */
    public function pushBlockedTarget(string $target, string $reason = ''): array
    {
        $normalizedTarget = trim($target);
        if ($normalizedTarget === '') {
            return [
                'synced' => false,
                'safeline' => ['attempted' => false, 'ok' => false, 'message' => '封禁目标为空'],
                'cloudflare' => ['attempted' => false, 'ok' => false, 'message' => '封禁目标为空'],
            ];
        }

        if ($this->isProtectedOrOverbroad($normalizedTarget)) {
            return [
                'synced' => false,
                'safeline' => ['attempted' => false, 'ok' => false, 'message' => '目标位于受保护网段或前缀过宽，已拒绝同步'],
                'cloudflare' => ['attempted' => false, 'ok' => false, 'message' => '目标位于受保护网段或前缀过宽，已拒绝同步'],
            ];
        }

        $safeline = $this->pushToSafeLine($normalizedTarget);
        $cloudflare = $this->pushToCloudflare($normalizedTarget, $reason);

        return [
            'synced' => $safeline['ok'] || $cloudflare['ok'],
            'safeline' => $safeline,
            'cloudflare' => $cloudflare,
        ];
    }

    private function isProtectedOrOverbroad(string $target): bool
    {
        $normalizedTarget = trim($target);
        if ($normalizedTarget === '' || app(IpBlockService::class)->isProtectedOrOverbroad($normalizedTarget)) {
            Log::warning('[security:edge-sync] 跳过受保护或过宽的封禁目标，防止边缘自锁', [
                'target' => $normalizedTarget,
            ]);

            return true;
        }

        return false;
    }

    /**
     * @return array{attempted: bool, ok: bool, message: string}
     */
    public function pushToSafeLine(string $target): array
    {
        $target = trim($target);
        if ($this->isProtectedOrOverbroad($target)) {
            return ['attempted' => false, 'ok' => false, 'message' => '目标位于受保护网段或前缀过宽，已拒绝同步'];
        }

        $config = (array) config('security_access.edge_sync.safeline', []);
        if (! (bool) ($config['enabled'] ?? false)) {
            return ['attempted' => false, 'ok' => false, 'message' => 'SafeLine 同步未启用'];
        }

        $rawApiBase = trim((string) ($config['api_base'] ?? ''));
        $apiBase = $this->normalizeSafeLineApiBase($rawApiBase);
        $apiToken = trim((string) ($config['api_token'] ?? ''));
        $ipGroupId = (int) ($config['ip_group_id'] ?? 0);

        // 密钥或必要参数为空直接拒绝
        if ($rawApiBase === '' || $apiToken === '' || $ipGroupId <= 0) {
            return ['attempted' => false, 'ok' => false, 'message' => 'SafeLine 同步配置或密钥不完整，拒绝同步'];
        }

        if ($apiBase === null) {
            Log::warning('[security:edge-sync] SafeLine 管理 API 地址不合法，拒绝同步');

            return ['attempted' => false, 'ok' => false, 'message' => 'SafeLine 管理 API 地址格式不合法，拒绝同步'];
        }

        $timeout = max(2, min(15, (int) config('security_access.edge_sync.timeout_seconds', 5)));
        $verifyTls = (bool) ($config['verify_tls'] ?? true);

        try {
            $request = Http::timeout($timeout)
                ->withoutRedirecting()
                ->withOptions(['proxy' => ''])
                ->acceptJson()
                ->withHeaders([
                    'X-SLCE-API-TOKEN' => $apiToken,
                ]);

            if (! $verifyTls) {
                $request = $request->withoutVerifying();
            }

            $response = $request->post($apiBase.'/open/ipgroup/append', [
                'ips' => [$target],
                'ip_group_ids' => [$ipGroupId],
            ]);

            if (! $response->successful()) {
                Log::warning('[security:edge-sync] SafeLine IP 追加失败', [
                    'status' => $response->status(),
                    'ip_group_id' => $ipGroupId,
                ]);

                return [
                    'attempted' => true,
                    'ok' => false,
                    'message' => 'SafeLine 返回状态码 '.$response->status(),
                ];
            }

            $payload = $response->json();
            if (! is_array($payload) || ! array_key_exists('err', $payload) || $payload['err'] !== null) {
                return ['attempted' => true, 'ok' => false, 'message' => 'SafeLine 未确认业务成功'];
            }

            return [
                'attempted' => true,
                'ok' => true,
                'message' => '已追加至 SafeLine IP 组',
            ];
        } catch (\Throwable $exception) {
            Log::warning('[security:edge-sync] SafeLine IP 同步异常', [
                'exception' => $exception::class,
            ]);

            return [
                'attempted' => true,
                'ok' => false,
                'message' => 'SafeLine 请求异常',
            ];
        }
    }

    /**
     * @return array{attempted: bool, ok: bool, message: string}
     */
    public function pushToCloudflare(string $target, string $reason = ''): array
    {
        $target = trim($target);
        if ($this->isProtectedOrOverbroad($target)) {
            return ['attempted' => false, 'ok' => false, 'message' => '目标位于受保护网段或前缀过宽，已拒绝同步'];
        }

        $config = (array) config('security_access.edge_sync.cloudflare', []);
        if (! (bool) ($config['enabled'] ?? false)) {
            return ['attempted' => false, 'ok' => false, 'message' => 'Cloudflare 同步未启用'];
        }

        $accountId = trim((string) ($config['account_id'] ?? ''));
        $listId = trim((string) ($config['ip_list_id'] ?? ''));
        $apiToken = trim((string) ($config['api_token'] ?? ''));

        // 密钥或必要参数为空直接拒绝
        if ($accountId === '' || $listId === '' || $apiToken === '') {
            return ['attempted' => false, 'ok' => false, 'message' => 'Cloudflare 同步配置或密钥不完整，拒绝同步'];
        }

        $timeout = max(2, min(15, (int) config('security_access.edge_sync.timeout_seconds', 5)));
        $comment = trim($reason) !== '' ? mb_substr(trim($reason), 0, 120) : 'TuraIDC auto block';
        $endpoint = sprintf(
            'https://api.cloudflare.com/client/v4/accounts/%s/rules/lists/%s/items',
            rawurlencode($accountId),
            rawurlencode($listId)
        );

        try {
            $response = Http::timeout($timeout)
                ->withOptions(OutboundEndpointPolicy::httpOptions($endpoint, httpsOnly: true))
                ->acceptJson()
                ->withToken($apiToken)
                ->post($endpoint, [
                    [
                        'ip' => $target,
                        'comment' => $comment,
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning('[security:edge-sync] Cloudflare IP List 追加失败', [
                    'status' => $response->status(),
                ]);

                return [
                    'attempted' => true,
                    'ok' => false,
                    'message' => 'Cloudflare 返回状态码 '.$response->status(),
                ];
            }

            $payload = $response->json();
            if (! is_array($payload) || ($payload['success'] ?? false) !== true) {
                return [
                    'attempted' => true,
                    'ok' => false,
                    'message' => 'Cloudflare 未确认业务成功',
                ];
            }

            return [
                'attempted' => true,
                'ok' => true,
                'message' => '已追加至 Cloudflare IP List',
            ];
        } catch (\Throwable $exception) {
            Log::warning('[security:edge-sync] Cloudflare IP 同步异常', [
                'exception' => $exception::class,
            ]);

            return [
                'attempted' => true,
                'ok' => false,
                'message' => 'Cloudflare 请求异常',
            ];
        }
    }

    /**
     * 摘要状态（仅返回是否开启与配置完整性，绝不暴露密钥明文）。
     *
     * @return array{
     *     safeline: array{enabled: bool, configured: bool},
     *     cloudflare: array{enabled: bool, configured: bool}
     * }
     */
    public function statusSummary(): array
    {
        $safeline = (array) config('security_access.edge_sync.safeline', []);
        $cloudflare = (array) config('security_access.edge_sync.cloudflare', []);

        return [
            'safeline' => [
                'enabled' => (bool) ($safeline['enabled'] ?? false),
                'configured' => $this->normalizeSafeLineApiBase((string) ($safeline['api_base'] ?? '')) !== null
                    && trim((string) ($safeline['api_token'] ?? '')) !== ''
                    && (int) ($safeline['ip_group_id'] ?? 0) > 0,
            ],
            'cloudflare' => [
                'enabled' => (bool) ($cloudflare['enabled'] ?? false),
                'configured' => trim((string) ($cloudflare['account_id'] ?? '')) !== ''
                    && trim((string) ($cloudflare['ip_list_id'] ?? '')) !== ''
                    && trim((string) ($cloudflare['api_token'] ?? '')) !== '',
            ],
        ];
    }

    /**
     * 校验 SafeLine 管理 API 基础地址。
     *
     * SafeLine 管理口通常部署在回环或内网地址（如 https://127.0.0.1:19443/api），
     * 因此显式允许 loopback 与私网主机，不套用 OutboundEndpointPolicy；仅拒绝非 http(s)、
     * 缺 host、含凭据（user/pass）、query、fragment 或控制字符的地址。
     */
    private function normalizeSafeLineApiBase(string $raw): ?string
    {
        $trimmed = rtrim(trim($raw), '/');
        if ($trimmed === '' || preg_match('/[\x00-\x1f\x7f\s]/', $trimmed) === 1) {
            return null;
        }

        if (str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        return $trimmed;
    }
}
