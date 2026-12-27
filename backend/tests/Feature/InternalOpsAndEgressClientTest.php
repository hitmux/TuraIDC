<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Security\IpBlockService;
use App\Support\Data\EgressFetchRequest;
use App\Support\GoEgressGatewayClient;
use App\Support\InternalHmacSigner;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

/**
 * 验证 PHP 与 Go `egress-gateway` / `ops-agent` 的内部 HMAC 集成契约。
 */
final class InternalOpsAndEgressClientTest extends TestCase
{
    public function test_egress_client_rejects_non_loopback_gateway_and_non_https_target(): void
    {
        $signingMaterial = 'egress-fixture-'.bin2hex(random_bytes(8));

        try {
            new GoEgressGatewayClient('https://evil.example.com:8110', $signingMaterial);
            $this->fail('应拒绝非回环地址的 egress gateway 配置');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('本机回环', $e->getMessage());
        }

        try {
            new EgressFetchRequest('GET', 'http://upstream.example.com/api');
            $this->fail('应拒绝非 HTTPS 目标地址');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('https://', $e->getMessage());
        }

        try {
            $urlWithUserinfo = 'https://demo-user:demo-pass'.chr(64).'upstream.example.com/api';
            new EgressFetchRequest('GET', $urlWithUserinfo);
            $this->fail('应拒绝 URL userinfo 凭据');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('userinfo', $e->getMessage());
        }

        try {
            new GoEgressGatewayClient('http://127.0.0.1:8110/subpath', $signingMaterial);
            $this->fail('应拒绝带路径前缀的 egress gateway 基地址');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('路径前缀', $e->getMessage());
        }

        // 与 Go DefaultMaxTimeout (60s) 契约对齐：允许 60000ms，拒绝 60001ms
        $maxValid = new EgressFetchRequest('GET', 'https://upstream.example.com/api', timeoutMs: 60000);
        $this->assertSame(60000, $maxValid->timeoutMs);

        try {
            new EgressFetchRequest('GET', 'https://upstream.example.com/api', timeoutMs: 60001);
            $this->fail('应拒绝超过 60000ms 的出站请求超时');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('60000', $e->getMessage());
        }
    }

    public function test_egress_client_signs_and_parses_single_and_batch_requests(): void
    {
        $signingMaterial = 'egress-fixture-'.bin2hex(random_bytes(8));
        $signer = new InternalHmacSigner($signingMaterial);

        Http::preventStrayRequests()->fake([
            'http://127.0.0.1:8110/v1/egress/fetch' => function (HttpClientRequest $request) use ($signer) {
                $ok = $signer->verify(
                    'POST',
                    '/v1/egress/fetch',
                    $request->body(),
                    (string) ($request->header(InternalHmacSigner::HEADER_TIMESTAMP)[0] ?? ''),
                    (string) ($request->header(InternalHmacSigner::HEADER_NONCE)[0] ?? ''),
                    (string) ($request->header(InternalHmacSigner::HEADER_SIGNATURE)[0] ?? ''),
                );
                $this->assertTrue($ok, 'Go egress-gateway /fetch 请求 HMAC 签名必须可被校验通过');
                $decoded = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertFalse($decoded['follow_redirects']);

                return Http::response([
                    'status_code' => 200,
                    'headers' => ['Content-Type' => ['application/json']],
                    'body' => '{"ok":true}',
                    'duration_ms' => 14,
                ], 200);
            },
            'http://127.0.0.1:8110/v1/egress/batch-fetch' => function (HttpClientRequest $request) use ($signer) {
                $ok = $signer->verify(
                    'POST',
                    '/v1/egress/batch-fetch',
                    $request->body(),
                    (string) ($request->header(InternalHmacSigner::HEADER_TIMESTAMP)[0] ?? ''),
                    (string) ($request->header(InternalHmacSigner::HEADER_NONCE)[0] ?? ''),
                    (string) ($request->header(InternalHmacSigner::HEADER_SIGNATURE)[0] ?? ''),
                );
                $this->assertTrue($ok, 'Go egress-gateway /batch-fetch 请求 HMAC 签名必须可被校验通过');

                return Http::response([
                    'results' => [
                        ['status_code' => 200, 'body' => '{"id":1}', 'duration_ms' => 11],
                        ['status_code' => 502, 'body' => '', 'duration_ms' => 25, 'error' => 'upstream timeout'],
                    ],
                    'duration_ms' => 26,
                ], 200);
            },
        ]);

        $client = new GoEgressGatewayClient('http://127.0.0.1:8110', $signingMaterial);

        $single = $client->fetch(new EgressFetchRequest('GET', 'https://upstream.example.com/status'));
        $this->assertTrue($single->successful());
        $this->assertSame(['ok' => true], $single->json());

        $batch = $client->batchFetch([
            new EgressFetchRequest('GET', 'https://upstream.example.com/node/1'),
            new EgressFetchRequest('GET', 'https://upstream.example.com/node/2'),
        ], 8);

        $this->assertCount(2, $batch);
        $this->assertTrue($batch[0]->successful());
        $this->assertSame(['id' => 1], $batch[0]->json());
        $this->assertFalse($batch[1]->successful());
        $this->assertSame('upstream timeout', $batch[1]->error);
    }

