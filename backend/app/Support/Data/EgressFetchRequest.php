<?php

declare(strict_types=1);

namespace App\Support\Data;

use InvalidArgumentException;

/**
 * 发往同仓 Go `turaidc-edge egress-gateway` 的单条出站请求 DTO。
 */
final readonly class EgressFetchRequest
{
    public string $method;

    public string $url;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $method,
        string $url,
        public array $headers = [],
        public string $body = '',
        public int $timeoutMs = 15000,
    ) {
        $normalizedMethod = strtoupper(trim($method));
        if (! in_array($normalizedMethod, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
            throw new InvalidArgumentException('不支持的出站 HTTP 方法：'.$method);
        }

        $normalizedUrl = trim($url);
        if ($normalizedUrl === '' || ! str_starts_with(strtolower($normalizedUrl), 'https://')) {
            throw new InvalidArgumentException('安全出站请求仅允许 https:// 目标地址');
        }

        $parsed = parse_url($normalizedUrl);
        if (! is_array($parsed) || trim((string) ($parsed['host'] ?? '')) === '') {
            throw new InvalidArgumentException('安全出站请求目标地址格式无效');
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            throw new InvalidArgumentException('安全出站请求禁止在 URL 中内嵌凭据（userinfo）');
        }

        if ($this->timeoutMs <= 0 || $this->timeoutMs > 60000) {
            throw new InvalidArgumentException('出站请求超时时间必须在 1~60000 毫秒范围内');
        }

        $this->method = $normalizedMethod;
        $this->url = $normalizedUrl;
    }

    /**
     * 转为 Go `egressgateway.FetchRequest` 契约数组（强制禁止自动重定向）。
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'method' => $this->method,
            'url' => $this->url,
            'timeout_ms' => $this->timeoutMs,
            'follow_redirects' => false,
        ];

        if ($this->headers !== []) {
            $payload['headers'] = $this->headers;
        }

        if ($this->body !== '') {
            if (! mb_check_encoding($this->body, 'UTF-8')) {
                $payload['body'] = base64_encode($this->body);
                $payload['body_encoding'] = 'base64';
            } else {
                $payload['body'] = $this->body;
            }
        }

        return $payload;
    }
}
