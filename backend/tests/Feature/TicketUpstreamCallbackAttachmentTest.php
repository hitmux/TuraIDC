<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\ProductType;
use App\Constants\UserNotificationType;
use App\Models\AdminUser;
use App\Models\FirstProductGroup;
use App\Models\IntegrationPlugin;
use App\Models\Product;
use App\Models\Role;
use App\Models\SecondProductGroup;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\ThirdProductGroup;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\TicketReplyDelivery;
use App\Models\TicketUpstreamBinding;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Ticket\TicketUpstreamCallbackToken;
use App\Services\Upstream\ProviderKey;
use App\Services\ZjmfUpstream\ZjmfSyncSignature;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class TicketUpstreamCallbackAttachmentTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (File::exists($path)) {
                File::delete($path);
            }
        }
        parent::tearDown();
    }

    public function test_original_v2_callback_without_event_id_uses_the_stable_reply_id(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $token = TicketUpstreamCallbackToken::forServiceId($serviceId);
        // 不使用更新后的 signV2，确保既有只有 rid 的完整 HMAC 协议仍可接收。
        $payload = [
            'id' => (string) $serviceId,
            'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'rid' => 'original-v2-'.$this->suffix(),
            'content' => '原版 v2 回复',
            'signature_version' => '2',
            'timestamp' => time(),
            'nonce' => bin2hex(random_bytes(16)),
            'rand_str' => $this->suffix(),
        ];
        $payload['signature'] = strtoupper(hash_hmac('sha256', ZjmfSyncSignature::canonicalPayload($payload), $token));
        $replyId = $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('data.duplicate', false)->json('data.reply_id');
        $payload['nonce'] = bin2hex(random_bytes(16));
        $payload['signature'] = strtoupper(hash_hmac('sha256', ZjmfSyncSignature::canonicalPayload($payload), $token));
        $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()
            ->assertJsonPath('status', 200)->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);
        $this->assertSame(1, $ticket->replies()->count());
    }

    public function test_v2_on_legacy_url_is_persistent_idempotent_and_rejects_nonce_rebinding(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $payload = ['id' => (string) $serviceId, 'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'event_id' => 'event-'.$this->suffix(), 'content' => '完整载荷签名回复'];
        $token = TicketUpstreamCallbackToken::forServiceId($serviceId);
        $payload = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $first = $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()->assertJsonPath('status', 200);
        $replyId = $first->json('data.reply_id');
        Cache::flush();
        $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);
        $payload['content'] = '不同内容';
        $payload['signature'] = strtoupper(hash_hmac('sha256', ZjmfSyncSignature::canonicalPayload($payload), $token));
        $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame(1, TicketReply::query()->where('ticket_id', $ticket->id)->count());
    }

    public function test_v2_on_legacy_url_matches_resigned_retries_by_stable_reply_id(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $binding = $ticket->upstreamBinding;
        $payload = ['id' => (string) $serviceId, 'tid' => (string) $binding->upstream_ticket_id,
            'rid' => 'reply-'.$this->suffix(), 'content' => '重签后仍是同一条回复'];
        $token = TicketUpstreamCallbackToken::forServiceId($serviceId);
        $first = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $retry = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
        $this->assertNotSame($first['nonce'], $retry['nonce']);
        $replyId = $this->postJson('/api/ticket_reply/sync', $first)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', false)->json('data.reply_id');
        $this->postJson('/api/ticket_reply/sync', $retry)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);

        $this->assertSame(2, DB::table('ticket_callback_receipts')
            ->where('binding_id', $binding->id)
            ->where('reply_id', $replyId)->count());

        $conflict = array_replace($payload, ['content' => '相同事件号不能替换内容']);
        $this->postJson('/api/ticket_reply/sync', array_merge($conflict, ZjmfSyncSignature::signV2($conflict, $token)))
            ->assertOk()->assertJsonPath('status', 400);
        $this->assertSame(1, $ticket->replies()->count());
        $this->assertSame(1, UserNotification::query()->where('user_id', $ticket->user_id)
            ->where('type', UserNotificationType::TICKET_STAFF_REPLY)->count());
    }

    public function test_stable_reply_id_deduplicates_across_both_signature_versions(): void
    {
        foreach ([false, true] as $v2First) {
            [$ticket, $serviceId] = $this->createBindingFixture();
            $binding = $ticket->upstreamBinding;
            $payload = [
                'id' => (string) $serviceId, 'tid' => (string) $binding->upstream_ticket_id,
                'rid' => 'reply-'.$this->suffix(), 'content' => '签名协议切换后重试',
            ];
            $token = TicketUpstreamCallbackToken::forServiceId($serviceId);
            $legacy = array_merge($payload, ZjmfSyncSignature::signLegacyFull($payload, $token));
            $v2 = array_merge($payload, ZjmfSyncSignature::signV2($payload, $token));
            [$first, $retry] = $v2First ? [$v2, $legacy] : [$legacy, $v2];

            $replyId = $this->postJson('/api/ticket_reply/sync', $first)->assertOk()->assertJsonPath('status', 200)
                ->assertJsonPath('data.duplicate', false)->json('data.reply_id');
            foreach ([$retry, $v2] as $signed) {
                $this->postJson('/api/ticket_reply/sync', $signed)->assertOk()->assertJsonPath('status', 200)
                    ->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);
            }

            $this->assertSame(1, $ticket->replies()->count());
            $this->assertSame(1, UserNotification::query()->where('user_id', $ticket->user_id)
                ->where('type', UserNotificationType::TICKET_STAFF_REPLY)->count());
            $this->assertDatabaseHas('ticket_callback_receipts', ['binding_id' => $binding->id, 'reply_id' => $replyId]);
        }
    }

    public function test_v2_does_not_reuse_a_legacy_event_id_from_another_ticket(): void
    {
        [$legacyTicket, $legacyServiceId] = $this->createBindingFixture();
        [$v2Ticket, $v2ServiceId] = $this->createBindingFixture();
        $payload = ['event_id' => 'shared-'.$this->suffix(), 'content' => '不同工单使用同一个事件标识'];

        $legacy = $payload + ['id' => (string) $legacyServiceId, 'tid' => $legacyTicket->upstreamBinding->upstream_ticket_id];
        $legacy = array_merge($legacy, ZjmfSyncSignature::signLegacyFull($legacy, TicketUpstreamCallbackToken::forServiceId($legacyServiceId)));
        $legacyReplyId = $this->postJson('/api/ticket_reply/sync', $legacy)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', false)->json('data.reply_id');
        TicketReplyDelivery::query()->where('ticket_reply_id', $legacyReplyId)->update([
            'remote_event_id' => $payload['event_id'],
            'idempotency_key' => 'inbound:'.$payload['event_id'],
        ]);

        $v2 = $payload + ['id' => (string) $v2ServiceId, 'tid' => $v2Ticket->upstreamBinding->upstream_ticket_id];
        $v2 += ZjmfSyncSignature::signV2($v2, TicketUpstreamCallbackToken::forServiceId($v2ServiceId));
        $replyId = $this->postJson('/api/ticket_reply/sync', $v2)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', false)->json('data.reply_id');

        $this->assertSame((int) $v2Ticket->id, (int) TicketReply::query()->findOrFail($replyId)->ticket_id);
    }

    public function test_legacy_callbacks_store_the_same_explicit_event_id_independently_per_binding(): void
    {
        $eventId = 'shared-'.$this->suffix();
        foreach ([$this->createBindingFixture(), $this->createBindingFixture()] as [$ticket, $serviceId]) {
            $binding = $ticket->upstreamBinding;
            $payload = [
                'id' => (string) $serviceId,
                'tid' => $binding->upstream_ticket_id,
                'event_id' => $eventId,
                'content' => '按绑定记录工单回复',
            ];
            $signed = array_merge($payload, ZjmfSyncSignature::signLegacyFull($payload, TicketUpstreamCallbackToken::forServiceId($serviceId)));
            $replyId = $this->postJson('/api/ticket_reply/sync', $signed)->assertOk()->assertJsonPath('status', 200)
                ->assertJsonPath('data.duplicate', false)->json('data.reply_id');
            $this->postJson('/api/ticket_reply/sync', $signed)->assertOk()->assertJsonPath('status', 200)
                ->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);

            $scopedKey = hash('sha256', $binding->id.'|'.$eventId);
            $this->assertSame((int) $replyId, (int) $ticket->replies()->sole()->id);
            $this->assertDatabaseHas('ticket_reply_deliveries', [
                'ticket_reply_id' => $replyId,
                'remote_event_id' => $scopedKey,
                'idempotency_key' => 'inbound:'.$scopedKey,
            ]);
        }
    }

    public function test_historical_legacy_reply_requires_matching_v2_content_and_does_not_consume_conflicting_nonce(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $binding = $ticket->upstreamBinding;
        $token = TicketUpstreamCallbackToken::forServiceId($serviceId);
        $filename = 'historical-'.$this->suffix().'.png';
        $otherFilename = 'other-'.$this->suffix().'.png';
        foreach ([$filename, $otherFilename] as $name) {
            $path = storage_path('app/private/tickets/upstream/'.$name);
            File::ensureDirectoryExists(dirname($path));
            File::put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII='));
            $this->paths[] = $path;
        }

        $payload = [
            'id' => (string) $serviceId,
            'tid' => $binding->upstream_ticket_id,
            'event_id' => 'historical-'.$this->suffix(),
            'content' => '<p>已保存的正文</p>',
            'admin_name' => '上游客服甲',
            'attachment' => [['savename' => $filename, 'name' => '凭证.png']],
        ];
        $legacy = array_merge($payload, ZjmfSyncSignature::signLegacyFull($payload, $token));
        $replyId = $this->postJson('/api/ticket_reply/sync', $legacy)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', false)->json('data.reply_id');
        TicketReplyDelivery::query()->where('ticket_reply_id', $replyId)->update([
            'remote_event_id' => $payload['event_id'],
            'idempotency_key' => 'inbound:'.$payload['event_id'],
        ]);

        $v2 = array_replace($payload, [
            'content' => '已保存的正文',
            'attachment' => [['save_name' => $filename, 'name' => '目录/凭证.png']],
        ]);
        $v2 += ZjmfSyncSignature::signV2($v2, $token);
        foreach ([
            ['content' => '不同正文'],
            ['attachment' => [['save_name' => $otherFilename, 'name' => '凭证.png']]],
            ['admin_name' => '上游客服乙'],
        ] as $changes) {
            $conflict = array_replace($v2, $changes);
            $conflict['signature'] = strtoupper(hash_hmac('sha256', ZjmfSyncSignature::canonicalPayload($conflict), $token));
            $this->postJson('/api/ticket_reply/sync', $conflict)->assertOk()->assertJsonPath('status', 400)
                ->assertJsonPath('msg', '回调事件与原回复内容不一致');
            $this->assertSame(1, DB::table('ticket_callback_receipts')->where('binding_id', $binding->id)->count());
        }

        $this->postJson('/api/ticket_reply/sync', $v2)->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);
        $this->assertDatabaseHas('ticket_callback_receipts', ['binding_id' => $binding->id, 'reply_id' => $replyId]);
        $reply = $ticket->replies()->sole();
        $this->assertSame('已保存的正文', $reply->content);
        $this->assertSame('private/tickets/upstream/'.$filename, $reply->attachments[0]['path']);
        $this->assertSame(1, UserNotification::query()->where('user_id', $ticket->user_id)
            ->where('type', UserNotificationType::TICKET_STAFF_REPLY)->count());
    }

    public function test_v2_on_legacy_url_requires_stable_event_id_without_consuming_nonce(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $payload = ['id' => (string) $serviceId, 'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'content' => '缺少事件标识'];
        $signed = array_merge($payload, ZjmfSyncSignature::signV2($payload, TicketUpstreamCallbackToken::forServiceId($serviceId)));
        unset($signed['event_id']);
        $signed['signature'] = strtoupper(hash_hmac('sha256', ZjmfSyncSignature::canonicalPayload($signed), TicketUpstreamCallbackToken::forServiceId($serviceId)));
        $this->postJson('/api/ticket_reply/sync', $signed)->assertOk()->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '缺少上游工单事件标识 event_id 或 rid');
        $this->assertSame(0, DB::table('ticket_callback_receipts')->where('binding_id', $ticket->upstreamBinding->id)->count());
        $this->assertSame(0, $ticket->replies()->count());
    }

    public function test_modern_callback_uses_its_own_hmac_and_explicit_event_id(): void
    {
        [$ticket] = $this->createBindingFixture();
        $secret = bin2hex(random_bytes(32));
        $this->assertTrue((bool) config('ticket_upstream.callback_require_freshness'));
        config(['ticket_upstream.callback_secret' => $secret, 'ticket_upstream.callback_require_freshness' => false]);
        $payload = ['tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'content' => '现代入口仍使用自己的签名', 'signature_version' => '2'];
        $sign = static function (array $payload) use ($secret): array {
            ksort($payload);
            $payload['signature'] = hash_hmac('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);

            return $payload;
        };
        $first = $sign($payload + ['event_id' => 'modern-'.$this->suffix()]);
        $second = $sign($payload + ['event_id' => 'modern-'.$this->suffix()]);
        $path = '/api/v2/client/tickets/upstream/replies';
        $replyId = $this->postJson($path, $first)->assertOk()->assertJsonPath('data.duplicate', false)->json('data.reply_id');
        $this->postJson($path, $first)->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reply_id', $replyId);
        $this->postJson($path, $second)->assertOk()->assertJsonPath('data.duplicate', false);
        $this->postJson($path, $sign(array_replace($payload, ['content' => ['invalid']])))->assertUnauthorized();
        $this->postJson($path, $sign($payload + ['admin_name' => ['invalid']]))->assertUnauthorized();
        $this->assertSame(0, DB::table('ticket_callback_receipts')->where('binding_id', $ticket->upstreamBinding->id)->count());
        $this->assertSame(2, $ticket->replies()->count());

        config(['ticket_upstream.callback_require_freshness' => true]);
        $third = $payload + ['event_id' => 'modern-'.$this->suffix()];
        $this->postJson($path, $sign($third))->assertUnauthorized();
        $nonce = bin2hex(random_bytes(16));
        $this->postJson($path, $sign($third + ['timestamp' => time() - 301, 'nonce' => $nonce]))->assertUnauthorized();
        $fresh = $sign($third + ['timestamp' => time(), 'nonce' => $nonce]);
        $this->postJson($path, $fresh)->assertOk()->assertJsonPath('data.duplicate', false);
        $this->postJson($path, $fresh)->assertUnauthorized();
        $this->assertSame(3, $ticket->replies()->count());
    }

    public function test_ticket_callback_rejects_identity_only_legacy_signatures(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $payload = [
            'id' => (string) $serviceId,
            'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'rand_str' => $this->suffix(),
            'content' => '旧版签名回调',
        ];
        $payload['signature'] = $this->legacySignature($payload, $serviceId);

        $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()->assertJsonPath('status', 400)
            ->assertJsonPath('msg', '签名验证失败');
        $this->postJson('/api/ticket_reply/sync', $payload + ['signature_version' => 'legacy'])
            ->assertOk()->assertJsonPath('status', 400)->assertJsonPath('msg', '签名验证失败');
        $this->assertSame(0, $ticket->replies()->count());
        $this->assertSame(0, DB::table('ticket_callback_receipts')->where('binding_id', $ticket->upstreamBinding->id)->count());
    }

    public function test_v2_transaction_failure_does_not_consume_nonce(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $filename = 'retry-'.$this->suffix().'.png';
        $payload = ['id' => (string) $serviceId, 'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'event_id' => 'retry-'.$this->suffix(), 'content' => '失败后重试', 'attachment' => [['savename' => $filename]]];
        $payload = array_merge($payload, ZjmfSyncSignature::signV2($payload, TicketUpstreamCallbackToken::forServiceId($serviceId)));
        $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()->assertJsonPath('status', 400);
        $this->assertSame(0, DB::table('ticket_callback_receipts')->where('binding_id', $ticket->upstreamBinding->id)->count());
        $file = storage_path('app/private/tickets/upstream/'.$filename);
        File::ensureDirectoryExists(dirname($file));
        File::put($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII='));
        $this->paths[] = $file;
        $this->postJson('/api/ticket_reply/sync', $payload)->assertOk()->assertJsonPath('status', 200);
    }

    public function test_upstream_callback_local_attachment_is_visible_in_client_replies(): void
    {
        [$ticket, $serviceId, $supplier] = $this->createBindingFixture();
        $filename = 'callback-'.$this->suffix().'.png';
        $absolutePath = storage_path('app/private/tickets/upstream/'.$filename);
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII='));
        $this->paths[] = $absolutePath;

        $payload = [
            'id' => (string) $serviceId,
            'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'rid' => 'remote-reply-'.Str::lower(Str::random(8)),
            'rand_str' => Str::lower(Str::random(12)),
            'content' => '',
            'attachment' => [['savename' => $filename, 'name' => '上游图片.png']],
            'admin_name' => '上游客服',
        ];
        $payload = array_merge($payload, ZjmfSyncSignature::signLegacyFull($payload, TicketUpstreamCallbackToken::forServiceId($serviceId)));

        $response = $this->postJson('/api/ticket_reply/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200);

        $reply = TicketReply::query()->findOrFail($response->json('data.reply_id'));
        $this->assertSame('private/tickets/upstream/'.$filename, $reply->attachments[0]['path']);

        Sanctum::actingAs($ticket->user);
        $clientReplies = $this->getJson('/api/v2/client/tickets/'.$ticket->id.'/replies?page=1&page_size=100')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.list.0.attachments.0.name', '上游图片.png')
            ->assertJsonPath('data.list.0.attachments.0.type', 'image')
            ->assertJsonPath('data.list.0.attachments.0.deleted', false);
        $clientUrl = (string) $clientReplies->json('data.list.0.attachments.0.url');
        $this->assertStringContainsString('/api/secure-assets/view', $clientUrl);

        Sanctum::actingAs($this->createAdmin());
        $adminReplies = $this->getJson('/api/v2/admin/tickets/'.$ticket->id.'/replies?page=1&page_size=100')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.list.0.attachments.0.name', '上游图片.png');
        $adminUrl = (string) $adminReplies->json('data.list.0.attachments.0.url');
        $this->assertStringContainsString('/api/secure-assets/view', $adminUrl);
    }

    public function test_upstream_callback_single_attachment_object_is_visible_in_admin_replies(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $filename = 'callback-object-'.$this->suffix().'.png';
        $absolutePath = storage_path('app/private/tickets/upstream/'.$filename);
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII='));
        $this->paths[] = $absolutePath;

        $payload = [
            'id' => (string) $serviceId,
            'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'rid' => 'remote-object-'.$this->suffix(),
            'rand_str' => Str::lower(Str::random(12)),
            'content' => '图片回调',
            'attachment' => ['savename' => $filename, 'name' => '对象图片.png'],
            'admin_name' => '上游客服',
        ];
        $payload = array_merge($payload, ZjmfSyncSignature::signLegacyFull($payload, TicketUpstreamCallbackToken::forServiceId($serviceId)));

        $response = $this->postJson('/api/ticket_reply/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200);

        $reply = TicketReply::query()->findOrFail($response->json('data.reply_id'));
        $this->assertCount(1, $reply->attachments);

        Sanctum::actingAs($this->createAdmin());
        $adminReplies = $this->getJson('/api/v2/admin/tickets/'.$ticket->id.'/replies?page=1&page_size=100')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.list.0.attachments.0.name', '对象图片.png');
        $this->assertStringContainsString('/api/secure-assets/view', (string) $adminReplies->json('data.list.0.attachments.0.url'));
    }

    public function test_upstream_callback_legacy_integer_id_and_savename_list_are_supported(): void
    {
        [$ticket, $serviceId] = $this->createBindingFixture();
        $filename = 'callback-list-'.$this->suffix().'.png';
        $absolutePath = storage_path('app/private/tickets/upstream/'.$filename);
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII='));
        $this->paths[] = $absolutePath;

        $payload = [
            'id' => $serviceId,
            'tid' => (string) $ticket->upstreamBinding->upstream_ticket_id,
            'rid' => 'remote-list-'.$this->suffix(),
            'content' => '列表附件',
            'attachment' => [$filename],
            'admin_name' => '上游客服',
        ];
        $payload = array_merge($payload, ZjmfSyncSignature::signLegacyFull($payload, TicketUpstreamCallbackToken::forServiceId($serviceId)));

        $response = $this->postJson('/api/ticket_reply/sync', $payload)
            ->assertOk()
            ->assertJsonPath('status', 200);

        $reply = TicketReply::query()->findOrFail($response->json('data.reply_id'));
        $this->assertSame('private/tickets/upstream/'.$filename, $reply->attachments[0]['path']);

        Sanctum::actingAs($ticket->user);
        $this->getJson('/api/v2/client/tickets/'.$ticket->id.'/replies?page=1&page_size=100')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.list.0.attachments.0.name', $filename);
    }

    /** @return array{0: Ticket, 1: int, 2: Supplier} */
    private function createBindingFixture(): array
    {
        $suffix = $this->suffix();
        $user = User::query()->create([
            'email' => 'callback-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'nickname' => '回调测试用户',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
        ]);
        $firstGroup = FirstProductGroup::query()->create([
            'code' => 'callback_'.$suffix,
            'name' => '回调一级分组 '.$suffix,
            'slug' => 'callback-'.$suffix,
            'description' => '',
            'sort_order' => 1,
            'is_visible' => 1,
            'is_system' => 0,
            'legacy_product_type' => ProductType::VPS,
        ]);
        $secondGroup = SecondProductGroup::query()->create([
            'first_product_group_id' => $firstGroup->id,
            'name' => '回调二级分组 '.$suffix,
            'slug' => 'callback-child-'.$suffix,
            'description' => '',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
        $thirdGroup = ThirdProductGroup::query()->create([
            'second_product_group_id' => $secondGroup->id,
            'name' => '回调三级分组 '.$suffix,
            'slug' => 'callback-leaf-'.$suffix,
            'description' => '',
            'sort_order' => 1,
            'is_visible' => 1,
        ]);
        $product = Product::query()->create([
            'product_group_id' => $thirdGroup->id,
            'service_type_code' => ProductType::VPS,
            'name' => '回调测试产品 '.$suffix,
            'custom_display_name' => '回调测试产品 '.$suffix,
            'product_type' => ProductType::VPS,
            'description' => '',
            'pricing' => ['monthly' => '1.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => 1,
            'status' => 1,
            'sort_order' => 1,
            'auto_setup' => 0,
        ]);
        $service = Service::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'name' => '回调测试服务 '.$suffix,
            'domain' => 'callback-'.$suffix.'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '1.00',
            'locked_pricing' => ['monthly' => '1.00'],
            'status' => 1,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
            'auto_renew' => 0,
        ]);
        $ticket = Ticket::query()->create([
            'user_id' => $user->id,
            'department' => 'support',
            'subject' => '回调测试工单 '.$suffix,
            'priority' => 2,
            'status' => 1,
            'service_id' => $service->id,
        ]);
        $supplier = Supplier::query()->create([
            'name' => '回调测试供应商 '.$suffix,
            'code' => 'callback-'.$suffix,
            'status' => 1,
        ]);
        $plugin = IntegrationPlugin::query()->create([
            'domain' => 'upstream',
            'slug' => 'zjmf-finance-'.$suffix,
            'plugin_key' => 'zjmf-finance-'.$suffix,
            'name' => '回调测试插件',
            'version' => '1.0.0',
            'entry_class' => 'Tests\\FakePlugin',
            'status' => 1,
            'installed_at' => now(),
        ]);
        SupplierPluginBinding::query()->create([
            'supplier_id' => $supplier->id,
            'plugin_id' => $plugin->id,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'environment' => 'production',
            'status' => 1,
            'base_url' => 'https://zjmf.example.test/api',
            'account_name' => 'demo',
            'config_json' => [],
            'has_secret_json' => ['api_key' => true],
        ]);
        TicketUpstreamBinding::query()->create([
            'ticket_id' => $ticket->id,
            'provider_key' => ProviderKey::ZJMF_FINANCE_API,
            'supplier_id' => $supplier->id,
            'upstream_department_id' => '1',
            'upstream_service_id' => '1',
            'upstream_ticket_id' => 'upstream-'.$suffix,
            'status' => 'delivered',
        ]);

        return [$ticket->fresh('upstreamBinding'), (int) $service->id, $supplier];
    }

    private function createAdmin(): AdminUser
    {
        $suffix = $this->suffix();
        $role = Role::query()->create([
            'name' => 'callback-admin-'.$suffix,
            'label' => '回调测试管理员',
            'permissions' => [AdminPermissions::TICKET_LIST],
        ]);

        return AdminUser::query()->create([
            'username' => 'callback-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => $role->id,
            'nickname' => '回调管理员',
            'email' => 'callback-admin-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }

    private function legacySignature(array $payload, int $serviceId): string
    {
        $signed = [
            'id' => (string) $serviceId,
            'token' => TicketUpstreamCallbackToken::forServiceId($serviceId),
            'rand_str' => (string) $payload['rand_str'],
        ];
        ksort($signed, SORT_STRING);

        return strtoupper(md5((string) json_encode($signed)));
    }

    private function suffix(): string
    {
        return strtolower(bin2hex(random_bytes(5)));
    }
}
