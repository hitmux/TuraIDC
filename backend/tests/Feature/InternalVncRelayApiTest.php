<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\InternalHmacSigner;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * PHP 控制面与同仓 Go `turaidc-edge vnc-relay` 的内部通信安全契约测试。
 *
 * 覆盖安全红线：
 * 1. 空密钥 fail-closed（返回 503）；
 * 2. 非环回来源 IP 被拒绝（返回 403）；
 * 3. 手工伪造 HMAC 签名被拒绝（返回 401）；
 * 4. 合法签名重放同一 Nonce 被拒绝（返回 401）；
 * 5. 非白名单 Origin 拒绝消费（返回 403，且不消耗 token）；
 * 6. 合法签名一次性消费成功（返回 200，不返回 password），二次消费失败（410）。
 */
final class InternalVncRelayApiTest extends TestCase
{
    private const TEST_SECRET = 'test-internal-subsystem-secret-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'idc.internal_subsystem.secret' => self::TEST_SECRET,
            'idc.internal_subsystem.max_skew_seconds' => 60,
            'idc.internal_subsystem.allowed_ips' => ['127.0.0.1', '::1'],
            'app.client_console_url' => 'https://console.example.test',
        ]);
    }

    public function test_empty_internal_secret_fails_closed_with_503(): void
    {
        config(['idc.internal_subsystem.secret' => '']);

        $this->postJson('/api/internal/v1/vnc/consume', [
            'token' => 'any-token',
            'origin' => 'https://console.example.test',
        ])->assertStatus(503);
    }

    public function test_non_loopback_client_ip_is_rejected_with_403(): void
    {
        $body = json_encode(['token' => 'any-token', 'origin' => 'https://console.example.test'], JSON_THROW_ON_ERROR);
        $headers = $this->signedHeaders('POST', '/api/internal/v1/vnc/consume', $body);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($headers), $body)
            ->assertForbidden();
    }

    public function test_forged_signature_is_rejected_with_401(): void
    {
        $body = json_encode(['token' => 'any-token', 'origin' => 'https://console.example.test'], JSON_THROW_ON_ERROR);
        // 攻击者手工拼装伪造签名，不经过 InternalHmacSigner。
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            InternalHmacSigner::HEADER_TIMESTAMP => (string) time(),
            InternalHmacSigner::HEADER_NONCE => 'forged-nonce-12345678',
            InternalHmacSigner::HEADER_SIGNATURE => str_repeat('a', 64),
        ];

        $this->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($headers), $body)
            ->assertUnauthorized();
    }

    public function test_valid_signed_consume_is_single_use_and_blocks_replay_and_bad_origin(): void
    {
        $relayToken = 'relay-fixture-'.bin2hex(random_bytes(8));

        Cache::store('redis_volatile')->put('vnc_token:'.$relayToken, [
            'host' => '1.1.1.1',
            'port' => 6080,
            'path' => '/websockify?token=upstream-abc',
            'encrypt' => '1',
            'origin' => 'https://upstream.example.test',
            'allowed_origin' => 'https://console.example.test',
            'service_id' => 99,
            'password' => 'fixture-pw-'.bin2hex(random_bytes(4)),
            'token_scope' => 'relay',
        ], now()->addMinutes(5));

        // 1. 非白名单 Origin 返回 403 且不消耗 token
        $badOriginBody = json_encode([
            'token' => $relayToken,
            'origin' => 'https://evil.example.test',
        ], JSON_THROW_ON_ERROR);
        $badHeaders = $this->signedHeaders('POST', '/api/internal/v1/vnc/consume', $badOriginBody);

        $this->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($badHeaders), $badOriginBody)
            ->assertForbidden();

        // 2. 合法签名 + 合法 Origin 成功消费，且响应不含明文密码
        $okBody = json_encode([
            'token' => $relayToken,
            'origin' => 'https://console.example.test',
        ], JSON_THROW_ON_ERROR);
        $okHeaders = $this->signedHeaders('POST', '/api/internal/v1/vnc/consume', $okBody);

        $response = $this->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($okHeaders), $okBody);
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.host', '1.1.1.1')
            ->assertJsonPath('data.port', 6080)
            ->assertJsonPath('data.encrypt', '1')
            ->assertJsonPath('data.service_id', 99)
            ->assertJsonMissingPath('data.password');

        // 3. 原样重放同一签名与 Nonce 必须被 401 拒绝
        $this->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($okHeaders), $okBody)
            ->assertUnauthorized();

        // 4. 用全新 Nonce 再次消费同一个 token，必须返回 410（一次性消费生效）
        $secondHeaders = $this->signedHeaders('POST', '/api/internal/v1/vnc/consume', $okBody);
        $this->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($secondHeaders), $okBody)
            ->assertStatus(410);

        // 5. 携带未签名 query 参数必须被 400 拒绝
        $queryHeaders = $this->signedHeaders('POST', '/api/internal/v1/vnc/consume', $okBody);
        $this->call('POST', '/api/internal/v1/vnc/consume?token=injected', [], [], [], $this->toServerHeaders($queryHeaders), $okBody)
            ->assertStatus(400);
    }

    public function test_consume_backfills_default_console_origin_when_cached_token_omits_it(): void
    {
        $relayToken = 'relay-fallback-'.bin2hex(random_bytes(8));
        Cache::store('redis_volatile')->put('vnc_token:'.$relayToken, [
            'host' => '1.1.1.1',
            'port' => 6080,
            'path' => '/websockify?token=upstream-xyz',
            'encrypt' => '1',
            'service_id' => 101,
            'token_scope' => 'relay',
        ], now()->addMinutes(5));

        $body = json_encode([
            'token' => $relayToken,
            'origin' => 'https://console.example.test',
        ], JSON_THROW_ON_ERROR);
        $headers = $this->signedHeaders('POST', '/api/internal/v1/vnc/consume', $body);

        $this->call('POST', '/api/internal/v1/vnc/consume', [], [], [], $this->toServerHeaders($headers), $body)
            ->assertOk()
            ->assertJsonPath('data.allowed_origin', 'https://console.example.test');
    }

    /**
     * @return array<string, string>
     */
    private function signedHeaders(string $method, string $path, string $rawBody): array
    {
        $signer = new InternalHmacSigner(self::TEST_SECRET);

        return array_merge([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], $signer->signHeaders($method, $path, $rawBody));
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function toServerHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            if (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $server[$key] = $value;
            } else {
                $server['HTTP_'.$key] = $value;
            }
        }

        return $server;
    }
}
