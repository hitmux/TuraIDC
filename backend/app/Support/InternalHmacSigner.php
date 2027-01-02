<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * PHP 控制面与同仓 Go 子系统（turaidc-edge）共享的内部 HMAC-SHA256 签名器。
 *
 * 安全铁律：
 * - 空密钥构造即拒绝（fail-closed），禁止以空串降级签发或校验；
 * - 固定使用 HMAC-SHA256，比对强制走 hash_equals()；
 * - 签名原文绑定 HTTP Method、Path、Unix Timestamp、Nonce 与 Body SHA-256，
 *   配合时钟偏差窗口防止请求篡改与重放。
 */
final readonly class InternalHmacSigner
{
    public const HEADER_TIMESTAMP = 'X-TuraIDC-Timestamp';

    public const HEADER_NONCE = 'X-TuraIDC-Nonce';

    public const HEADER_SIGNATURE = 'X-TuraIDC-Signature';

    public const HEADER_BODY_SHA256 = 'X-TuraIDC-Body-SHA256';

    public const DEFAULT_MAX_SKEW_SECONDS = 60;

    private SecretSigner $signer;

    public function __construct(
        #[SensitiveParameter]
        string $secret,
    ) {
        $normalized = trim($secret);
        if ($normalized === '') {
            throw new InvalidArgumentException('内部子系统通信密钥未配置，已拒绝服务');
        }

        $this->signer = new SecretSigner($normalized, 'sha256');
    }

    /**
     * 生成与 Go `pkg/internalauth` 逐字节一致的签名原文。
     */
    public static function canonicalPayload(
        string $method,
        string $path,
        int $timestamp,
        string $nonce,
        string $rawBody = '',
    ): string {
        $normalizedMethod = strtoupper(trim($method));
        $normalizedPath = '/'.ltrim(trim($path), '/');
        if ($normalizedPath !== '/') {
            $normalizedPath = rtrim($normalizedPath, '/');
        }
        $bodyHash = hash('sha256', $rawBody);

        return implode("\n", [
            $normalizedMethod,
            $normalizedPath,
            (string) $timestamp,
            trim($nonce),
            $bodyHash,
        ]);
    }

    public function sign(
        string $method,
        string $path,
        int $timestamp,
        string $nonce,
        string $rawBody = '',
    ): string {
        $payload = self::canonicalPayload($method, $path, $timestamp, $nonce, $rawBody);

        return $this->signer->signHex($payload);
    }

    /**
     * @return array<string, string>
     */
    public function signHeaders(
        string $method,
        string $path,
        string $rawBody = '',
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        $ts = $timestamp ?? time();
        $resolvedNonce = $nonce !== null && trim($nonce) !== ''
            ? trim($nonce)
            : bin2hex(random_bytes(16));

        return [
            self::HEADER_TIMESTAMP => (string) $ts,
            self::HEADER_NONCE => $resolvedNonce,
            self::HEADER_BODY_SHA256 => hash('sha256', $rawBody),
            self::HEADER_SIGNATURE => $this->sign($method, $path, $ts, $resolvedNonce, $rawBody),
        ];
    }

    public function verify(
        string $method,
        string $path,
        string $rawBody,
        string $timestampHeader,
        string $nonceHeader,
        string $signatureHeader,
        ?int $now = null,
        int $maxSkewSeconds = self::DEFAULT_MAX_SKEW_SECONDS,
    ): bool {
        $tsText = trim($timestampHeader);
        $nonce = trim($nonceHeader);
        $signature = strtolower(trim($signatureHeader));

        if ($tsText === '' || ! ctype_digit($tsText) || $nonce === '' || strlen($nonce) < 8 || strlen($nonce) > 128) {
            return false;
        }

        if (preg_match('/\A[a-f0-9]{64}\z/', $signature) !== 1) {
            return false;
        }

        $timestamp = (int) $tsText;
        $currentTime = $now ?? time();
        if (abs($currentTime - $timestamp) > max(1, $maxSkewSeconds)) {
            return false;
        }

        $expected = $this->sign($method, $path, $timestamp, $nonce, $rawBody);

        return hash_equals($expected, $signature);
    }
}
