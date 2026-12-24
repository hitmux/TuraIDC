<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Support\Facades\Crypt;

/**
 * 严格加密 Cast（fail-closed）。
 *
 * 仅对 null 与空串返回空串，其余任意非空值都必须能被当前密钥解密；
 * 解密失败时直接抛出 DecryptException，绝不静默回退原始密文，
 * 防止密钥轮换异常或密文损坏时把密文当明文使用或外发给上游服务。
 */
class StrictEncrypted extends LegacyEncrypted
{
    public function get($model, string $key, $value, array $attributes): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return Crypt::decryptString((string) $value);
    }
}
