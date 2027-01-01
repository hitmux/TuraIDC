<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Auth\Contracts\LegacyPasswordVerifier as LegacyPasswordVerifierContract;

/**
 * 智简魔方 / ThinkCMF 旧站客户密码透明验证器（`###` + 双重 MD5）。
 *
 * 仅在配置了 `ZJMF_LEGACY_PASSWORD_AUTHCODE` 且数据库存量哈希匹配 `###` + 32 位十六进制时介入；
 * 验证成功后将 `$needsPasswordRehash` 置为 true，由 AuthService 在同一事务内自动升级为 bcrypt。
 * 过渡期结束后清空该环境变量即可彻底关闭旧算法验证。
 */
final class ZjmfLegacyPasswordVerifier implements LegacyPasswordVerifierContract
{
    public function verify(
        #[\SensitiveParameter] string $plaintext,
        #[\SensitiveParameter] string $stored,
        bool &$needsPasswordRehash = false,
    ): ?bool {
        $authCode = (string) config('security_access.legacy_password.zjmf_authcode', '');
        if ($authCode === '') {
            return null;
        }

        if (preg_match('/^###[0-9a-f]{32}$/i', $stored) !== 1) {
            return null;
        }

        $expected = '###'.md5(md5($authCode.$plaintext));
        if (! hash_equals(strtolower($stored), $expected)) {
            return false;
        }

        $needsPasswordRehash = true;

        return true;
    }
}
