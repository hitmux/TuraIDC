<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SecretLogData;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $sent_at
 */
class MessageLog extends Model
{
    protected $fillable = [
        'channel',
        'plugin_id',
        'driver_key',
        'trace_id',
        'recipient',
        'template_code',
        'subject',
        'content',
        'params_json',
        'provider',
        'request_id',
        'status',
        'error_msg',
        'sent_at',
        'origin_type',
        'origin_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            $raw = $log->getAttributes();
            foreach (['subject', 'content', 'error_msg', 'params_json'] as $field) {
                if (array_key_exists($field, $raw)) {
                    $log->setAttribute($field, $log->getAttribute($field));
                }
            }
        });
    }

    public static function isVerificationTemplate(?string $template, ?string $origin = null): bool
    {
        return $origin === 'sms_verify' || in_array($template, ['100001', 'aliyun_verify_code'], true);
    }

    public static function redactVerificationText(string $text, string $code = ''): string
    {
        if ($code !== '' && ! str_starts_with($code, '[SECRET:')) {
            return str_replace($code, SecretLogData::fingerprint($code, 'verification-code'), $text);
        }

        // 旧邮件日志只存渲染正文，当时没有单独记录验证码参数。
        return preg_replace_callback('/\[SECRET:[^\]]+\](*SKIP)(*F)|(?<![0-9])[0-9]{6}(?![0-9])/',
            static fn (array $match): string => SecretLogData::fingerprint($match[0], 'verification-code'), $text) ?? '';
    }

    protected function content(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes): ?string => $this->verificationText($value, $attributes));
    }

    protected function subject(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes): ?string => $this->verificationText($value, $attributes));
    }

    protected function errorMsg(): Attribute
    {
        return Attribute::get(fn (?string $value, array $attributes): ?string => $value === null
            ? null
            : SecretLogData::text((string) $this->verificationText($value, $attributes)));
    }

    protected function paramsJson(): Attribute
    {
        return Attribute::get(function (?string $value, array $attributes): ?array {
            if ($value === null) {
                return null;
            }

            $params = (array) json_decode($value, true);
            if ($this->isVerificationLog($attributes) && array_key_exists('code', $params)) {
                $params['code'] = SecretLogData::fingerprint((string) $params['code'], 'verification-code');
            }

            return SecretLogData::sanitize($params);
        });
    }

    private function verificationText(?string $value, array $attributes): ?string
    {
        if ($value === null || ! $this->isVerificationLog($attributes)) {
            return $value;
        }

        $params = json_decode((string) ($attributes['params_json'] ?? ''), true);

        return self::redactVerificationText($value, (string) ($params['code'] ?? ''));
    }

    private function isVerificationLog(array $attributes): bool
    {
        return self::isVerificationTemplate($attributes['template_code'] ?? null, $attributes['origin_type'] ?? null);
    }

    protected function casts(): array
    {
        return [
            'params_json' => 'array',
            'sent_at' => 'datetime',
            'plugin_id' => 'integer',
        ];
    }
}
