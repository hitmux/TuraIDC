<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * 服务控制台反代静态资源：重定向只能留在同一供应商主机（含同 scheme、同端口与私网 IP 封堵）。
 */
class ServiceConsoleAssetRedirectTest extends TestCase
{
    private function resolveAndValidate(string $location, string $rootUrl = 'https://8.8.8.8/'): ?string
    {
        $service = new ServiceConsoleAssetService;
        $resolve = new ReflectionMethod(ServiceConsoleAssetService::class, 'resolveRedirectUrl');
        $validate = new ReflectionMethod(ServiceConsoleAssetService::class, 'assertSafeUpstreamUrl');

        $root = parse_url($rootUrl);
        $allowedHost = is_array($root) ? strtolower((string) ($root['host'] ?? '')) : '';
        $allowedScheme = is_array($root) ? strtolower((string) ($root['scheme'] ?? 'https')) : 'https';
        $allowedPort = is_array($root) && isset($root['port']) ? (int) $root['port'] : ($allowedScheme === 'https' ? 443 : 80);

        try {
            $nextUrl = (string) $resolve->invoke($service, $rootUrl, $location);
            $validate->invoke($service, $nextUrl, $allowedHost, $allowedScheme, $allowedPort);

            return $nextUrl;
        } catch (\Throwable) {
            return null;
        }
    }

    public function test_same_host_absolute_redirect_is_allowed(): void
    {
        $this->assertSame(
            'https://8.8.8.8/vendor/app.css?v=2',
            $this->resolveAndValidate('https://8.8.8.8/vendor/app.css?v=2')
        );
    }

    public function test_root_relative_redirect_is_allowed(): void
    {
        $this->assertSame(
            'https://8.8.8.8/vendor/app.css',
            $this->resolveAndValidate('/vendor/app.css')
        );
    }

    public function test_cross_host_redirect_is_rejected(): void
    {
        $this->assertNull($this->resolveAndValidate('https://evil.example/steal'));
        $this->assertNull($this->resolveAndValidate('http://8.8.8.8.evil.example/x'));
    }

    public function test_loopback_and_metadata_targets_are_rejected(): void
    {
        $this->assertNull($this->resolveAndValidate('http://127.0.0.1/admin'));
        $this->assertNull($this->resolveAndValidate('http://169.254.169.254/latest/meta-data/'));
    }

    public function test_non_http_scheme_and_protocol_relative_redirects_are_rejected(): void
    {
        $this->assertNull($this->resolveAndValidate('file:///etc/passwd'));
        $this->assertNull($this->resolveAndValidate('//evil.example/x'));
        $this->assertNull($this->resolveAndValidate(''));
    }
}
