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
    /**
     * HTTP 插件使用相同准入及 cURL 连接固定，不跟随跳转或环境代理。
     *
     * @param  list<string>  $allowedHosts  显式允许解析到内网/保留地址的受信任 host 白名单（支持 *.example.com）
     * @return array<string, mixed>
     */
    public static function httpOptions(string $url, bool $httpsOnly = true, array $allowedHosts = []): array
    {
        if (! extension_loaded('curl')) {
            throw new BusinessException('安全外部请求需要 cURL 扩展', 50000);
        }

        $target = self::validate($url, httpsOnly: $httpsOnly, allowedHosts: $allowedHosts);

        return [
            'curl' => [CURLOPT_RESOLVE => $target['curl_resolve']],
            'allow_redirects' => false,
            'proxy' => '',
        ];
    }

    /**
     * 解析逗号分隔或数组形式的 host 白名单配置。
     *
     * @return list<string>
     */
    public static function parseAllowedHosts(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return [];
        }

        $hosts = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $entry = rtrim(strtolower(trim($entry)), '.');
            if ($entry === '') {
                continue;
            }

            $hosts[] = $entry;
        }

        return array_values(array_unique($hosts));
    }

    /**
     * 脱敏外部 URL，仅保留 scheme、host、port 与脱敏路径，避免日志泄露凭据或查询参数。
     */
    public static function maskUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return '[endpoint]';
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']).'://' : '';
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = ! empty($parts['path']) ? '/***' : '';

        return $scheme.$host.$port.$path;
    }

    /**
     * @param  list<string>  $allowedHosts  显式允许解析到内网/保留地址的受信任 host 白名单（支持 *.example.com）
     * @return array{url: string, host: string, port: int, addresses: list<string>, curl_resolve: list<string>}
     */
    public static function validate(string $url, bool $httpsOnly = true, array $allowedHosts = []): array
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new BusinessException('外部接口地址格式不正确', 42200);
        }

        $scheme = strtolower((string) $parts['scheme']);
        $urlHost = strtolower((string) $parts['host']);
        $host = str_starts_with($urlHost, '[') && str_ends_with($urlHost, ']')
            ? substr($urlHost, 1, -1)
            : $urlHost;
        if (($httpsOnly && $scheme !== 'https') || (! $httpsOnly && ! in_array($scheme, ['http', 'https'], true))) {
            throw new BusinessException('外部接口地址必须使用 HTTPS', 42200);
        }

        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new BusinessException('外部接口地址不允许携带用户凭据', 42200);
        }

        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        // cURL 可能把省略分段、八进制或十六进制写法识别为 IP 字面量；尾随点域名亦一并拒绝以与白名单规范对齐。
        if (! $isIp && (str_ends_with($host, '.')
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || preg_match('/\A(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+)){0,3}\.?\z/', $host))) {
            throw new BusinessException('外部接口主机名无效', 42200);
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1) {
            throw new BusinessException('外部接口端口无效', 42200);
        }

        $addresses = $isIp ? [$host] : self::resolveAddresses($host);
        if ($addresses === []) {
            throw new BusinessException('无法解析外部接口地址', 42200);
        }

        $skipPublicIpCheck = self::isExplicitlyAllowedHost($host, $allowedHosts);
        if (! $skipPublicIpCheck) {
            foreach ($addresses as $address) {
                if (! PublicIpPolicy::allows($address)) {
                    throw new BusinessException('外部接口地址禁止解析到内网或保留地址', 42200);
                }
            }
        }

        return [
            'url' => $url,
            'host' => $host,
            'port' => $port,
            'addresses' => $addresses,
            'curl_resolve' => $isIp ? [] : self::curlResolveForValidatedAddresses($host, $port, $addresses),
        ];
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private static function isExplicitlyAllowedHost(string $host, array $allowedHosts): bool
    {
        if ($allowedHosts === []) {
            return false;
        }

        $normalizedHost = rtrim(strtolower(trim($host, '[]')), '.');
        foreach ($allowedHosts as $pattern) {
            $normalizedPattern = rtrim(strtolower(trim($pattern, '[]')), '.');
            if ($normalizedPattern === '') {
                continue;
            }
            if ($normalizedPattern === $normalizedHost) {
                return true;
            }
            if (str_starts_with($normalizedPattern, '*.')) {
                $suffix = substr($normalizedPattern, 1);
                if ($normalizedHost !== substr($suffix, 1) && str_ends_with($normalizedHost, $suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 按 PHP 进程实际使用的 libcurl 生成地址固定规则。
     *
     * @param  list<string>  $addresses  调用方已校验的公网 IP
     * @return list<string>
     */
    public static function curlResolveForValidatedAddresses(string $host, int $port, array $addresses): array
    {
        if (! extension_loaded('curl')) {
            throw new BusinessException('安全外部请求需要 cURL 扩展', 50000);
        }

        $curl = curl_version();
        $version = $curl['version_number'];
        if (($curl['features'] & CURL_VERSION_IPV6) === 0) {
            $addresses = array_values(array_filter($addresses, static fn (string $address): bool => ! str_contains($address, ':')));
        }
        if ($addresses === []) {
            throw new BusinessException('没有当前 cURL 支持的外部接口地址', 42200);
        }

        // 7.59.0 以前会忽略逗号分隔的规则。旧版只固定首个受支持的地址。
        if ($version < 0x073B00) {
            $addresses = [$addresses[0]];
        }
        if ($version >= 0x073900) {
            $addresses = array_map(static fn (string $address): string => str_contains($address, ':') ? '['.$address.']' : $address, $addresses);
        }

        // 同一主机和端口的地址必须放在一条规则内。
        return [$host.':'.$port.':'.implode(',', $addresses)];
    }

    /**
     * 测试域名只在 fake HTTP 客户端场景绕过真实 DNS；生产路径不会走该分支。
     *
     * @return list<string>
     */
    private static function resolveAddresses(string $host): array
    {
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
