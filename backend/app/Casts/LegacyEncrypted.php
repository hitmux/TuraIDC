<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

class LegacyEncrypted implements CastsAttributes
{
    /**
     * @var array<string, int|null>
     */
    private static array $columnLengthCache = [];

    public function get($model, string $key, $value, array $attributes): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (DecryptException $exception) {
            // 仅兼容未加密的历史明文（如旧版 id_card）；若值本身符合 Laravel 加密信封结构
            // （含字符串键 iv/value/mac），说明密文损坏或 APP_KEY 不匹配，必须 fail-closed 重抛。
            if (self::looksLikeEncryptedPayload((string) $value)) {
                throw $exception;
            }

            return (string) $value;
        }
    }

    public static function looksLikeEncryptedPayload(string $value): bool
    {
        $decoded = base64_decode($value, true);
        if (! is_string($decoded) || $decoded === '') {
            return false;
        }

        $payload = json_decode($decoded, true);
        if (! is_array($payload)) {
            return false;
        }

        return is_string($payload['iv'] ?? null)
            && is_string($payload['value'] ?? null)
            && is_string($payload['mac'] ?? null);
    }

    public function set($model, string $key, $value, array $attributes): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $plain = (string) $value;
        $encrypted = Crypt::encryptString($plain);
        $columnLength = $this->resolveColumnLength($model, $key);

        // 原本此处在密文超长时静默回退明文，会造成敏感数据以明文写库。
        // 明确拒绝：宁可让写入报错暴露问题，也不允许悄悄降级明文存储。
        // 运维侧需确保目标列足够宽（建议 >= 512 以容纳未来加密输出变长）。
        if ($columnLength !== null && strlen($encrypted) > $columnLength) {
            throw new \RuntimeException(sprintf(
                '%s: 密文长度 %d 超过 %s.%s 列长度 %d，拒绝回退明文。'
                .'请扩大列宽（建议 varchar(512)）或调整加密策略。',
                class_basename(static::class),
                strlen($encrypted),
                is_object($model) && method_exists($model, 'getTable') ? $model->getTable() : 'unknown',
                $key,
                $columnLength,
            ));
        }

        return $encrypted;
    }

    protected function resolveColumnLength(mixed $model, string $key): ?int
    {
        if (! is_object($model) || ! method_exists($model, 'getTable')) {
            return null;
        }

        $connectionName = method_exists($model, 'getConnectionName')
            ? ($model->getConnectionName() ?: config('database.default'))
            : config('database.default');
        $table = (string) $model->getTable();
        $cacheKey = "{$connectionName}:{$table}:{$key}";

        if (array_key_exists($cacheKey, self::$columnLengthCache)) {
            return self::$columnLengthCache[$cacheKey];
        }

        try {
            $columns = Schema::connection($connectionName)->getColumns($table);
            $type = '';

            foreach ($columns as $column) {
                if (strtolower((string) ($column['name'] ?? '')) !== strtolower($key)) {
                    continue;
                }

                $type = (string) ($column['type'] ?? '');

                break;
            }

            if (preg_match('/^(?:var)?char\((\d+)\)/i', $type, $matches) === 1) {
                return self::$columnLengthCache[$cacheKey] = (int) $matches[1];
            }

            if (str_starts_with(strtolower($type), 'text')) {
                return self::$columnLengthCache[$cacheKey] = 65535;
            }
        } catch (\Throwable) {
            return self::$columnLengthCache[$cacheKey] = null;
        }

        return self::$columnLengthCache[$cacheKey] = null;
    }
}
