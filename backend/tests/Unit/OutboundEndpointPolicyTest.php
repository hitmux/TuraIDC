<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Support\OutboundEndpointPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

final class OutboundEndpointPolicyTest extends TestCase
{
    public function test_private_and_metadata_targets_are_rejected(): void
    {
        foreach (['https://127.0.0.1/callback', 'https://10.0.0.5/callback', 'https://169.254.169.254/latest', 'https://100.64.0.1/', 'https://192.0.2.1/', 'https://198.18.0.1/', 'https://224.0.0.1/', 'https://[ff02::1]/', 'https://[2001:db8::1]/', 'https://[::ffff:127.0.0.1]/'] as $url) {
            try {
                OutboundEndpointPolicy::validate($url);
                $this->fail('private endpoint was accepted: '.$url);
            } catch (BusinessException $exception) {
                $this->assertSame(42200, $exception->getErrorCode());
            }
        }
    }

    public function test_http_and_userinfo_targets_are_rejected(): void
    {
        $this->expectException(BusinessException::class);
        OutboundEndpointPolicy::validate('http://user:pass@example.test/callback');
    }

    public function test_test_endpoint_returns_a_resolve_pin_for_fake_requests(): void
    {
        $result = OutboundEndpointPolicy::validate('https://panel.example.test/callback');

        $this->assertSame('panel.example.test', $result['host']);
        $this->assertSame(443, $result['port']);
        $this->assertSame(['panel.example.test:443:8.8.8.8'], $result['curl_resolve']);
    }

    public function test_http_options_defaults_to_https_only_and_allows_explicit_http_opt_in(): void
    {
        $url = 'http://panel.example.test:8080/callback';
        $options = OutboundEndpointPolicy::httpOptions($url, httpsOnly: false);

        $this->assertSame(['panel.example.test:8080:8.8.8.8'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);

        $httpsOptions = OutboundEndpointPolicy::httpOptions('https://panel.example.test:8443/callback');
        $this->assertSame(['panel.example.test:8443:8.8.8.8'], $httpsOptions['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($httpsOptions['allow_redirects']);
        $this->assertSame('', $httpsOptions['proxy']);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('HTTPS');
        OutboundEndpointPolicy::httpOptions($url);
    }

    public function test_public_ip_literal_does_not_require_a_dns_pin(): void
    {
        $result = OutboundEndpointPolicy::validate('https://[2606:4700:4700::1111]:8443/callback');

        $this->assertSame(['2606:4700:4700::1111'], $result['addresses']);
        $this->assertSame([], $result['curl_resolve']);
    }

    #[DataProvider('noncanonicalHosts')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_noncanonical_host_is_refused_before_resolution(string $host): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointDns.php';

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('外部接口主机名无效');
        OutboundEndpointPolicy::validate('https://'.$host.'/callback');
    }

    public static function noncanonicalHosts(): array
    {
        return [
            '主机名含空格' => ['invalid host.example.test'],
            '单段十进制' => ['134744072'],
            '省略分段' => ['8.526344'],
            '八进制分段' => ['010.010.010.010'],
            '十六进制' => ['0x08080808'],
            '混合进制' => ['0x08.8.0x08.010'],
            '带根标签的数值形式' => ['8.8.8.8.'],
            '尾随点域名' => ['example.test.'],
        ];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_dns_labels_can_start_with_a_digit(): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointDns.php';

        $result = OutboundEndpointPolicy::validate('https://2panel.3example/callback');

        $this->assertSame(['8.8.8.8'], $result['addresses']);
        $this->assertSame(['2panel.3example:443:8.8.8.8'], $result['curl_resolve']);
    }

    #[DataProvider('curlVersions')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_http_options_use_a_pin_supported_by_the_linked_libcurl(int $version, string $expectedAddresses): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointDns.php';
        require __DIR__.'/../Fakes/OutboundEndpointCurl.php';
        config(['testing.libcurl_version_number' => $version]);

        $options = OutboundEndpointPolicy::httpOptions('https://dual-stack.invalid:8443/callback');

        $this->assertSame(['dual-stack.invalid:8443:'.$expectedAddresses], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame('', $options['proxy']);
        $this->assertFalse($options['allow_redirects']);
    }

    public static function curlVersions(): array
    {
        return [
            '7.58.0 单地址' => [0x073A00, '8.8.8.8'],
            '7.59.0 多地址' => [0x073B00, '8.8.8.8,[2606:4700:4700::1111]'],
        ];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_old_libcurl_uses_unbracketed_ipv6_address(): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointCurl.php';
        config(['testing.libcurl_version_number' => 0x073801]);

        $rules = OutboundEndpointPolicy::curlResolveForValidatedAddresses(
            'ipv6-only.invalid', 443, ['2606:4700:4700::1111']
        );
        $this->assertSame(['ipv6-only.invalid:443:2606:4700:4700::1111'], $rules);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_libcurl_without_ipv6_support_requires_an_ipv4_address(): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointCurl.php';
        config(['testing.libcurl_features' => 0]);

        $rules = OutboundEndpointPolicy::curlResolveForValidatedAddresses(
            'dual-stack.invalid', 443, ['2606:4700:4700::1111', '8.8.8.8']
        );
        $this->assertSame(['dual-stack.invalid:443:8.8.8.8'], $rules);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('没有当前 cURL 支持的外部接口地址');
        OutboundEndpointPolicy::curlResolveForValidatedAddresses('ipv6-only.invalid', 443, ['2606:4700:4700::1111']);
    }

    #[DataProvider('disallowedDnsAnswers')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_mixed_or_unavailable_dns_is_rejected(string $host, string $message): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointDns.php';

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage($message);
        OutboundEndpointPolicy::validate('https://'.$host.'/callback');
    }

    public static function disallowedDnsAnswers(): array
    {
        return [
            '共享 IPv4 和公网 IPv6' => ['shared-address.invalid', '外部接口地址禁止解析到内网或保留地址'],
            '公网 IPv4 和映射到共享 IPv4 的 IPv6' => ['mapped-address.invalid', '外部接口地址禁止解析到内网或保留地址'],
            '公网 IPv4 和兼容形式的 IPv6' => ['embedded-address.invalid', '外部接口地址禁止解析到内网或保留地址'],
            '解析失败且无 IPv4 回退' => ['unresolved.invalid', '无法解析外部接口地址'],
        ];
    }

    public function test_allowed_hosts_skips_public_ip_check_while_enforcing_https_and_no_userinfo(): void
    {
        $allowed = OutboundEndpointPolicy::parseAllowedHosts('10.0.0.5, *.example.test, example.test');

        $result = OutboundEndpointPolicy::validate('https://10.0.0.5:8443/callback', httpsOnly: true, allowedHosts: $allowed);
        $this->assertSame('10.0.0.5', $result['host']);
        $this->assertSame(8443, $result['port']);

        try {
            OutboundEndpointPolicy::validate('http://10.0.0.5:8443/callback', httpsOnly: true, allowedHosts: $allowed);
            $this->fail('http scheme should still be rejected even when host is allowlisted');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        try {
            OutboundEndpointPolicy::validate('https://user:placeholder@10.0.0.5/callback', httpsOnly: true, allowedHosts: $allowed);
            $this->fail('userinfo should still be rejected even when host is allowlisted');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }
    }
}
