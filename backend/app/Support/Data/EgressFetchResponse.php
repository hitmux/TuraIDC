<?php

declare(strict_types=1);

namespace App\Support\Data;

/**
 * 同仓 Go `turaidc-edge egress-gateway` 返回的单条出站响应 DTO。
 */
final readonly class EgressFetchResponse
{
    /**
     * @param  array<string, list<string>>  $headers
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body,
        public int $durationMs,
        public string $error = '',
    ) {}

    /**
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw): self
    {
        $headers = [];
        $rawHeaders = $raw['headers'] ?? [];
        if (is_array($rawHeaders)) {
            foreach ($rawHeaders as $name => $values) {
                if (! is_string($name)) {
                    continue;
                }
                if (is_array($values)) {
                    $headers[$name] = array_values(array_map(static fn (mixed $v): string => (string) $v, $values));
                } elseif (is_scalar($values)) {
                    $headers[$name] = [(string) $values];
                }
            }
        }

        return new self(
            statusCode: (int) ($raw['status_code'] ?? 0),
            headers: $headers,
            body: (string) ($raw['body'] ?? ''),
            durationMs: (int) ($raw['duration_ms'] ?? 0),
            error: trim((string) ($raw['error'] ?? '')),
        );
    }

    public function successful(): bool
    {
        return $this->error === '' && $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        if (trim($this->body) === '') {
            return null;
        }

        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }
}
