<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Support\OutboundEndpointPolicy;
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
}
