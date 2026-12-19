<?php

declare(strict_types=1);

namespace App\Support;

/**
 * API 密钥 IP 白名单匹配。
 *
 * 支持两种条目形态：
 *  - 精确 IP：`203.0.113.10`、`2001:db8::1`（IPv6 十六进制大小写不敏感）
 *  - CIDR 网段：`203.0.113.0/24`、`2001:db8::/32`
 *
 * 统一走 inet_pton 的二进制比较，不依赖字符串前缀，IPv4 与 IPv6 按地址族
 * 分别匹配；条目非法或地址族不一致时视为不匹配，绝不放行。
 */
final class IpAllowlistMatcher
{
    public static function normalizeIp(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));

        return $packed === false ? null : inet_ntop(self::unmap($packed));
    }

    private static function unmap(string $packed): string
    {
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            return substr($packed, 12);
        }

        return $packed;
    }

    public static function matchesAny(string $ip, array $entries): bool
    {
        foreach ($entries as $entry) {
            if (self::matches($ip, (string) $entry)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $ip, string $entry): bool
    {
        $ip = trim($ip);
        $entry = trim($entry);
        if ($ip === '' || $entry === '') {
            return false;
        }

        if (! str_contains($entry, '/')) {
            $ipBin = @inet_pton($ip);
            $entryBin = @inet_pton($entry);

            return $ipBin !== false && $entryBin !== false && self::unmap($ipBin) === self::unmap($entryBin);
        }

        [$subnet, $bitsRaw] = explode('/', $entry, 2);
        if (! preg_match('/\A[0-9]+\z/', $bitsRaw)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton(trim($subnet));

        if ($ipBin === false || $subnetBin === false) {
            return false;
        }

        $bits = (int) $bitsRaw;
        if ($bits > strlen($subnetBin) * 8) {
            return false;
        }

        $unmappedSubnet = self::unmap($subnetBin);
        if ($bits >= 96 && $unmappedSubnet !== $subnetBin) {
            $subnetBin = $unmappedSubnet;
            $bits -= 96;
        }
        if (strlen($subnetBin) === 4) {
            $ipBin = self::unmap($ipBin);
        }
        if (strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        $restBits = $bits % 8;
        if ($restBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $restBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }
}
