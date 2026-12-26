<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Data\EgressFetchRequest;
use App\Support\Data\EgressFetchResponse;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * 同仓 Go `turaidc-edge egress-gateway` 的强类型 HMAC 签名客户端。
 *
 * 用于将高并发上游批量状态/库存拉取与受控安全出站请求卸载到 Go 协程边车，
 * 避免 PHP-FPM / CLI 同步阻塞 I/O，同时保证所有外部连接在 Go `pkg/netguard` 层
 * 强制通过 `Dialer.Control` SSRF/DNS Rebinding 校验。
 */
final readonly class GoEgressGatewayClient
{
    public const ENDPOINT_FETCH = '/v1/egress/fetch';

    public const ENDPOINT_BATCH_FETCH = '/v1/egress/batch-fetch';

    public const MAX_BATCH_SIZE = 100;

    private string $baseUrl;

    private InternalHmacSigner $signer;

    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter]
        string $secret,
        private int $timeoutSeconds = 30,
        private int $defaultMaxConcurrency = 32,
    ) {
        $normalizedBase = rtrim(trim($baseUrl), '/');
        $this->assertLoopbackBaseUrl($normalizedBase);

        $this->baseUrl = $normalizedBase;
        $this->signer = new InternalHmacSigner($secret);
    }

    public static function isEnabled(): bool
    {
        return (bool) config('idc.egress_gateway.enabled', false)
            && trim((string) config('idc.internal_subsystem.secret', '')) !== '';
    }

    public static function fromConfig(): self
    {
        return new self(
            baseUrl: (string) config('idc.egress_gateway.base_url', 'http://127.0.0.1:8110'),
            secret: (string) config('idc.internal_subsystem.secret', ''),
            timeoutSeconds: max(2, (int) config('idc.egress_gateway.timeout', 30)),
            defaultMaxConcurrency: max(1, (int) config('idc.egress_gateway.max_concurrency', 32)),
        );
    }

    public function fetch(EgressFetchRequest $request): EgressFetchResponse
    {
        $httpTimeout = max($this->timeoutSeconds, (int) ceil($request->timeoutMs / 1000) + 5);
        $rawBody = json_encode($request->toPayload(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $decoded = $this->postSigned(self::ENDPOINT_FETCH, $rawBody, $httpTimeout);

        return EgressFetchResponse::fromArray($decoded);
    }

    /**
     * 并发扇出批量拉取，返回与入参严格保序的响应列表。
     *
     * @param  list<EgressFetchRequest>  $requests
     * @return list<EgressFetchResponse>
     */
    public function batchFetch(array $requests, ?int $maxConcurrency = null): array
    {
        if ($requests === []) {
            return [];
        }

        if (count($requests) > self::MAX_BATCH_SIZE) {
            throw new InvalidArgumentException(sprintf('单次批量出站请求不得超过 %d 条', self::MAX_BATCH_SIZE));
        }

        $effectiveMaxConcurrency = max(1, $maxConcurrency ?? $this->defaultMaxConcurrency);
        $maxItemTimeoutMs = 0;
        foreach ($requests as $item) {
            if ($item->timeoutMs > $maxItemTimeoutMs) {
                $maxItemTimeoutMs = $item->timeoutMs;
            }
        }
        $waves = (int) ceil(count($requests) / $effectiveMaxConcurrency);
        $httpTimeout = min(300, max($this->timeoutSeconds, ($waves * (int) ceil($maxItemTimeoutMs / 1000)) + 10));

        $payload = [
            'requests' => array_map(static fn (EgressFetchRequest $item): array => $item->toPayload(), $requests),
            'max_concurrency' => $effectiveMaxConcurrency,
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $decoded = $this->postSigned(self::ENDPOINT_BATCH_FETCH, $rawBody, $httpTimeout);
        $rawResults = $decoded['results'] ?? null;

        if (! is_array($rawResults) || count($rawResults) !== count($requests)) {
            throw new RuntimeException('Go 出站网关返回的批量响应结构异常');
        }

        $responses = [];
        foreach ($rawResults as $item) {
            if (! is_array($item)) {
                throw new RuntimeException('Go 出站网关返回的单项结果格式无效');
            }
            $responses[] = EgressFetchResponse::fromArray($item);
        }

        return $responses;
    }

    /**
     * @return array<string, mixed>
     */
    private function postSigned(string $path, string $rawBody, ?int $timeoutSeconds = null): array
    {
        $effectiveTimeout = $timeoutSeconds ?? $this->timeoutSeconds;
        $headers = array_merge([
            'Accept' => 'application/json',
        ], $this->signer->signHeaders('POST', $path, $rawBody));

        $response = Http::timeout($effectiveTimeout)
            ->connectTimeout(min(5, $effectiveTimeout))
            ->withOptions([
                'proxy' => '',
                'allow_redirects' => false,
            ])
            ->withHeaders($headers)
            ->withBody($rawBody, 'application/json')
            ->post($this->baseUrl.$path);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf('Go 出站网关调用失败（HTTP %d）', $response->status()));
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new RuntimeException('Go 出站网关返回非 JSON 响应');
        }

        return $decoded;
    }

    private function assertLoopbackBaseUrl(string $baseUrl): void
    {
        $parts = parse_url($baseUrl);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('Go 出站网关地址格式无效');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Go 出站网关协议仅允许 http 或 https');
        }

        if (! in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
            throw new InvalidArgumentException('Go 出站网关仅允许指向本机回环地址，已拒绝非环回配置');
        }

        $path = (string) ($parts['path'] ?? '');
        if (($path !== '' && $path !== '/') || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Go 出站网关基地址不得包含路径前缀、查询参数或凭据');
        }
    }
}
