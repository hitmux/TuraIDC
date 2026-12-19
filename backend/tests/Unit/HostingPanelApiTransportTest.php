<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use ReflectionClass;
use Tests\TestCase;

class HostingPanelApiTransportTest extends TestCase
{
    public function test_non_loopback_http_supplier_is_rejected_and_url_credentials_are_rejected(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->expectException(BusinessException::class);
        $this->invokePrivateMethod($transport, 'assertTrustedBaseUrl', ['http://8.8.8.8']);
    }

    public function test_loopback_http_supplier_is_allowed_in_testing_environment(): void
    {
        $this->expectNotToPerformAssertions();
        $transport = new HostingPanelApiTransport;

        $this->invokePrivateMethod($transport, 'assertTrustedBaseUrl', ['http://127.0.0.1']);
    }

    public function test_url_credentials_are_rejected_even_with_https(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->expectException(BusinessException::class);
        $this->invokePrivateMethod($transport, 'assertTrustedBaseUrl', ['https://user:password@8.8.8.8']);
    }

    public function test_nonstandard_scheme_ports_are_kept_in_host_header(): void
    {
        $transport = new HostingPanelApiTransport;
        foreach ([['http', 443, ':443'], ['https', 80, ':80'], ['http', 80, ''], ['https', 443, '']] as [$scheme, $port, $suffix]) {
            $this->assertSame(['Host: panel.example.test'.$suffix], $this->invokePrivateMethod(
                $transport, 'withPinnedHostHeader', [[], 'panel.example.test', $port, $scheme]
            ));
        }
    }

    public function test_it_disables_automatic_redirects_in_stream_context(): void
    {
        $transport = new HostingPanelApiTransport;

        $options = $this->invokePrivateMethod($transport, 'buildContextOptions', [
            'GET',
            [],
            null,
        ]);

        $this->assertSame(0, $options['http']['follow_location']);
        $this->assertSame(0, $options['http']['max_redirects']);
    }

    public function test_it_pins_public_ip_and_keeps_original_host_for_stream_tls(): void
    {
        $transport = new HostingPanelApiTransport;

        $connection = $this->invokePrivateMethod($transport, 'pinUrlToResolvedAddress', [
            'https://8.8.8.8/v1/user?x=1',
        ]);

        $this->assertSame('https://8.8.8.8/v1/user?x=1', $connection['url']);
        $this->assertSame('8.8.8.8', $connection['host']);
        $this->assertSame(['Host: 8.8.8.8'], $this->invokePrivateMethod($transport, 'withPinnedHostHeader', [[], '8.8.8.8', 443, 'https']));

        $context = $this->invokePrivateMethod($transport, 'buildContextOptions', ['GET', [], null, 'panel.example.test']);
        $this->assertSame('panel.example.test', $context['ssl']['peer_name']);
        $this->assertSame('panel.example.test', $context['ssl']['SNI_server_name']);
    }

    public function test_it_disables_automatic_redirects_in_http_client_options(): void
    {
        $transport = new HostingPanelApiTransport;

        $options = $this->invokePrivateMethod($transport, 'buildHttpClientOptions');

        $this->assertFalse($options['allow_redirects']);
    }

    public function test_explicit_authorization_header_overrides_default_jwt_scheme(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->assertSame([
            'authorization: JWT default-jwt',
        ], $this->invokePrivateMethod($transport, 'buildHeaders', [
            'default-jwt',
            [],
        ]));

        $headers = $this->invokePrivateMethod($transport, 'buildHeaders', [
            'default-jwt',
            ['authorization: Bearer legacy-jwt'],
        ]);

        $this->assertSame(['authorization: Bearer legacy-jwt'], $headers);
        $this->assertTrue($this->invokePrivateMethod($transport, 'isLoginEndpoint', ['/zjmf_api_login']));
    }

    public function test_it_normalizes_base_url_without_duplicate_v1_prefix(): void
    {
        $transport = new HostingPanelApiTransport;

        $url = $this->invokePrivateMethod($transport, 'buildUrl', [
            'https://panel.example.test/v1/',
            '/v1/login_api',
            ['account' => 'demo'],
        ]);

        $this->assertSame('https://panel.example.test/v1/login_api?account=demo', $url);
    }

    public function test_it_rejects_absolute_custom_endpoint_on_a_different_origin(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->expectException(BusinessException::class);
        $this->invokePrivateMethod($transport, 'buildUrl', [
            'https://panel.example.test',
            'https://attacker.example.test/provision/custom/1',
        ]);
    }

