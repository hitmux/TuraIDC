<?php

declare(strict_types=1);

namespace App\Support;

/** 日志与支付审计镜像只保留秘密指纹，业务字段原样保留。 */
final class SecretLogData
{
    private const FIELD = '(?:key|secret|password|passwd|pwd|passphrase|token|access[-_]?token|refresh[-_]?token|api[-_]?key|api[-_]?secret|app[-_]?key|app[-_]?secret|client[-_]?key|client[-_]?secret|private[-_]?key|merchant[-_]?key|secret[-_]?key|v[-_]?key|vaptcha[-_]?vkey|access[-_]?hash|now[-_]?jwt|recovery[-_]?codes?|two[-_]?factor[-_]?code|social[-_]?register[-_]?intent|code[-_]?verifier|social[-_]?exchange|attestation[-_]?object|otpauth[-_]?uri|totp|otp|cvv|session[-_]?id|set[-_]?cookie|jwt|credential|authorization|cookie|sign|signature)';

    private const METADATA = ['signature_version', 'sign_type', 'token_type', 'key_id', 'fingerprint_key_id', 'has_password', 'has_api_key', 'has_secret', 'credential_kind', 'provider_key', 'task_key'];

    private const PAIR_NAME_KEYS = ['key', 'name', 'field'];

    private const MARKER = '\[SECRET:(?:fingerprint-unavailable|hmac-sha256-v1:[a-zA-Z0-9._-]{1,32}:[a-f0-9]{16})\]';

    private const MAX_EXCEPTION_DEPTH = 5;

    private const MAX_TRACE_FRAMES = 20;

    public static function fingerprint(string $value, string $purpose): string
    {
        if (preg_match('/^'.self::MARKER.'$/D', $value) === 1) {
            return $value;
        }
        try {
            $key = (string) config('logging.fingerprint_key', '');
            $id = (string) config('logging.fingerprint_key_id', '');
        } catch (\Throwable) {
            return '[SECRET:fingerprint-unavailable]';
        }
        if (strlen($key) < 32 || preg_match('/^[a-zA-Z0-9._-]{1,32}$/D', $id) !== 1) {
            return '[SECRET:fingerprint-unavailable]';
        }

        return '[SECRET:hmac-sha256-v1:'.$id.':'.substr(hash_hmac('sha256', $purpose."\0".$value, $key), 0, 16).']';
    }

    public static function sanitize(mixed $value, ?string $field = null): mixed
    {
        if ($field !== null) {
            for ($index = 0; $index < 8 && rawurldecode($field) !== $field; $index++) {
                $field = rawurldecode($field);
            }
            if (rawurldecode($field) !== $field) {
                return self::fingerprint((string) json_encode($value), 'deeply-encoded-field');
            }
            $field = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $field) ?? $field;
        }
        if ($field !== null && ! in_array(strtolower($field), self::METADATA, true) && preg_match('/(?:^|[-_])'.self::FIELD.'(?:$|[-_])/i', $field) === 1) {
            return self::fingerprint(is_string($value) ? $value : (string) json_encode($value), 'field:'.strtolower($field));
        }
        if (is_array($value)) {
            $pairMeta = self::resolveSensitivePairMeta($value);
            foreach ($value as $key => $item) {
                if ($pairMeta !== null && $key === $pairMeta['meta_key']) {
                    $value[$key] = is_string($item) ? self::text($item) : self::sanitize($item);

                    continue;
                }

                if ($pairMeta !== null && $key === 'value') {
                    $value[$key] = self::fingerprint(
                        is_string($item) ? $item : (string) json_encode($item),
                        'kv:'.$pairMeta['normalized']
                    );

                    continue;
                }

                $value[$key] = self::sanitize($item, is_string($key) ? $key : null);
            }

            return $value;
        }
        if ($value instanceof \Throwable) {
            return self::exceptionContext($value);
        }
        if (is_object($value)) {
            return self::fingerprint($value::class, 'opaque-object');
        }

