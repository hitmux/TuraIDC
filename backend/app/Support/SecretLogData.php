<?php

declare(strict_types=1);

namespace App\Support;

/** 日志与支付审计镜像只保留秘密指纹，业务字段原样保留。 */
final class SecretLogData
{
    private const FIELD = '(?:key|secret|password|passwd|pwd|token|access[-_]?token|refresh[-_]?token|api[-_]?key|client[-_]?secret|private[-_]?key|merchant[-_]?key|secret[-_]?key|recovery[-_]?code|social[-_]?register[-_]?intent|authorization|cookie|sign|signature)';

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
        $metadata = ['signature_version', 'sign_type', 'token_type', 'key_id', 'fingerprint_key_id', 'has_password', 'has_api_key', 'has_secret', 'credential_kind', 'provider_key', 'task_key'];
        if ($field !== null && ! in_array(strtolower($field), $metadata, true) && preg_match('/(?:^|[-_])'.self::FIELD.'(?:$|[-_])/i', $field) === 1) {
            return self::fingerprint(is_string($value) ? $value : (string) json_encode($value), 'field:'.strtolower($field));
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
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
