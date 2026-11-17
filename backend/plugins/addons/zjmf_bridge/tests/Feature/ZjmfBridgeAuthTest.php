<?php

declare(strict_types=1);

namespace Tests\Feature;

require_once __DIR__.'/../Support/InstallsZjmfBridgeAddon.php';

use App\Models\User;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InstallsZjmfBridgeAddon;
use Tests\TestCase;

class ZjmfBridgeAuthTest extends TestCase
{
    use DatabaseTransactions;
    use InstallsZjmfBridgeAddon;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'zjmf_bridge.enabled' => true,
            'zjmf_bridge.app_id' => 'zjmf-test',
            'zjmf_bridge.secret' => 'zjmf-test-secret',
            'zjmf_bridge.allowed_ips' => [],
            'zjmf_bridge.signature_tolerance' => 300,
            'zjmf_bridge.token_ttl' => 7200,
            'zjmf_bridge.system_scopes' => ['auth.login'],
        ]);
        $this->installZjmfBridgeAddon();
    }

    public function test_login_api_issues_zjmf_jwt_without_exposing_sanctum_token(): void
    {
        $user = $this->createClientUser();
        $payload = [
            'account' => (string) $user->email,
            'password' => 'Secret123!',
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $response = $this
            ->withHeaders($this->signedHeaders('POST', '/zjmf/v1/login_api', body: $body ?: ''))
            ->postJson('/zjmf/v1/login_api', $payload);

        $response
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('msg', '登录成功')
            ->assertJsonPath('data.token_type', 'JWT')
            ->assertJsonPath('data.expires_in', 7200)
            ->assertJsonPath('data.user.id', (int) $user->id)
            ->assertJsonPath('data.user.email', (string) $user->email);

        $jwt = (string) $response->json('data.jwt');
        $this->assertStringContainsString('.', $jwt);
        $this->assertStringNotContainsString('|', $jwt);
        $this->assertSame($jwt, $response->json('data.token'));
        $this->assertSame(0, PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', (int) $user->id)
            ->where('name', 'client-token')
            ->count());

        $this
            ->withHeaders(['Authorization' => 'JWT '.$jwt])
            ->get('/zjmf/v1/user', ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('data.client.id', (int) $user->id)
            ->assertJsonPath('data.client.email', (string) $user->email)
            ->assertJsonPath('data.client.credit', (string) $user->balance);
    }

    public function test_user_route_rejects_invalid_zjmf_jwt(): void
    {
        $this
            ->withHeaders(['Authorization' => 'JWT invalid-token'])
            ->get('/zjmf/v1/user', ['Accept' => 'application/json'])
            ->assertStatus(401)
            ->assertJsonPath('status', 401)
            ->assertJsonPath('msg', '未登录或登录已过期');
    }

    public function test_pending_password_login_cannot_obtain_api_jwt(): void
    {
        $user = $this->createClientUser();
        $user->forceFill(['api_access_status' => 'pending'])->save();
        $payload = ['account' => $user->email, 'password' => 'Secret123!'];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->withHeaders($this->signedHeaders('POST', '/zjmf/v1/login_api', body: $body ?: ''))
            ->postJson('/zjmf/v1/login_api', $payload);
        $this->assertNotSame(200, $response->json('status'));
        $response->assertJsonMissingPath('data.jwt')->assertJsonMissingPath('jwt');
    }

    public function test_api_key_rotation_invalidates_old_key_and_issued_jwt(): void
    {
        $user = $this->createClientUser();
        Sanctum::actingAs($user);
        $this->postJson('/api/v2/client/agent/apply')->assertOk();
        $first = $this->getJson('/api/v2/client/agent/info')->assertOk();
        $key = $first->json('data.secret');
        $this->assertNotEmpty($key);
        $stored = DB::table('agent_applications')->where('user_id', $user->id)->first();
        $this->assertNull($stored->api_key);
        $this->assertStringNotContainsString($key, $stored->api_key_ciphertext);
        $login = $this->postJson('/zjmf/v1/zjmf_api_login', ['api_key' => $key])->assertOk()->assertJsonPath('status', 200);
        $jwt = $login->json('jwt');
        $this->assertNotEmpty($jwt);
        $this->postJson('/api/v2/client/agent/rotate')->assertOk();
        $this->withHeaders(['Authorization' => 'JWT '.$jwt])->getJson('/zjmf/v1/user')->assertUnauthorized();
        $this->postJson('/zjmf/v1/zjmf_api_login', ['api_key' => $key])->assertJsonPath('status', 400);
    }

    public function test_legacy_plaintext_keys_are_migrated_idempotently_without_approving_access(): void
    {
        $user = $this->createClientUser();
        $user->forceFill(['api_access_status' => 'none', 'api_access_version' => 0])->save();
        $key = bin2hex(random_bytes(32));
        $id = DB::table('agent_applications')->insertGetId(['user_id' => $user->id, 'status' => 'approved', 'api_key' => $key]);
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_17_000001_protect_agent_api_credentials.php';
        $applicationKey = config('app.key');
        config(['app.key' => '']);
        Crypt::clearResolvedInstance('encrypter');
        app()->forgetInstance('encrypter');
        try {
            $migration->up();
            $this->fail('缺少加密密钥时迁移必须拒绝');
        } catch (MissingAppKeyException) {
            $this->assertSame($key, DB::table('agent_applications')->find($id)->api_key);
        } finally {
            config(['app.key' => $applicationKey]);
            Crypt::clearResolvedInstance('encrypter');
            app()->forgetInstance('encrypter');
        }
        $migration->up();
        $stored = DB::table('agent_applications')->find($id);
        $this->assertNull($stored->api_key);
        $this->assertSame(hash('sha256', $key), $stored->api_key_hash);
        $this->assertSame($key, Crypt::decryptString($stored->api_key_ciphertext));
        $migration->up();
        $this->assertSame($stored->api_key_ciphertext, DB::table('agent_applications')->find($id)->api_key_ciphertext);
        $this->assertSame('none', $user->fresh()->api_access_status);
        $this->postJson('/zjmf/v1/zjmf_api_login', ['api_key' => $key])->assertJsonPath('status', 403);
    }

    private function createClientUser(): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->forceCreate([
            'api_access_status' => 'approved',
            'api_access_version' => 1,
            'email' => 'zjmf-client-'.$suffix.'@example.com',
            'phone' => '139'.random_int(10000000, 99999999),
            'password' => 'Secret123!',
            'nickname' => 'ZJMF Client',
            'status' => 1,
            'login_email_alert' => 0,
            'login_notify' => 0,
            'login_location_alert' => 0,
            'password_change_alert' => 0,
            'phone_change_alert' => 0,
            'email_change_alert' => 0,
            'marketing_alert' => 0,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function signedHeaders(
        string $method,
        string $path,
        string $body = '',
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        $timestamp ??= time();
        $nonce ??= 'nonce-'.bin2hex(random_bytes(8));
        $canonical = implode("\n", [
            strtoupper($method),
            $path,
            '',
            hash('sha256', $body),
            (string) $timestamp,
            $nonce,
        ]);

        return [
            'X-ZJMF-App-Id' => 'zjmf-test',
            'X-ZJMF-Timestamp' => (string) $timestamp,
            'X-ZJMF-Nonce' => $nonce,
            'X-ZJMF-Signature' => hash_hmac('sha256', $canonical, 'zjmf-test-secret'),
        ];
    }
}
