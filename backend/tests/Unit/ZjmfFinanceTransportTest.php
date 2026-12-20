<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfAuthManager;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfCatalogService;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfCloudConfigTemplate;
use TuraIDC\Plugins\Servers\ZjmfFinance\Lib\ZjmfFinanceTransport;

class ZjmfFinanceTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(PluginFileLoader::class)->ensureLoaded(
            app(PluginScanner::class)->requireManifest('upstream', 'zjmf_finance')
        );
    }

    public function test_auth_manager_caches_jwt_under_zjmf_provider_key(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);

        $supplier = (new Supplier)->forceFill([
            'id' => 321,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $transport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return ['status' => 200, 'jwt' => 'zjmf-plugin-jwt'];
            }
        };

        $auth = new ZjmfAuthManager($transport);
        $jwt = $auth->login($supplier);

        $this->assertSame('zjmf-plugin-jwt', $jwt);
        $this->assertSame('zjmf-plugin-jwt', Cache::store('array')->get($auth->jwtCacheKey($supplier)));
        $this->assertSame('/zjmf_api_login', $transport->captured[0]['uri']);
        $this->assertSame('demo', $transport->captured[0]['payload']['username']);
        $this->assertSame('secret', $transport->captured[0]['payload']['password']);

        $otherEndpoint = (clone $supplier)->forceFill(['api_url' => 'https://zjmf-other.example.test']);
        $this->assertNotSame($auth->jwtCacheKey($supplier), $auth->jwtCacheKey($otherEndpoint));
        $this->assertSame('zjmf-plugin-jwt', $auth->login($otherEndpoint));
        $this->assertCount(2, $transport->captured);

        $auth->forgetIfUnauthorizedResponse($otherEndpoint, 405, [], $jwt);
        $this->assertNull(Cache::store('array')->get($auth->jwtCacheKey($otherEndpoint)));
        $this->assertSame($jwt, Cache::store('array')->get($auth->jwtCacheKey($supplier)));
    }

    public function test_transport_forgets_zjmf_jwt_cache_on_unauthorized_response(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);

        $supplier = (new Supplier)->forceFill([
            'id' => 654,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $legacyTransport = new class extends HostingPanelApiTransport
        {
            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                return ['status' => 401, 'data' => []];
            }
        };

        $auth = new ZjmfAuthManager($legacyTransport);
        Cache::store('array')->put($auth->jwtCacheKey($supplier), 'stale-jwt', now()->addMinutes(5));

        $transport = new ZjmfFinanceTransport($legacyTransport, $auth);
        $transport->get($supplier, '/v1/user', 'stale-jwt');

        $this->assertNull(Cache::store('array')->get($auth->jwtCacheKey($supplier)));
    }

    public function test_transport_sends_zjmf_jwt_as_bearer_authorization(): void
    {
        $supplier = (new Supplier)->forceFill([
            'id' => 655,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
        ]);

        $innerTransport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return ['status' => 200, 'data' => []];
            }
        };

        $transport = new ZjmfFinanceTransport($innerTransport, new ZjmfAuthManager($innerTransport));
        $transport->get($supplier, '/cart/index', 'zjmf-jwt');

        $this->assertSame('zjmf-jwt', $innerTransport->captured[0]['jwt']);
        $this->assertSame(['Authorization: Bearer zjmf-jwt'], $innerTransport->captured[0]['headers']);
    }

    public function test_parallel_transport_sends_zjmf_jwt_as_bearer_authorization(): void
    {
        $supplier = (new Supplier)->forceFill([
            'id' => 660,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
        ]);

        $innerTransport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function parallelGet(Supplier $supplier, array $requests, ?string $jwt = null, array $headers = []): array
            {
                $this->captured[] = compact('requests', 'jwt', 'headers');

                return [];
            }
        };

        $transport = new ZjmfFinanceTransport($innerTransport, new ZjmfAuthManager($innerTransport));
        $transport->parallelGet($supplier, ['product' => ['uri' => '/cart/get_product_config']], 'zjmf-jwt');

        $this->assertSame('zjmf-jwt', $innerTransport->captured[0]['jwt']);
        $this->assertSame(['Authorization: Bearer zjmf-jwt'], $innerTransport->captured[0]['headers']);
    }

    public function test_balance_reads_credit_from_cart_credit(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);

        $supplier = (new Supplier)->forceFill([
            'id' => 656,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $transport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return match ($uri) {
                    '/zjmf_api_login' => ['status' => 200, 'jwt' => 'zjmf-jwt'],
                    '/cart/credit' => [
                        'status' => 200,
                        'data' => [
                            'credit' => '100.19',
                            'currency' => ['prefix' => '¥', 'suffix' => 'CNY'],
                        ],
                    ],
                    default => ['status' => 400, 'msg' => 'unexpected uri'],
                };
            }
        };

        $client = new ZjmfFinanceTransport($transport, new ZjmfAuthManager($transport));
        $result = $client->getBalance($supplier);

        $this->assertSame('100.19', $result['balance']);
        $this->assertSame('¥', $result['currency']['prefix']);
        $this->assertSame('/zjmf_api_login', $transport->captured[0]['uri']);
        $this->assertSame('/cart/credit', $transport->captured[1]['uri']);
        $this->assertSame('zjmf-jwt', $transport->captured[1]['jwt']);
        $this->assertSame(['Authorization: Bearer zjmf-jwt'], $transport->captured[1]['headers']);
    }

    public function test_ticket_departments_are_normalized_from_upstream_response(): void
    {
        $supplier = (new Supplier)->forceFill([
            'id' => 657,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
        ]);

        $innerTransport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return [
                    'status' => 200,
                    'msg' => 'success',
                    'data' => [
                        ['id' => 12, 'name' => '技术支持', 'description' => '技术部门'],
                        ['id' => '', 'name' => '无效项'],
                        ['id' => 13, 'name' => '销售', 'description' => null],
                    ],
                ];
            }
        };

        $client = new ZjmfFinanceTransport($innerTransport, new ZjmfAuthManager($innerTransport));
        $departments = $client->getTicketDepartments($supplier, 'zjmf-jwt');

        $this->assertSame([
            ['id' => '12', 'name' => '技术支持', 'description' => '技术部门'],
            ['id' => '13', 'name' => '销售', 'description' => ''],
        ], $departments);
        $this->assertSame('GET', $innerTransport->captured[0]['method']);
        $this->assertSame('/ticket/department', $innerTransport->captured[0]['uri']);
        $this->assertSame(['Authorization: Bearer zjmf-jwt'], $innerTransport->captured[0]['headers']);
    }

    public function test_host_detail_uses_same_system_header_endpoint_and_normalizes_payload(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);

        $supplier = (new Supplier)->forceFill([
            'id' => 659,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $innerTransport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return match ($uri) {
                    '/zjmf_api_login' => ['status' => 200, 'jwt' => 'zjmf-jwt'],
                    '/host/header' => [
                        'status' => 200,
                        'data' => [
                            'host_data' => [
                                'id' => 84396,
                                'productid' => 453,
                                'productname' => '美国1区精品网 2H2G',
                                'domainstatus' => 'Active',
                                'dedicatedip' => '203.0.113.10',
                            ],
                            'config_options' => [[
                                'id' => 1,
                                'name_k' => 'area',
                                'name' => '区域',
                                'option_type' => 12,
                                'sub_name' => '美国',
                                'code' => 'us',
                            ]],
                        ],
                    ],
                    default => ['status' => 400, 'msg' => 'unexpected uri'],
                };
            }
        };

        $transport = new ZjmfFinanceTransport($innerTransport, new ZjmfAuthManager($innerTransport));
        $response = $transport->getHostDetail($supplier, 84396);

        $this->assertCount(2, $innerTransport->captured);
        $this->assertSame('GET', $innerTransport->captured[1]['method']);
        $this->assertSame('/host/header', $innerTransport->captured[1]['uri']);
        $this->assertSame([], $innerTransport->captured[1]['payload']);
        $this->assertSame('zjmf-jwt', $innerTransport->captured[1]['jwt']);
        $this->assertSame(['host_id' => 84396, 'source' => 'API'], $innerTransport->captured[1]['query']);
        $this->assertSame(453, $response['data']['host']['product_id']);
        $this->assertSame('美国1区精品网 2H2G', $response['data']['host']['product_name']);
        $this->assertSame('美国', $response['data']['host']['config_option'][0]['value']);
    }

    public function test_catalog_reads_cart_all_with_zjmf_jwt(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);

        $supplier = (new Supplier)->forceFill([
            'id' => 657,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $innerTransport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return match ($uri) {
                    '/zjmf_api_login' => ['status' => 200, 'jwt' => 'zjmf-jwt'],
                    '/cart/all' => [
                        'status' => 200,
                        'data' => [
                            'products' => [[
                                'name' => 'United States',
                                'products' => [[
                                    'name' => 'CN2',
                                    'products' => [[
                                        'id' => 453,
                                        'name' => 'Demo cart product',
                                        'type' => 'dcimcloud',
                                    ]],
                                ]],
                            ]],
                        ],
                    ],
                    default => ['status' => 400, 'msg' => 'unexpected uri'],
                };
            }
        };

        $transport = new ZjmfFinanceTransport($innerTransport, new ZjmfAuthManager($innerTransport));
        $catalog = new ZjmfCatalogService($transport, new ZjmfCloudConfigTemplate);

        $result = $catalog->getProductCatalog($supplier);

        // 第三枪是排序补充源 /cart/prolist（/cart/all 不带 order），共用同一个 JWT
        $this->assertCount(3, $innerTransport->captured);
        $this->assertSame('POST', $innerTransport->captured[0]['method']);
        $this->assertSame('/zjmf_api_login', $innerTransport->captured[0]['uri']);
        $this->assertSame('demo', $innerTransport->captured[0]['payload']['username']);
        $this->assertSame('GET', $innerTransport->captured[1]['method']);
        $this->assertSame('/cart/all', $innerTransport->captured[1]['uri']);
        $this->assertSame('zjmf-jwt', $innerTransport->captured[1]['jwt']);
        $this->assertSame('GET', $innerTransport->captured[2]['method']);
        $this->assertSame('/cart/prolist', $innerTransport->captured[2]['uri']);
        $this->assertSame('zjmf-jwt', $innerTransport->captured[2]['jwt']);
        $this->assertSame(453, $result['products'][0]['id']);
        $this->assertSame('United States / CN2', $result['products'][0]['group_label']);
    }

    public function test_product_config_uses_cart_endpoint_with_pid_and_zjmf_jwt(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);

        $supplier = (new Supplier)->forceFill([
            'id' => 658,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);
        // 本用例锁的是 3.7.6 的 cart/get_product_config 调用口径
        $supplier->setAttribute('provider_config', ['version_profile' => 'legacy_376']);

        $innerTransport = new class extends HostingPanelApiTransport
        {
            public array $captured = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                $this->captured[] = compact('method', 'uri', 'payload', 'jwt', 'headers', 'query');

                return match ($uri) {
                    '/zjmf_api_login' => ['status' => 200, 'jwt' => 'zjmf-jwt'],
                    '/cart/get_product_config' => [
                        'status' => 200,
                        'data' => [
                            'config_groups' => [[
                                'options' => [[
                                    'id' => 1,
                                    'option_name' => 'cpu|CPU',
                                    'option_type' => 6,
                                ]],
                            ]],
                        ],
                    ],
                    default => ['status' => 400, 'msg' => 'unexpected uri'],
                };
            }

            public function requestWithMeta(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                return [
                    'response' => $this->request($supplier, $method, $uri, $payload, $jwt, $headers, $query),
                    'headers' => [],
                    'http_code' => 200,
                    'content_type' => 'application/json',
                ];
            }
        };

        $transport = new ZjmfFinanceTransport($innerTransport, new ZjmfAuthManager($innerTransport));
        $catalog = new ZjmfCatalogService($transport, new ZjmfCloudConfigTemplate);

        $result = $catalog->fetchRealConfigOptions($supplier, 453);

        $this->assertSame('cpu', $result[0]['field']);
        $this->assertCount(2, $innerTransport->captured);
        $this->assertSame('/cart/get_product_config', $innerTransport->captured[1]['uri']);
        $this->assertSame(['pid' => 453], $innerTransport->captured[1]['query']);
        $this->assertSame('zjmf-jwt', $innerTransport->captured[1]['jwt']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_pinned_attachment_request_preserves_the_multipart_and_fake_middleware(): void
    {
        require __DIR__.'/../Fakes/OutboundEndpointCurl.php';
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);
        $supplier = (new Supplier)->forceFill([
            'id' => 700,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf-pinned-upload.example.com/api/v2/zjmf',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $inner = new class extends HostingPanelApiTransport
        {
            public bool $httpOptionsRead = false;

            public array $resolvedHosts = [];

            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                return ['status' => 200, 'jwt' => 'zjmf-plugin-jwt'];
            }

            public function httpClientOptions(): array
            {
                $this->httpOptionsRead = true;

                return ['verify' => false, 'allow_redirects' => false];
            }

            protected function lookupHostAddresses(string $host): array
            {
                $this->resolvedHosts[] = $host;

                return ['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'];
            }
        };

        $transport = new ZjmfFinanceTransport($inner, new ZjmfAuthManager($inner));
        $relativePath = $this->createUploadAttachmentFile('zjmf-upload-test.png');

        try {
            $uploadUrl = 'https://zjmf-pinned-upload.example.com/api/v2/zjmf/upload_image';
            $prepared = $inner->prepareAttachmentRequest($supplier);
            $this->assertSame($uploadUrl, $prepared['url']);
            $this->assertSame(['zjmf-pinned-upload.example.com:443:8.8.8.8,1.1.1.1,[2606:4700:4700::1111]'], $prepared['options']['curl'][CURLOPT_RESOLVE]);
            $this->assertSame('', $prepared['options']['proxy']);
            $this->assertFalse($prepared['options']['allow_redirects']);
            $this->assertFalse($prepared['options']['verify']);
            $this->assertArrayNotHasKey('handler', $prepared['options']);
            $this->assertSame(['zjmf-pinned-upload.example.com'], $inner->resolvedHosts);

            Http::preventStrayRequests()->fake([
                $uploadUrl => function (Request $request) {
                    $this->assertTrue($request->hasHeader('Authorization', 'Bearer zjmf-plugin-jwt'));
                    $this->assertStringStartsWith('multipart/form-data; boundary=', $request->header('Content-Type')[0]);
                    $this->assertTrue($request->hasFile('file', filename: 'zjmf-upload-test.png'));
                    $this->assertStringContainsString('fake-image-bytes', $request->body());

                    return Http::response(['status' => 200, 'data' => ['savename' => 'upstream-saved.png']], 200);
                },
            ]);

            $name = $transport->uploadTicketAttachment($supplier, $relativePath);

            $this->assertSame('upstream-saved.png', $name);
            $this->assertTrue($inner->httpOptionsRead);
            Http::assertSentCount(1);

            $supplier->forceFill(['api_url' => 'https://unregistered-upload.example.com/api/v2/zjmf']);
            $this->expectException(StrayRequestException::class);
            $transport->uploadTicketAttachment($supplier, $relativePath);
        } finally {
            File::delete(storage_path('app/'.$relativePath));
        }
    }

    public function test_upload_ticket_attachment_rejects_path_outside_storage(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);
        $supplier = (new Supplier)->forceFill([
            'id' => 701,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
        ]);

        $inner = new class extends HostingPanelApiTransport
        {
            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                return ['status' => 200, 'jwt' => 'zjmf-plugin-jwt'];
            }
        };

        $transport = new ZjmfFinanceTransport($inner, new ZjmfAuthManager($inner));

        $this->expectException(BusinessException::class);
        $transport->uploadTicketAttachment($supplier, '../../../etc/passwd');
    }

    public function test_upload_ticket_attachment_throws_when_upstream_rejects(): void
    {
        config(['idc.hosting_panel_api.jwt_cache_store' => 'array']);
        $supplier = (new Supplier)->forceFill([
            'id' => 702,
            'interface_type' => 'zjmf_finance_api',
            'api_url' => 'https://zjmf.example.test',
            'api_username' => 'demo',
            'api_key' => 'secret',
        ]);

        $inner = new class extends HostingPanelApiTransport
        {
            public function request(
                Supplier $supplier,
                string $method,
                string $uri,
                array|string $payload = [],
                ?string $jwt = null,
                array $headers = [],
                array $query = []
            ): array {
                return ['status' => 200, 'jwt' => 'zjmf-plugin-jwt'];
            }

            public function httpClientOptions(): array
            {
                return ['verify' => true];
            }
        };

        $transport = new ZjmfFinanceTransport($inner, new ZjmfAuthManager($inner));
        $relativePath = $this->createUploadAttachmentFile('zjmf-upload-reject.png');

        try {
            Http::fake([
                '*/upload_image' => Http::response(['status' => 400, 'msg' => 'rejected'], 200),
            ]);

            $this->expectException(BusinessException::class);
            $transport->uploadTicketAttachment($supplier, $relativePath);
        } finally {
            File::delete(storage_path('app/'.$relativePath));
        }
    }

    public function test_upload_rejects_private_target_before_login_or_cached_token_use(): void
    {
        Http::fake();
        $supplier = (new Supplier)->forceFill(['id' => 901, 'api_url' => 'https://127.0.0.1']);
        $inner = new HostingPanelApiTransport;
        $transport = new ZjmfFinanceTransport($inner, new ZjmfAuthManager($inner));
        $path = $this->createUploadAttachmentFile('blocked-upload.png');
        try {
            $transport->uploadTicketAttachment($supplier, $path);
            $this->fail('私网附件请求未被阻止');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
            Http::assertNothingSent();
        } finally {
            File::delete(storage_path('app/'.$path));
        }
    }

    private function createUploadAttachmentFile(string $name): string
    {
        $directory = storage_path('app/private/tickets/upstream');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/'.$name, 'fake-image-bytes');

        return 'private/tickets/upstream/'.$name;
    }
}
