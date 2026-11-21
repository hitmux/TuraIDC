<?php

declare(strict_types=1);

namespace App\Support;

/** 外部 HTTP 与 VNC 共用地址分类；调用方仍须固定实际连接 IP。 */
final class PublicIpPolicy
{
    public static function allows(string $ip): bool
    {
        $packed = @inet_pton(trim($ip, '[] '));
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && (str_starts_with($packed, str_repeat("\0", 12))
            || str_starts_with($packed, str_repeat("\0", 10)."\xff\xff"))) {
            $packed = substr($packed, 12);
        }

        $blocked = strlen($packed) === 4
            ? ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
                '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
                '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
                '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']
            : ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

        // IPv6 仅接受全局单播，排除本地、链路、转换、组播和未分配地址。
        if (strlen($packed) === 16 && ! self::inNetwork($packed, '2000::/3')) {
            return false;
        }

        foreach ($blocked as $network) {
            if (self::inNetwork($packed, $network)) {
                return false;
            }
        }

        return true;
    }

    private static function inNetwork(string $packed, string $network): bool
    {
        [$base, $bits] = explode('/', $network);
        $prefix = (int) $bits;
        $bytes = intdiv($prefix, 8);
        $rest = $prefix % 8;
        $basePacked = inet_pton($base);

        return $basePacked !== false && strlen($packed) === strlen($basePacked)
            && substr($packed, 0, $bytes) === substr($basePacked, 0, $bytes)
            && ($rest === 0 || ((ord($packed[$bytes]) ^ ord($basePacked[$bytes])) & (0xFF << (8 - $rest))) === 0);
    }
}
