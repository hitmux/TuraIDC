<?php

declare(strict_types=1);

namespace App\Support;

final class SensitiveDataSanitizer
{
    private const REDACTED = '[REDACTED]';

    private const PAIR_NAME_KEYS = ['key', 'name', 'field'];

    private const NON_SENSITIVE_METADATA_FIELDS = [
        'signature_version',
        'sign_type',
        'token_type',
        'key_id',
        'fingerprint_key_id',
        'has_password',
        'has_api_key',
        'has_secret',
        'credential_kind',
        'provider_key',
        'task_key',
    ];

    private const EXACT_SENSITIVE_FIELDS = [
        'password',
        'password_confirmation',
        'oldpassword',
        'newpassword',
        'confirmpassword',
        'token',
        'access_token',
        'verify_token',
        'code',
        'verify_code',
        'sms_code',
        'recovery_code',
        'recovery_codes',
        'two_factor_code',
        'old_code',
        'exchange_code',
        'social_exchange',
        'social_register_intent',
        'code_verifier',
        'attestation_object',
        'otpauth_uri',
        'analytics_head_code',
        'otp',
        'authorization',
        'cookie',
        'set_cookie',
        'secret',
        'jwt',
        'now_jwt',
        'nowjwt',
        'ticket',
        'email',
        'to_email',
        'mail',
        'recipient',
        'phone',
        'mobile',
        'telephone',
        'tel',
        'account',
        'username',
        'nickname',
        'qq',
        'wechat',
        'ip',
        'ip_address',
        'client_ip',
        'remote_addr',
        'device_id',
        'device',
        'user_agent',
        'client_id',
        'client_key',
        'clientkey',
        'client_secret',
        'api_key',
        'api_secret',
        'apisecret',
        'app_key',
        'appkey',
        'app_secret',
        'appsecret',
        'secret_key',
        'access_key',
        'access_hash',
        'accesshash',
        'accesskeyid',
        'accesskeysecret',
        'captcha_key',
        'captcha_output',
        'pass_token',
        'v_key',
        'vkey',
        'vaptcha_vkey',
        'knock',
        'dfu',
        'verification_key',
        'sms_access_key',
        'sms_secret_key',
        'geetest_captcha_key',
        'safeline_api_token',
        'cloudflare_api_token',
        'alipay_private_key',
        'alipay_public_key',
        'sign',
        'signature',
        'cert_no',
        'id_card',
        'idcard',
        'id_no',
        'id_card_number',
        'idcard_number',
        'bank_card',
        'bankcard',
        'card_no',
        'card',
        'address',
        'birthday',
        'real_name',
        'cert_name',
        'id_name',
        'image',
        'image_base64',
        'face_image',
        'front_base64',
        'back_base64',
    ];

    private const PARTIAL_SENSITIVE_FIELDS = [
        'password',
        '_token',
        'token_',
        '_secret',
        'secret_',
        '_key',
        'private_key',
        'public_key',
        'authorization',
        'signature',
        'captcha',
    ];

    private const TEXT_SENSITIVE_FIELDS = [
        'password',
        'token',
        'access_token',
        'verify_token',
        'secret',
        'recovery_code',
        'recovery_codes',
        'two_factor_code',
        'old_code',
        'social_exchange',
        'social_register_intent',
        'code_verifier',
        'attestation_object',
        'otpauth_uri',
        'analytics_head_code',
        'authorization',
        'cookie',
        'email',
        'recipient',
        'phone',
        'mobile',
        'telephone',
        'account',
        'username',
        'nickname',
        'qq',
        'wechat',
        'ip_address',
        'device_id',
        'client_id',
        'client_key',
        'client_secret',
        'api_key',
        'api_secret',
        'app_key',
        'app_secret',
        'secret_key',
        'access_key',
        'access_hash',
        'accesskeyid',
        'accesskeysecret',
        'captcha_key',
        'captcha_output',
        'pass_token',
        'v_key',
        'vkey',
        'vaptcha_vkey',
        'now_jwt',
        'jwt',
        'knock',
        'dfu',
        'verification_key',
        'sms_access_key',
        'sms_secret_key',
        'geetest_captcha_key',
        'safeline_api_token',
        'cloudflare_api_token',
        'alipay_private_key',
        'alipay_public_key',
        'sign',
        'signature',
        'cert_no',
        'id_card',
        'idcard',
        'id_no',
        'id_card_number',
        'idcard_number',
        'bank_card',
        'bankcard',
        'card_no',
        'card',
        'address',
        'birthday',
        'real_name',
        'cert_name',
        'id_name',
        'image',
        'image_base64',
        'face_image',
        'front_base64',
        'back_base64',
    ];