    public function test_ops_flush_ip_ban_hits_requires_valid_hmac_and_invokes_service(): void
    {
        $signingMaterial = 'ops-fixture-'.bin2hex(random_bytes(8));
        config([
            'idc.internal_subsystem.secret' => $signingMaterial,
            'idc.internal_subsystem.max_skew_seconds' => 60,
            'idc.internal_subsystem.allowed_ips' => ['127.0.0.1', '::1'],
        ]);

        $mockIpBlocks = Mockery::mock(IpBlockService::class);
        $mockIpBlocks->shouldReceive('flushHitCounts')->once()->andReturn(7);
        $this->app->instance(IpBlockService::class, $mockIpBlocks);

        // 1. 未签名请求必须 401
        $this->postJson('/api/internal/v1/ops/flush-ip-ban-hits')->assertUnauthorized();

        // 2. 合法 HMAC 签名成功刷库
        $signer = new InternalHmacSigner($signingMaterial);
        $signed = $signer->signHeaders('POST', '/api/internal/v1/ops/flush-ip-ban-hits', '');
        $serverHeaders = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TURAIDC_TIMESTAMP' => $signed[InternalHmacSigner::HEADER_TIMESTAMP],
            'HTTP_X_TURAIDC_NONCE' => $signed[InternalHmacSigner::HEADER_NONCE],
            'HTTP_X_TURAIDC_SIGNATURE' => $signed[InternalHmacSigner::HEADER_SIGNATURE],
        ];

        $this->call('POST', '/api/internal/v1/ops/flush-ip-ban-hits', [], [], [], $serverHeaders, '')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.updated', 7);

        // 3. 原样重放必须 401
        $this->call('POST', '/api/internal/v1/ops/flush-ip-ban-hits', [], [], [], $serverHeaders, '')
            ->assertUnauthorized();
    }

    public function test_internal_v1_routes_use_isolated_per_route_throttles(): void
    {
        $routes = [
            'internal.v1.vnc.consume' => 'throttle:3000,1,internal-vnc-consume',
            'internal.v1.vnc.refresh' => 'throttle:1200,1,internal-vnc-refresh',
            'internal.v1.ops.flush-ip-ban-hits' => 'throttle:300,1,internal-ops-flush',
        ];

        foreach ($routes as $name => $expectedThrottle) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "缺少内部路由：{$name}");

            $middlewares = $route->gatherMiddleware();
            $this->assertContains('internal.subsystem', $middlewares);
            $this->assertContains($expectedThrottle, $middlewares);
            $this->assertNotContains('throttle:600,1', $middlewares);
        }
    }

    public function test_internal_subsystem_middleware_rejects_non_loopback_remote_addr_even_with_spoofed_xff(): void
    {
        $signingMaterial = 'ops-spoof-fixture-'.bin2hex(random_bytes(8));
        config([
            'idc.internal_subsystem.secret' => $signingMaterial,
            'idc.internal_subsystem.max_skew_seconds' => 60,
            'idc.internal_subsystem.allowed_ips' => ['127.0.0.1', '::1'],
            'trustedproxy.proxies' => '*',
        ]);

        $signer = new InternalHmacSigner($signingMaterial);
        $signed = $signer->signHeaders('POST', '/api/internal/v1/ops/flush-ip-ban-hits', '');

        $serverHeaders = [
            'REMOTE_ADDR' => '203.0.113.42',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TURAIDC_TIMESTAMP' => $signed[InternalHmacSigner::HEADER_TIMESTAMP],
            'HTTP_X_TURAIDC_NONCE' => $signed[InternalHmacSigner::HEADER_NONCE],
            'HTTP_X_TURAIDC_SIGNATURE' => $signed[InternalHmacSigner::HEADER_SIGNATURE],
        ];

        $this->call('POST', '/api/internal/v1/ops/flush-ip-ban-hits', [], [], [], $serverHeaders, '')
            ->assertForbidden();
    }

    public function test_egress_client_roundtrips_non_utf8_payloads_losslessly_via_base64(): void
    {
        $signingMaterial = 'egress-gbk-fixture-'.bin2hex(random_bytes(8));
        $gbkRequestBytes = "\xB0\xA1\x81\xFF";
        $gbkResponseBytes = "\xD6\xD0\xCE\xC4\xFF\xFE\x00\x80";

        Http::preventStrayRequests()->fake([
            'http://127.0.0.1:8110/v1/egress/fetch' => function (HttpClientRequest $request) use ($gbkRequestBytes, $gbkResponseBytes) {
                $decoded = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame('base64', $decoded['body_encoding'] ?? null);
                $this->assertSame(base64_encode($gbkRequestBytes), $decoded['body'] ?? null);

                return Http::response([
                    'status_code' => 200,
                    'headers' => ['Content-Type' => ['text/plain; charset=gbk']],
                    'body' => base64_encode($gbkResponseBytes),
                    'body_encoding' => 'base64',
                    'duration_ms' => 9,
                ], 200);
            },
        ]);

        $client = new GoEgressGatewayClient('http://127.0.0.1:8110', $signingMaterial);
        $response = $client->fetch(new EgressFetchRequest(
            method: 'POST',
            url: 'https://legacy-upstream.example.com/notify',
            body: $gbkRequestBytes,
        ));

        $this->assertTrue($response->successful());
        $this->assertSame($gbkResponseBytes, $response->body);
    }
}