        return is_string($value) ? self::text($value) : $value;
    }

    /** @return array<string, mixed> */
    private static function exceptionContext(\Throwable $exception, int $depth = 1): array
    {
        $trace = $exception->getTrace();
        $locationFields = array_flip(['file', 'line', 'class', 'type', 'function']);
        $context = [
            'type' => $exception::class,
            'message' => self::text($exception->getMessage()),
            'file' => self::text($exception->getFile()),
            'line' => $exception->getLine(),
            'trace' => array_map(
                static fn (array $frame) => self::sanitize(array_intersect_key($frame, $locationFields)),
                array_slice($trace, 0, self::MAX_TRACE_FRAMES),
            ),
        ];
        if (count($trace) > self::MAX_TRACE_FRAMES) {
            $context['trace_truncated'] = true;
        }
        $previous = $exception->getPrevious();
        if ($previous !== null) {
            if ($depth < self::MAX_EXCEPTION_DEPTH) {
                $context['previous'] = self::exceptionContext($previous, $depth + 1);
            } else {
                $context['previous_truncated'] = true;
            }
        }

        return $context;
    }

    /**
     * 识别 {key|name|field, value} 键值对结构：当元数据键名归一化后命中敏感字段且不在 METADATA 白名单时，
     * 返回对应键名与小写归一化字段名，供调用方保留可读键名并将 value 指纹化。
     *
     * @param  array<mixed, mixed>  $value
     * @return array{meta_key: string, normalized: string}|null
     */
    private static function resolveSensitivePairMeta(array $value): ?array
    {
        if (! array_key_exists('value', $value)) {
            return null;
        }

        foreach (self::PAIR_NAME_KEYS as $metaKey) {
            if (! array_key_exists($metaKey, $value) || ! is_string($value[$metaKey])) {
                continue;
            }

            $raw = trim($value[$metaKey]);
            if ($raw === '') {
                continue;
            }

            $decoded = $raw;
            for ($index = 0; $index < 8 && rawurldecode($decoded) !== $decoded; $index++) {
                $decoded = rawurldecode($decoded);
            }
            // 超深 URL 编码（>8 轮仍可解码）按 fail-closed 将 value 指纹化
            if (rawurldecode($decoded) !== $decoded) {
                return [
                    'meta_key' => $metaKey,
                    'normalized' => 'deeply_encoded_kv',
                ];
            }

            // 防止将裸密钥（如 ['key' => 'sk_live_secret_12345', 'value' => 'foo']）误判为 KV 标签名导致明文泄露：
            // 仅当元数据值是标准配置字段标识符（小写/驼峰/点/连字符/下划线且不含长数字或超长随机段）时才视为标签名。
            if ($metaKey === 'key' && ! self::looksLikeConfigFieldIdentifier($decoded)) {
                continue;
            }

            $normalized = strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', str_replace('-', '_', $decoded)) ?? $decoded);

            if (in_array($normalized, self::METADATA, true)) {
                continue;
            }

            if (preg_match('/(?:^|[-_])'.self::FIELD.'(?:$|[-_])/i', $normalized) === 1) {
                return [
                    'meta_key' => $metaKey,
                    'normalized' => $normalized,
                ];
            }
        }

        return null;
    }

    private static function looksLikeConfigFieldIdentifier(string $value): bool
    {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{0,47}$/', $value) !== 1) {
            return false;
        }

        // 排除包含长数字尾段或 sk_/pk_/ghp_ 等常见密钥前缀的取值
        if (preg_match('/\d{4,}|^(?:sk|pk|ak|rk|ghp|gho|xoxb|xoxp|eyJ)[_-]/i', $value) === 1) {
            return false;
        }

        return true;
    }

    public static function text(string $text): string
    {
        // 先按原始 JSON 边界处理，避免解码值内的引号/分隔符后截断秘密。
        $decodedJson = json_decode($text, true);
        if (is_string($decodedJson)) {
            return self::text($decodedJson);
        }
        if (is_array($decodedJson)) {
            return (string) json_encode(self::sanitize($decodedJson), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (preg_match('/^\s*[\[{]\s*["\[{]/', $text) === 1) {
            return self::fingerprint($text, 'malformed-structured-message');
        }
        $original = $text;
        // 编码秘密报文作为整体留指纹，不在解码后猜测原始值边界。
        for ($index = 0; $index < 8; $index++) {
            $decoded = rawurldecode($text);
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }
        if (rawurldecode($text) !== $text || ($original !== $text && preg_match('/(?:^|[^a-zA-Z0-9])'.self::FIELD.'["\']?\s*[:=]/i', $text) === 1)) {
            return self::fingerprint($original, 'encoded-secret-message');
        }
        $text = preg_replace_callback('/([?&]'.self::FIELD.'=)([^&\s#]*)/i',
            static fn (array $match): string => $match[1].self::fingerprint($match[2], 'query-field'), $text) ?? '';
        $text = preg_replace_callback('/\bBearer\s+[^\s"\',;&]+/i',
            static fn (array $match): string => self::fingerprint($match[0], 'bearer'), $text) ?? '';

        return preg_replace_callback('/'.self::MARKER.'(*SKIP)(*F)|(?<![a-zA-Z0-9_])(["\']?'.self::FIELD.'["\']?\s*[:=]\s*)('.self::MARKER.'|"(?:\\\\.|[^"\\\\])*"|\'[^\']*\'|[^\r\n&,;\]}]+)/i',
            static fn (array $match): string => $match[1].self::fingerprint($match[2], 'text-field'), $text) ?? self::fingerprint($text, 'unparseable-text');
    }
}