    public function test_it_accepts_absolute_custom_endpoint_only_on_supplier_origin(): void
    {
        $transport = new HostingPanelApiTransport;

        $url = $this->invokePrivateMethod($transport, 'buildUrl', [
            'https://panel.example.test',
            'https://panel.example.test/provision/custom/1',
        ]);

        $this->assertSame('https://panel.example.test/provision/custom/1', $url);
    }

    public function test_custom_action_endpoint_is_limited_to_numeric_provision_path(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->expectException(BusinessException::class);
        $this->invokePrivateMethod($transport, 'assertCustomActionEndpoint', ['/admin/delete-users']);
    }

    public function test_generic_hosting_panel_driver_does_not_claim_zjmf_cloud_config_template_types(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->assertFalse($this->invokePrivateMethod($transport, 'supportsConfigTemplate', [[
            'type' => 'dcimcloud',
        ]]));
    }

    public function test_it_supports_official_upgrade_and_promo_endpoints(): void
    {
        $transport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function login($supplier): string
            {
                return 'jwt-token';
            }

            public function request($supplier, string $method, string $uri, array|string $payload = [], ?string $jwt = null, array $headers = [], array $query = []): array
            {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'query');

                return ['status' => 200, 'data' => []];
            }
        };

        $supplier = (new Supplier)->forceFill(['api_url' => 'https://panel.example.test']);

        $transport->getHostUpgradePromoPreview($supplier, 12, 'PROMO', 'jwt-token');
        $transport->removeHostUpgradePromoCode($supplier, 12, 'jwt-token');
        $transport->getHostUpgradeOptions($supplier, 12, 'jwt-token');
        $transport->previewHostUpgrade($supplier, 12, 99, 'monthly', 'jwt-token');
        $transport->applyHostUpgradePromoCode($supplier, 12, 'PROMO', 'jwt-token');
        $transport->checkoutHostUpgrade($supplier, 12, 'jwt-token');

        $this->assertSame('/v1/hosts/12/actions/upgradeconfig/promo', $transport->captured[0]['uri']);
        $this->assertSame('PUT', $transport->captured[0]['method']);
        $this->assertSame(['promo_code' => 'PROMO'], $transport->captured[0]['payload']);

        $this->assertSame('/v1/hosts/12/actions/upgradeconfig/promo', $transport->captured[1]['uri']);
        $this->assertSame('DELETE', $transport->captured[1]['method']);

        $this->assertSame('/v1/hosts/12/actions/upgrade', $transport->captured[2]['uri']);
        $this->assertSame('GET', $transport->captured[2]['method']);

        $this->assertSame('/v1/hosts/12/actions/upgrade', $transport->captured[3]['uri']);
        $this->assertSame('POST', $transport->captured[3]['method']);
        $this->assertSame(['product_id' => 99, 'billingcycle' => 'monthly'], $transport->captured[3]['payload']);

        $this->assertSame('/v1/hosts/12/actions/upgrade/promo', $transport->captured[4]['uri']);
        $this->assertSame('PUT', $transport->captured[4]['method']);

        $this->assertSame('/v1/hosts/12/actions/upgrade/checkout', $transport->captured[5]['uri']);
        $this->assertSame('POST', $transport->captured[5]['method']);
    }

    public function test_it_treats_json_unauthorized_status_as_jwt_failure(): void
    {
        $transport = new HostingPanelApiTransport;

        $this->assertTrue($this->invokePrivateMethod($transport, 'shouldForgetJwtCacheForResponse', [
            200,
            ['status' => 401],
            'jwt-token',
        ]));
        $this->assertTrue($this->invokePrivateMethod($transport, 'shouldForgetJwtCacheForResponse', [
            200,
            ['code' => '401'],
            'jwt-token',
        ]));
        $this->assertTrue($this->invokePrivateMethod($transport, 'shouldForgetJwtCacheForResponse', [
            401,
            ['status' => 200],
            'jwt-token',
        ]));
        $this->assertFalse($this->invokePrivateMethod($transport, 'shouldForgetJwtCacheForResponse', [
            200,
            ['status' => 401],
            '',
        ]));
        $this->assertFalse($this->invokePrivateMethod($transport, 'shouldForgetJwtCacheForResponse', [
            200,
            ['status' => 200],
            'jwt-token',
        ]));
    }

    private function invokePrivateMethod(object $object, string $method, array $arguments = []): mixed
    {
        $reflection = new ReflectionClass($object);
        $instanceMethod = $reflection->getMethod($method);
        $instanceMethod->setAccessible(true);

        return $instanceMethod->invokeArgs($object, $arguments);
    }
}
