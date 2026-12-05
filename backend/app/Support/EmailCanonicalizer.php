<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 邮箱归一化与防马甲规范化工具。
 *
 * 吸收生产实战方案：
 * - 统一小写、去首尾空白、剥离域尾点号与本地部外层双引号；
 * - IDN 域名尽量转为 ASCII Punycode（防止同形字符绕过）；
 * - googlemail.com 统一映射为 gmail.com；
 * - 生成用于永久封禁与防马甲去重的 canonical 邮箱：
 *   - 剥离 +tag 子地址（所有域名统一收口）；
 *   - 对 gmail.com 移除本地部全部点号（a.b+1@googlemail.com -> ab@gmail.com）。
 */
final class EmailCanonicalizer
{
    public static function normalize(?string $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }

        $trimmed = trim($email, " \t\n\r\0\x0B");
        if ($trimmed === '' || strlen($trimmed) > 254) {
            return null;
        }

        $separator = strrpos($trimmed, '@');
        if ($separator === false || $separator === 0 || $separator === strlen($trimmed) - 1) {
            return null;
        }

        $local = mb_strtolower(substr($trimmed, 0, $separator));
        $domain = self::normalizeDomain(substr($trimmed, $separator + 1));

        if ($local === '' || $domain === null) {
            return null;
        }

        if (strlen($local) >= 2 && $local[0] === '"' && $local[strlen($local) - 1] === '"') {
            $local = substr($local, 1, -1);
        }

        if ($local === '') {
            return null;
        }

        return $local.'@'.$domain;
    }

    /**
     * 规范化邮箱（用于永久黑名单匹配与 Gmail 同源防马甲）。
     */
    public static function canonical(?string $email): ?string
    {
        $normalized = self::normalize($email);
        if ($normalized === null) {
            return null;
        }

        $separator = strrpos($normalized, '@');
        if ($separator === false) {
            return null;
        }

        $local = substr($normalized, 0, $separator);
        $domain = substr($normalized, $separator + 1);

        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }

        $plus = strpos($local, '+');
        if ($plus !== false) {
            $local = substr($local, 0, $plus);
        }

        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }

        if ($local === '') {
            return null;
        }

        return $local.'@'.$domain;
    }

    public static function normalizeDomain(?string $domain): ?string
    {
        if (! is_string($domain)) {
            return null;
        }

        $cleaned = ltrim(rtrim(mb_strtolower(trim($domain)), '.'), '@');
        if ($cleaned === '' || strlen($cleaned) > 191 || str_contains($cleaned, ' ') || str_contains($cleaned, '@')) {
            return null;
        }

        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7E]/', $cleaned) === 1) {
            $ascii = @idn_to_ascii($cleaned, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $cleaned = strtolower($ascii);
            }
        }

        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $cleaned)) {
            return null;
        }

        return $cleaned;
    }

    public static function extractDomain(?string $email): ?string
    {
        $normalized = self::normalize($email);
        if ($normalized === null) {
            return null;
        }

        $separator = strrpos($normalized, '@');
        if ($separator === false) {
            return null;
        }

        return substr($normalized, $separator + 1);
    }

    /**
     * 返回当前域名及其父级可注册域候选（供整域黑名单逐级匹配）。
     * 例如 a.b.tempmail.com -> ['a.b.tempmail.com', 'b.tempmail.com', 'tempmail.com']。
     *
     * @return list<string>
     */
    public static function domainHierarchy(?string $domain): array
    {
        $normalized = self::normalizeDomain($domain);
        if ($normalized === null) {
            return [];
        }

        $parts = explode('.', $normalized);
        $count = count($parts);
        $result = [$normalized];

        for ($i = 1; $i <= $count - 2; $i++) {
            $result[] = implode('.', array_slice($parts, $i));
        }

        return $result;
    }

    public static function hasPlusAlias(string $email): bool
    {
        $separator = strrpos($email, '@');
        if ($separator === false) {
            return false;
        }

        return str_contains(substr($email, 0, $separator), '+');
    }

    public static function hasLocalDot(string $email): bool
    {
        $separator = strrpos($email, '@');
        if ($separator === false) {
            return false;
        }

        return str_contains(substr($email, 0, $separator), '.');
    }

    public static function hasQuotedLocal(string $email): bool
    {
        $separator = strrpos($email, '@');
        if ($separator === false) {
            return false;
        }

        return str_contains(substr($email, 0, $separator), '"');
    }
}
