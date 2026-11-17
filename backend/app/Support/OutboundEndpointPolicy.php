<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\BusinessException;

/**
 * 统一校验服务端发起的外部 HTTP endpoint。
 *
 * 校验结果包含实际解析到的地址，调用方必须把这些地址 pin 到连接层，
 * 不能在校验后再次按 hostname 解析，否则 DNS rebinding 仍可绕过检查。
 */
final class OutboundEndpointPolicy
{
    /** HTTP 插件使用相同准入及 cURL 连接固定，不跟随跳转或环境代理。 */
    public static function httpOptions(string $url): array
    {
        $target = self::validate($url, httpsOnly: false);
        if (! extension_loaded('curl')) {
            throw new BusinessException('安全外部请求需要 cURL 扩展', 50000);
        }

        return [
            'curl' => [CURLOPT_RESOLVE => $target['curl_resolve']],
            'allow_redirects' => false,
            'proxy' => '',
        ];
    }

    /**
     * @return array{url: string, host: string, port: int, addresses: list<string>, curl_resolve: list<string>}
     */
    public static function validate(string $url, bool $httpsOnly = true): array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new BusinessException('外部接口地址格式不正确', 42200);
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host'], '[] '));
        if (($httpsOnly && $scheme !== 'https') || (! $httpsOnly && ! in_array($scheme, ['http', 'https'], true))) {
            throw new BusinessException('外部接口地址必须使用 HTTPS', 42200);
        }

        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new BusinessException('外部接口地址不允许携带用户凭据', 42200);
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1) {
            throw new BusinessException('外部接口端口无效', 42200);
        }

        $addresses = self::resolveAddresses($host);
        if ($addresses === []) {
            throw new BusinessException('无法解析外部接口地址', 42200);
        }

        foreach ($addresses as $address) {
            if (! PublicIpPolicy::allows($address)) {
                throw new BusinessException('外部接口地址禁止解析到内网或保留地址', 42200);
            }
        }

        $resolve = [];
        foreach ($addresses as $address) {
            $resolveAddress = str_contains($address, ':') ? '['.$address.']' : $address;
            $resolve[] = $host.':'.$port.':'.$resolveAddress;
        }

        return [
            'url' => $url,
            'host' => $host,
            'port' => $port,
            'addresses' => $addresses,
            'curl_resolve' => $resolve,
        ];
    }

    /**
     * 测试域名只在 fake HTTP 客户端场景绕过真实 DNS；生产路径不会走该分支。
     *
     * @return list<string>
     */
    private static function resolveAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        if (app()->environment('testing') && str_ends_with($host, '.test')) {
            return ['8.8.8.8'];
        }

        $addresses = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    $address = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
                    if ($address !== '') {
                        $addresses[] = $address;
                    }
                }
            }
        }

        if ($addresses === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $addresses = array_map('strval', $fallback);
            }
        }

        return array_values(array_unique(array_filter($addresses, static fn (string $address): bool => $address !== '')));
    }
}
