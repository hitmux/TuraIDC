<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ServiceStatus;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Ticket\TicketUpstreamCallbackToken;
use App\Services\ZjmfUpstream\ZjmfSyncSignature;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 魔方财务上游 → 本系统（Tura 作为下游）主机状态推送接收端：POST /api/host/sync。
 *
 * 协议对齐魔方 app/zjmf.php pushHostInfo + createSign：
 *   - 验签：strtoupper(md5(json_encode(ksort(['id','token','rand_str'], SORT_STRING))))，
 *     兼容 id 的 int/string 两种 json 形式；
 *   - v2：HMAC-SHA256 + timestamp + nonce，nonce 持久化一次性消费；
 *   - 载荷镜像上游权威状态（domainstatus/nextduedate/连接信息/IP/OS）。
 */
final class ZjmfDownstreamHostSyncTest extends TestCase
{
    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $productIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    private string $currentSuffix = '';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('zjmf_upstream.allow_inbound_legacy_sync_signatures', false);
        config()->set('zjmf_upstream.inbound_legacy_sync_allowed_ips', '127.0.0.1/32,::1/128');
    }

    protected function tearDown(): void
    {
        DB::connection()->table('zjmf_host_sync_events')->whereIn('service_id', $this->serviceIds)->delete();
        DB::connection()->table('services')->whereIn('id', $this->serviceIds)->delete();
        DB::connection()->table('products')->whereIn('id', $this->productIds)->delete();
        DB::connection()->table('users')->whereIn('id', $this->userIds)->delete();

        parent::tearDown();
    }

    #[Test]
    public function host_sync_legacy_signature_is_rejected_when_compatibility_is_disabled(): void
    {
        $service = $this->makeService();
        $payload = $this->basePayload((int) $service->id);
        $payload['signature'] = $this->legacySignature($payload, (int) $service->id, intId: true);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 400);

        $this->assertSame(
            0,
            DB::table('zjmf_host_sync_events')->where('service_id', (int) $service->id)->count()
        );
    }

    #[Test]
    public function host_sync_legacy_signature_is_rejected_without_source_allowlist(): void
    {
        config()->set('zjmf_upstream.allow_inbound_legacy_sync_signatures', true);
        config()->set('zjmf_upstream.inbound_legacy_sync_allowed_ips', '');
        $service = $this->makeService();
        $payload = $this->basePayload((int) $service->id);
        $payload['signature'] = $this->legacySignature($payload, (int) $service->id, intId: true);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    #[Test]
    public function host_sync_legacy_signature_is_rejected_with_an_invalid_source_prefix(): void
    {
        $this->enableLegacyInbound();
        config()->set('zjmf_upstream.inbound_legacy_sync_allowed_ips', '127.0.0.0/invalid');
        $service = $this->makeService();
        $payload = $this->basePayload((int) $service->id);
        $payload['signature'] = $this->legacySignature($payload, (int) $service->id, intId: true);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 400);

        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->fresh()->status);
        $this->assertDatabaseMissing('zjmf_host_sync_events', ['service_id' => (int) $service->id]);
    }

    #[Test]
    public function host_sync_push_mirrors_upstream_state_with_int_id_signature(): void
    {
        $this->enableLegacyInbound();
        $service = $this->makeService();

        $payload = $this->basePayload((int) $service->id);
        $payload = $this->legacyFullPayload($payload, (int) $service->id);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('service_id', (int) $service->id);

        $service->refresh();
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $this->assertSame('资源超配', (string) $service->suspended_reason);
        $this->assertSame('203.0.113.77', (string) ($service->provision_data['dedicated_ip'] ?? ''));
        $this->assertSame(['203.0.113.77', '203.0.113.78'], array_values((array) ($service->provision_data['assigned_ips'] ?? [])));
        $this->assertSame('Ubuntu 24.04', (string) ($service->provision_data['os'] ?? ''));
        $this->assertSame('sync-'.$this->suffixLocal().'.example.test', (string) $service->domain);

        $connection = json_decode((string) Crypt::decryptString((string) $service->provision_data['connection_secret']), true);
        $this->assertSame('upstream-user', (string) ($connection['username'] ?? ''));
        $this->assertSame('NewPass@123', (string) ($connection['password'] ?? ''));
        $this->assertSame(2222, (int) ($connection['port'] ?? 0));
    }

    #[Test]
    public function host_sync_push_accepts_string_id_signature(): void
    {
        $this->enableLegacyInbound();
        $service = $this->makeService();

        $payload = $this->basePayload((int) $service->id);
        $payload = $this->legacyFullPayload($payload, (int) $service->id);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200);
    }

    #[Test]
    public function host_sync_accepts_original_v2_payload_without_event_id(): void
    {
        $service = $this->makeService();
        $token = TicketUpstreamCallbackToken::forServiceId((int) $service->id);
        // 手工构造既有 3.8.0 信封，不使用会自动补 event_id 的 signV2。
        $payload = array_merge($this->basePayload((int) $service->id), [
            'signature_version' => '2',
            'timestamp' => time(),
            'nonce' => bin2hex(random_bytes(16)),
        ]);
        $payload['signature'] = strtoupper(hash_hmac('sha256', ZjmfSyncSignature::canonicalPayload($payload), $token));

        $this->postJson('/api/host/sync', $payload)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('duplicate', false);
        $this->postJson('/api/host/sync', $payload)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('duplicate', true);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->fresh()->status);
        $this->assertSame(1, DB::table('zjmf_host_sync_events')->where('service_id', $service->id)->count());
    }

    #[Test]
    public function host_sync_resigned_event_requires_the_same_business_payload(): void
    {
        $service = $this->makeService();
        $token = TicketUpstreamCallbackToken::forServiceId((int) $service->id);
        $payload = $this->basePayload((int) $service->id) + ['event_id' => 'host-'.$this->suffixLocal()];
        $first = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $retry = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $this->assertNotSame($first['nonce'], $retry['nonce']);

        $this->postJson('/api/host/sync', $first)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('duplicate', false);
        $this->postJson('/api/host/sync', $retry)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('duplicate', true);
        foreach (['domain' => 'changed.example.test', 'domainstatus' => 'Deleted', 'password' => 'Changed-password'] as $field => $value) {
            $conflict = array_replace($payload, [$field => $value]);
            $this->postJson('/api/host/sync', array_merge($conflict, ZjmfSyncSignature::signV2($conflict, $token)))
                ->assertOk()->assertJsonPath('status', 400);
        }

        $service->refresh();
        $this->assertSame($payload['domain'], $service->domain);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $service->status);
        $connection = json_decode(Crypt::decryptString($service->provision_data['connection_secret']), true);
        $this->assertSame($payload['password'], $connection['password']);
        $event = DB::table('zjmf_host_sync_events')->where('service_id', $service->id)->sole();
        $this->assertNotNull($event->business_hash);
    }

    #[Test]
    public function historical_host_event_only_accepts_an_exact_payload_retry(): void
    {
        $service = $this->makeService();
        $token = TicketUpstreamCallbackToken::forServiceId((int) $service->id);
        $payload = $this->basePayload((int) $service->id) + ['event_id' => 'historical-'.$this->suffixLocal()];
        $first = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $this->postJson('/api/host/sync', $first)->assertOk()->assertJsonPath('status', 200);
        DB::table('zjmf_host_sync_events')->where('service_id', $service->id)->update(['business_hash' => null]);

        $this->postJson('/api/host/sync', $first)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('duplicate', true);
        $this->postJson('/api/host/sync', array_merge($payload, ZjmfSyncSignature::signV2($payload, $token)))
            ->assertOk()->assertJsonPath('status', 400);
        $this->assertSame(1, DB::table('zjmf_host_sync_events')->where('service_id', $service->id)->count());
    }

    #[Test]
    public function host_sync_v2_signature_accepts_once_and_rejects_nonce_replay(): void
    {
        $service = $this->makeService();
        $token = TicketUpstreamCallbackToken::forServiceId((int) $service->id);
        $payload = $this->basePayload((int) $service->id);
        $payload = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('duplicate', false);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('duplicate', true);

        $this->assertSame(
            1,
            DB::table('zjmf_host_sync_events')->where('service_id', (int) $service->id)->count()
        );
    }

    #[Test]
    public function host_sync_v2_distinct_nonce_with_same_business_payload_is_processed_as_distinct_events(): void
    {
        $service = $this->makeService();
        $token = TicketUpstreamCallbackToken::forServiceId((int) $service->id);
        $payload = $this->basePayload((int) $service->id);

        $first = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $second = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));

        $this->postJson('/api/host/sync', $first)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('duplicate', false);

        $this->postJson('/api/host/sync', $second)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('duplicate', false);

        $this->assertSame(
            2,
            DB::table('zjmf_host_sync_events')->where('service_id', (int) $service->id)->count()
        );
    }

    #[Test]
    public function host_sync_v2_rejects_stale_timestamp_and_tampered_payload(): void
    {
        $service = $this->makeService();
        $token = TicketUpstreamCallbackToken::forServiceId((int) $service->id);
        $payload = $this->basePayload((int) $service->id);

        $stale = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $stale['timestamp'] = now()->subMinutes(10)->timestamp;
        $stale['signature'] = strtoupper(hash_hmac(
            'sha256',
            ZjmfSyncSignature::canonicalPayload($stale),
            $token
        ));
        $this->postJson('/api/host/sync', $stale)
            ->assertOk()
            ->assertJsonPath('status', 400);

        $valid = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $valid['domain'] = 'tampered.example.test';
        $this->postJson('/api/host/sync', $valid)
            ->assertOk()
            ->assertJsonPath('status', 400);

        $this->assertSame(
            0,
            DB::table('zjmf_host_sync_events')->where('service_id', (int) $service->id)->count()
        );
    }

    #[Test]
    public function host_sync_legacy_repeated_payload_isolated_and_idempotent(): void
    {
        $this->enableLegacyInbound();
        $service = $this->makeService();
        $payload = $this->basePayload((int) $service->id);
        $payload = $this->legacyFullPayload($payload, (int) $service->id);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('duplicate', false);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('duplicate', true);

        $this->assertSame(
            1,
            DB::table('zjmf_host_sync_events')
                ->where('service_id', (int) $service->id)
                ->where('signature_version', ZjmfSyncSignature::VERSION_LEGACY_FULL)
                ->count()
        );
    }

    #[Test]
    public function host_sync_push_rejects_invalid_signature(): void
    {
        $service = $this->makeService();

        $payload = $this->basePayload((int) $service->id);
        $payload['signature'] = strtoupper(Str::random(32));

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 400);

        $service->refresh();
        $this->assertSame(ServiceStatus::ACTIVE, (int) $service->status);
    }

    #[Test]
    public function host_sync_push_terminate_marks_service_cancelled(): void
    {
        $this->enableLegacyInbound();
        $service = $this->makeService();

        $payload = $this->basePayload((int) $service->id);
        $payload['domainstatus'] = 'Deleted';
        $payload['type'] = 'terminate';
        $payload = $this->legacyFullPayload($payload, (int) $service->id);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200);

        $service->refresh();
        $this->assertSame(ServiceStatus::CANCELLED, (int) $service->status);
    }

    #[Test]
    public function host_sync_push_for_missing_service_is_rejected(): void
    {
        $this->enableLegacyInbound();
        $payload = $this->basePayload(999999999);
        $payload['signature'] = $this->legacySignature($payload, 999999999, intId: true);

        $this->postJson('/api/host/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 400);
    }

    /**
     * @return array<string, mixed>
     */
    private function basePayload(int $serviceId): array
    {
        return [
            'id' => $serviceId,
            'host_id' => 8801,
            'domain' => 'sync-'.$this->suffixLocal().'.example.test',
            'username' => 'upstream-user',
            'password' => 'NewPass@123',
            'dedicatedip' => '203.0.113.77',
            'assignedips' => '203.0.113.77,203.0.113.78',
            'port' => 2222,
            'os' => 'Ubuntu 24.04',
            'domainstatus' => 'Suspended',
            'suspendreason' => '资源超配',
            'nextduedate' => '2026-10-25',
            'type' => 'suspend',
            'rand_str' => Str::lower(Str::random(6)),
        ];
    }

    private function legacySignature(array $payload, int $serviceId, bool $intId): string
    {
        $signed = [
            'id' => $intId ? $serviceId : (string) $serviceId,
            'token' => TicketUpstreamCallbackToken::forServiceId($serviceId),
            'rand_str' => (string) $payload['rand_str'],
        ];
        ksort($signed, SORT_STRING);

        return strtoupper(md5((string) json_encode($signed)));
    }

    /** @param array<string, mixed> $payload */
    private function legacyFullPayload(array $payload, int $serviceId): array
    {
        return array_merge(
            $payload,
            ZjmfSyncSignature::signLegacyFull(
                $payload,
                TicketUpstreamCallbackToken::forServiceId($serviceId),
                'host-sync-'.$serviceId.'-'.$this->suffixLocal()
            )
        );
    }

    private function enableLegacyInbound(): void
    {
        config()->set('zjmf_upstream.allow_inbound_legacy_sync_signatures', true);
        config()->set('zjmf_upstream.inbound_legacy_sync_allowed_ips', '127.0.0.1/32,::1/128');
    }

    private function makeService(): Service
    {
        $this->currentSuffix = '';
        $suffix = $this->suffixLocal();

        $user = User::query()->create([
            'email' => "host-sync-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $this->userIds[] = (int) $user->id;

        $product = Product::query()->create([
            'name' => 'Host Sync Product '.$suffix,
            'product_type' => 'server',
            'pricing' => ['monthly' => '30.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);
        $this->productIds[] = (int) $product->id;

        $service = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Host Sync Service '.$suffix,
            'domain' => 'sync-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '30.00',
            'status' => ServiceStatus::ACTIVE,
            'locked_pricing' => [],
            'provision_data' => [
                'upstream_host_id' => 8800,
                'dedicated_ip' => '203.0.113.9',
                'assigned_ips' => ['203.0.113.9'],
                'os' => 'Debian 12',
                'connection_secret' => Crypt::encryptString((string) json_encode([
                    'hostname' => 'sync-'.$suffix.'.example.test',
                    'username' => 'root',
                    'password' => 'OldPass@123',
                    'port' => 22,
                ])),
            ],
            'expires_at' => now()->addDays(3),
            'auto_renew' => 0,
        ]);
        $this->serviceIds[] = (int) $service->id;

        return $service;
    }

    private function suffixLocal(): string
    {
        if ($this->currentSuffix === '') {
            $this->currentSuffix = strtolower(bin2hex(random_bytes(5)));
        }

        return $this->currentSuffix;
    }
}
