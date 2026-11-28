<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Supplier;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class HostingPanelApiTransportParallelGetTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_attachment_and_parallel_get_pin_one_address_with_legacy_libcurl(): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointCurl.php';
        config(['testing.libcurl_version_number' => 0x073A00]);

        $transport = new class extends HostingPanelApiTransport
        {
            protected function lookupHostAddresses(string $host): array
            {
                return ['8.8.8.8', '1.1.1.1'];
            }
        };
        $supplier = (new Supplier)->forceFill(['id' => 1, 'api_url' => 'https://supplier-pin.invalid:8443']);
        $expectedPin = ['supplier-pin.invalid:8443:8.8.8.8'];
        $prepared = $transport->prepareAttachmentRequest($supplier);
        $this->assertSame($expectedPin, $prepared['options']['curl'][CURLOPT_RESOLVE]);
        $this->assertSame('', $prepared['options']['proxy']);

        $requests = [];
        Http::globalMiddleware(static function (callable $next) use (&$requests) {
            return static function ($request, array $options) use ($next, &$requests) {
                $requests[] = $options;

                return $next($request, $options);
            };
        });
        Http::preventStrayRequests()->fake(['https://supplier-pin.invalid:8443/*' => Http::response(['status' => 200])]);
        $transport->parallelGet($supplier, [
            101 => ['uri' => '/v1/hosts/101'],
            202 => ['uri' => '/v1/hosts/202'],
        ], 'test-jwt');

        $this->assertCount(2, $requests);
        foreach ($requests as $options) {
            $this->assertSame($expectedPin, $options['curl'][CURLOPT_RESOLVE]);
            $this->assertSame('', $options['proxy']);
            $this->assertFalse($options['allow_redirects']);
        }
    }

    public function test_parallel_get_accepts_numeric_request_keys(): void
    {
        Http::fake([
            'https://supplier.example.test/v1/hosts/101' => Http::response(['status' => 200, 'data' => ['id' => 101]], 200),
            'https://supplier.example.test/v1/hosts/202' => Http::response(['status' => 200, 'data' => ['id' => 202]], 200),
        ]);

        $transport = new HostingPanelApiTransport;
        $supplier = (new Supplier)->forceFill([
            'id' => 1,
            'api_url' => 'https://supplier.example.test',
        ]);

        $result = $transport->parallelGet($supplier, [
            101 => ['uri' => '/v1/hosts/101'],
            202 => ['uri' => '/v1/hosts/202'],
        ], 'test-jwt');

        $this->assertSame(200, $result['101']['status_code']);
        $this->assertSame(101, $result['101']['response']['data']['id']);
        $this->assertSame(200, $result['202']['status_code']);
        $this->assertSame(202, $result['202']['response']['data']['id']);
    }

    public function test_parallel_get_disables_proxy_for_public_ip_literal(): void
    {
        $requests = [];
        Http::globalMiddleware(static function (callable $next) use (&$requests) {
            return static function ($request, array $options) use ($next, &$requests) {
                $requests[] = $options;

                return $next($request, $options);
            };
        });
        Http::preventStrayRequests()->fake([
            'https://8.8.8.8/*' => Http::response(['status' => 200]),
        ]);

        $transport = new HostingPanelApiTransport;
        $supplier = (new Supplier)->forceFill(['id' => 1, 'api_url' => 'https://8.8.8.8']);
        $transport->parallelGet($supplier, [101 => ['uri' => '/v1/hosts/101']], 'test-jwt');

        $this->assertCount(1, $requests);
        $this->assertSame('', $requests[0]['proxy']);
        $this->assertFalse($requests[0]['allow_redirects']);
    }
}