    public static function sanitize(mixed $value, ?string $field = null): mixed
    {
        if ($field !== null && self::isSensitiveField($field)) {
            return self::maskSensitiveValue($value);
        }

        if (is_array($value)) {
            $pairMetaKey = self::resolveSensitivePairMetaKey($value);
            $sanitized = [];

            foreach ($value as $key => $item) {
                if ($pairMetaKey !== null && $key === $pairMetaKey) {
                    $sanitized[$key] = is_string($item) ? self::sanitizeText($item) : self::sanitize($item);

                    continue;
                }

                if ($pairMetaKey !== null && $key === 'value') {
                    $sanitized[$key] = self::maskSensitiveValue($item);

                    continue;
                }

                $childField = is_string($key) ? $key : null;
                $sanitized[$key] = self::sanitize($item, $childField);
            }

            return $sanitized;
        }

        if (is_object($value)) {
            if ($value instanceof \JsonSerializable) {
                return self::sanitize($value->jsonSerialize(), $field);
            }

            if (method_exists($value, '__toString')) {
                return self::sanitize((string) $value, $field);
            }

            return '[OBJECT]';
        }

        if (is_string($value)) {
            return self::sanitizeText($value);
        }

        return $value;
    }

    public static function sanitizeText(string $text): string
    {
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return (string) json_encode(self::sanitize($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $sanitized = $text;

        $sanitized = preg_replace_callback('/(["\']?authorization["\']?\s*[=:]\s*)(?:"(?:\\\\.|[^"\\\\])*"|\'[^\']*\'|[^\r\n,;}&\]]+)/iu',
            static fn (array $match): string => $match[1].'"'.self::REDACTED.'"', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/=-]+/iu', 'Bearer "'.self::REDACTED.'"', $sanitized) ?? $sanitized;

        foreach (self::TEXT_SENSITIVE_FIELDS as $field) {
            $quotedField = implode('[-_]?', array_map(
                static fn (string $part): string => preg_quote($part, '/'),
                explode('_', $field)
            ));

            $patterns = [
                '/("'.$quotedField.'"\s*:\s*)"([^"]*)"/iu',
                "/('".$quotedField."'\\s*:\\s*)'([^']*)'/iu",
                '/('.$quotedField.'\s*[=:]\s*)([^,\s&}\]]+)/iu',
            ];

            foreach ($patterns as $pattern) {
                $sanitized = preg_replace($pattern, '$1"'.self::REDACTED.'"', $sanitized) ?? $sanitized;
            }
        }

        $sanitized = preg_replace(
            '/([?&](?:secret|token|access_token|refresh_token|code|code_verifier|social_exchange|app[-_]?key|app[-_]?secret|v[-_]?key|vaptcha[-_]?vkey|access[-_]?hash|now[-_]?jwt|jwt|api[-_]?secret|client[-_]?key)=)([^&\s#"\']+)/iu',
            '$1"'.self::REDACTED.'"',
            $sanitized
        ) ?? $sanitized;

        $sanitized = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '[REDACTED_EMAIL]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/(?<!\d)1[3-9]\d{9}(?!\d)/u', '[REDACTED_PHONE]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/u', '[REDACTED_IP]', $sanitized) ?? $sanitized;

        return $sanitized;
    }

    private static function resolveSensitivePairMetaKey(array $value): ?string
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
            if (rawurldecode($decoded) !== $decoded) {
                return $metaKey;
            }

            $normalized = self::normalizeFieldName($decoded);
            if ($normalized === '' || in_array($normalized, self::NON_SENSITIVE_METADATA_FIELDS, true)) {
                continue;
            }

            if (self::isSensitiveField($normalized)) {
                return $metaKey;
            }
        }

        return null;
    }

    private static function normalizeFieldName(string $field): string
    {
        return strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', str_replace('-', '_', trim($field))));
    }

    private static function isSensitiveField(string $field): bool
    {
        $normalized = self::normalizeFieldName($field);
        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::EXACT_SENSITIVE_FIELDS, true)) {
            return true;
        }

        foreach (self::PARTIAL_SENSITIVE_FIELDS as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private static function maskSensitiveValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value === '') {
            return '';
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_array($value)) {
            return self::REDACTED;
        }

        if (is_string($value)) {
            return self::REDACTED;
        }

        return self::REDACTED;
    }
}
