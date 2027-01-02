<?php

declare(strict_types=1);

namespace App\Services\Ticket;

use App\Constants\UserNotificationType;
use App\Exceptions\BusinessException;
use App\Models\TicketReply;
use App\Models\TicketReplyDelivery;
use App\Models\TicketUpstreamBinding;
use App\Services\Notification\UserNotificationService;
use App\Services\Upstream\ProviderKey;
use App\Services\ZjmfUpstream\ZjmfSyncSignature;
use App\Support\TextSanitizer;
use App\Support\UploadedImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final class TicketUpstreamCallbackService
{
    public function __construct(
        private readonly UserNotificationService $notifications,
        private readonly TicketDeliveryService $delivery,
    ) {}

    /**
     * 接收上游客服回复。回调消息只写入本地，不进入出站队列，避免上下游循环。
     *
     * @param  array<string, mixed>  $payload
     * @return array{accepted: bool, duplicate: bool, reply_id: int|null}
     */
    public function receiveReply(array $payload, bool $zjmf, bool $v2): array
    {
        $upstreamTicketId = trim((string) ($payload['tid'] ?? ''));
        $content = TextSanitizer::cleanHtml((string) ($payload['content'] ?? ''), true);
        $senderName = trim((string) ($payload['admin_name'] ?? '')) ?: '上游客服';
        $rawAttachments = $this->rawAttachments($payload);
        $hasAttachments = $rawAttachments !== [];
        if ($rawAttachments === []) {
            Log::info('上游工单回调未识别到附件', [
                'payload_keys' => array_keys($payload),
                'attachment_types' => $this->attachmentFieldTypes($payload),
            ]);
        }
        throw_if($zjmf && trim((string) ($payload['id'] ?? '')) === '', new BusinessException('回调服务标识不能为空', 42200));
        throw_if($zjmf && ! $v2 && trim((string) ($payload['rand_str'] ?? '')) === '', new BusinessException('回调随机串不能为空', 42200));
        throw_if($upstreamTicketId === '', new BusinessException('上游工单号不能为空', 42200));
        throw_if($content === '' && ! $hasAttachments, new BusinessException('上游回复内容或图片至少填写一项', 42200));

        $binding = $this->resolveScopedBinding($payload, $upstreamTicketId, $zjmf);
        $this->verifySignature($payload, $binding, $zjmf, $v2);
        $supplierEnabled = DB::table('suppliers')->where('id', $binding->supplier_id)->where('status', 1)->exists()
            && DB::table('supplier_plugin_bindings')
                ->where('supplier_id', $binding->supplier_id)
                ->where('provider_key', ProviderKey::ZJMF_FINANCE_API)
                ->where('status', 1)
                ->exists();
        throw_if(! $supplierEnabled, new BusinessException('上游供应商已停用', 42200));

        $eventId = $this->eventIdentifier($payload['event_id'] ?? null);
        if ($eventId === '' && $zjmf) {
            $replyId = $this->eventIdentifier($payload['rid'] ?? null);
            throw_if($v2 && $replyId === '', new BusinessException('缺少上游工单事件标识 event_id 或 rid', 42200));

            // 保留存量 rid 的派生方式，升级前已处理的显式事件仍会被同一键识别。
            $eventId = 'legacy:'.hash('sha256', implode('|', [
                (string) $binding->provider_key,
                (string) $binding->supplier_id,
                $upstreamTicketId,
                $replyId !== '' ? 'rid:'.$replyId : 'rand:'.(string) ($payload['rand_str'] ?? ''),
            ]));
        }
        if ($eventId === '') {
            $eventId = hash('sha256', implode('|', [
                $upstreamTicketId,
                $content,
                json_encode($rawAttachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]));
        }

        // 升级期间两种协议可能交错投递。历史键只在同一个工单内参与去重。
        $historicalEventId = $eventId;
        $eventId = hash('sha256', $binding->id.'|'.$historicalEventId);
        $nonceKey = $v2 ? hash('sha256', $binding->id.'|'.strtolower((string) $payload['nonce'])) : null;
        $payloadHash = hash('sha256', ZjmfSyncSignature::canonicalPayload($payload));
        $eventPayload = $payload;
        unset(
            $eventPayload['signature'],
            $eventPayload['token'],
            $eventPayload['signature_version'],
            $eventPayload['timestamp'],
            $eventPayload['nonce'],
            $eventPayload['rand_str']
        );
        $eventHash = hash('sha256', ZjmfSyncSignature::canonicalPayload($eventPayload));

        $duplicate = false;
        $replyId = null;
        // 附件校验/归一化到 TicketReply::create() 落库（事务提交）期间，持有附件文件锁，
        // 与 cleanupOrphanUploads() 使用同一把锁：清理任务在锁内重新查询引用后再删除，
        // 避免其在校验后、引用写入数据库前误删文件，导致记录指向已删除文件。
        // 锁在事务提交后才释放，避免清理任务在提交瞬间读到尚未落库的引用结论。
        $locks = TicketUpstreamAttachmentService::acquireLocks($this->inboundAttachmentFilenames($rawAttachments));
        try {
            DB::transaction(function () use ($binding, $content, $senderName, $eventId, $historicalEventId, $rawAttachments, $nonceKey, $payloadHash, $eventHash, $locks, &$duplicate, &$replyId): void {
                $binding = TicketUpstreamBinding::query()->lockForUpdate()->findOrFail($binding->id);
                $event = null;
                $eventConflict = false;
                if ($nonceKey !== null) {
                    $receipt = DB::table('ticket_callback_receipts')->where('nonce_key', $nonceKey)->first();
                    if ($receipt !== null) {
                        throw_unless(hash_equals($receipt->payload_hash, $payloadHash), new BusinessException('回调 nonce 已用于不同载荷', 40100));
                        $duplicate = true;
                        $replyId = (int) $receipt->reply_id;

                        return;
                    }
                    $event = DB::table('ticket_callback_receipts')->where('event_key', $eventId)->first();
                    $eventConflict = $event !== null && ! hash_equals($event->event_hash, $eventHash);
                    DB::table('ticket_callback_receipts')->insert([
                        'binding_id' => $binding->id, 'nonce_key' => $nonceKey, 'payload_hash' => $payloadHash,
                        'event_key' => $eventId, 'event_hash' => $eventHash, 'created_at' => now(),
                    ]);
                }
                $existing = TicketReplyDelivery::query()
                    ->where('direction', TicketDeliveryService::DIRECTION_INBOUND)
                    ->whereIn('remote_event_id', [$eventId, $historicalEventId])
                    ->whereHas('reply', fn ($query) => $query->where('ticket_id', $binding->ticket_id))
                    ->orderByRaw('remote_event_id = ? DESC', [$eventId])
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    // 没有已核对的签名回执时，事件号相同仍须核对实际保存的业务内容。
                    if ($event === null || $eventConflict || (string) $existing->remote_event_id !== $eventId) {
                        $reply = TicketReply::query()->findOrFail($existing->ticket_reply_id);
                        $this->assertMatchingReply($reply, $content, $senderName, $rawAttachments);
                    }
                    $duplicate = true;
                    $replyId = (int) $existing->ticket_reply_id;
                    if ($nonceKey !== null) {
                        DB::table('ticket_callback_receipts')->where('nonce_key', $nonceKey)->update(['reply_id' => $replyId]);
                    }

                    return;
                }

                if ($eventConflict) {
                    throw new BusinessException('回调事件与原回复内容不一致', 40100);
                }

                $ticket = $binding->ticket()->lockForUpdate()->firstOrFail();
                $attachments = $this->normalizeInboundAttachments($rawAttachments, $locks);
                $reply = TicketReply::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => 0,
                    'content' => $content,
                    'is_staff' => true,
                    'sender_type' => 'upstream_admin',
                    'sender_name' => $senderName,
                    'attachments' => $attachments,
                    'created_at' => now(),
                ]);
                TicketReplyDelivery::create([
                    'ticket_reply_id' => $reply->id,
                    'direction' => TicketDeliveryService::DIRECTION_INBOUND,
                    'content_prefix' => null,
                    'status' => 'delivered',
                    'idempotency_key' => 'inbound:'.$eventId,
                    'remote_event_id' => $eventId,
                    'delivered_at' => now(),
                ]);
                if ((int) $ticket->getAttribute('status') !== TicketService::STATUS_CLOSED) {
                    $ticket->update(['status' => TicketService::STATUS_STAFF_REPLY]);
                }
                $replyId = (int) $reply->id;
                if ($nonceKey !== null) {
                    DB::table('ticket_callback_receipts')->where('nonce_key', $nonceKey)->update(['reply_id' => $replyId]);
                }
            });
        } finally {
            TicketUpstreamAttachmentService::releaseLocks($locks);
        }

        $ticket = $binding->ticket()->first();
        if ($ticket !== null) {
            $this->delivery->recordInboundCallbackLog($ticket, [
                'ticket_reply_id' => $replyId,
                'event' => $duplicate ? 'duplicate' : 'succeeded',
                'status' => 'delivered',
                'reason_code' => $duplicate ? 'duplicate_event' : null,
                'provider_key' => $binding->provider_key,
                'supplier_id' => $binding->supplier_id,
                'message' => $duplicate ? '上游工单回复重复回调，已按幂等结果处理' : '已接收上游工单回复',
            ]);
        }
        if (! $duplicate && $ticket !== null) {
            $this->notifications->create(
                (int) $ticket->user_id,
                UserNotificationType::TICKET_STAFF_REPLY,
                '工单收到上游回复',
                '工单「'.(string) $ticket->subject.'」收到上游管理员回复',
                '/client/tickets/'.(int) $ticket->id,
                ['ticket_id' => (int) $ticket->id]
            );
        }

        return ['accepted' => true, 'duplicate' => $duplicate, 'reply_id' => $replyId];
    }

    /**
     * 按上游工单号与服务/供应商维度联合定位本地绑定，防止多供应商相同 upstream_ticket_id 串单或 DoS。
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveScopedBinding(array $payload, string $upstreamTicketId, bool $zjmf): TicketUpstreamBinding
    {
        $baseQuery = TicketUpstreamBinding::query()
            ->with('ticket.service')
            ->where('provider_key', ProviderKey::ZJMF_FINANCE_API)
            ->where('upstream_ticket_id', $upstreamTicketId);

        if ($zjmf) {
            $serviceId = (int) ($payload['id'] ?? 0);
            $candidates = (clone $baseQuery)
                ->whereHas('ticket', static function ($query) use ($serviceId): void {
                    $query->where('service_id', $serviceId);
                })
                ->limit(2)
                ->get();

            if ($candidates->isEmpty()) {
                $existsForOtherService = (clone $baseQuery)->exists();
                throw new BusinessException(
                    $existsForOtherService ? '回调服务与工单不匹配' : '未找到对应的本地工单',
                    $existsForOtherService ? 40300 : 40400
                );
            }

            if ($candidates->count() > 1) {
                throw new BusinessException('上游工单号存在多条绑定，无法唯一确定工单', 40900);
            }

            /** @var TicketUpstreamBinding $binding */
            $binding = $candidates->first();
            throw_if($serviceId !== (int) ($binding->ticket->service_id ?? 0), new BusinessException('回调服务与工单不匹配', 40300));

            return $binding;
        }

        $supplierId = (int) ($payload['supplier_id'] ?? 0);
        $serviceId = (int) ($payload['service_id'] ?? $payload['id'] ?? 0);
        $scopedQuery = clone $baseQuery;

        if ($supplierId > 0) {
            $scopedQuery->where('supplier_id', $supplierId);
        }
        if ($serviceId > 0) {
            $scopedQuery->whereHas('ticket', static function ($query) use ($serviceId): void {
                $query->where('service_id', $serviceId);
            });
        }

        $candidates = $scopedQuery->limit(2)->get();

        if ($candidates->isEmpty()) {
            $existsForOtherScope = ($supplierId > 0 || $serviceId > 0) && (clone $baseQuery)->exists();
            throw new BusinessException(
                $existsForOtherScope ? '回调供应商或服务与工单不匹配' : '未找到对应的本地工单',
                $existsForOtherScope ? 40300 : 40400
            );
        }

        if ($candidates->count() > 1) {
            throw new BusinessException('上游工单号命中多个供应商绑定，请携带 supplier_id 或 service_id', 40900);
        }

        /** @var TicketUpstreamBinding $binding */
        $binding = $candidates->first();
        if ($supplierId > 0) {
            throw_if((int) $binding->supplier_id !== $supplierId, new BusinessException('回调供应商与工单不匹配', 40300));
        }
        if ($serviceId > 0) {
            throw_if((int) ($binding->ticket->service_id ?? 0) !== $serviceId, new BusinessException('回调服务与工单不匹配', 40300));
        }

        return $binding;
    }

    private function assertMatchingReply(TicketReply $reply, string $content, string $senderName, array $rawAttachments): void
    {
        $incoming = array_map(
            static fn (array $attachment): array => [
                'path' => TicketUpstreamAttachmentService::DIRECTORY.'/'.$attachment['filename'],
                'name' => UploadedImage::sanitizeDisplayName($attachment['name'], $attachment['filename']),
            ],
            $this->inboundAttachmentReferences($rawAttachments),
        );
        $stored = array_map(
            static fn (mixed $attachment): array => [
                'path' => data_get($attachment, 'path'),
                'name' => data_get($attachment, 'name'),
            ],
            $reply->attachments ?? [],
        );

        throw_unless(
            $reply->content === $content && $reply->sender_name === $senderName && $stored === $incoming,
            new BusinessException('回调事件与原回复内容不一致', 40100)
        );
    }

    private function eventIdentifier(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    /** @param array<string, mixed> $payload */
    private function rawAttachments(array $payload): array
    {
        $raw = [];
        foreach (['attachment', 'attachments', 'images', 'image'] as $key) {
            if (! array_key_exists($key, $payload) || $this->isEmptyAttachmentValue($payload[$key])) {
                continue;
            }
            $raw = $payload[$key];
            break;
        }
        if ($raw === [] && is_array($payload['data'] ?? null)) {
            foreach (['attachment', 'attachments', 'images', 'image'] as $key) {
                if (array_key_exists($key, $payload['data']) && ! $this->isEmptyAttachmentValue($payload['data'][$key])) {
                    $raw = $payload['data'][$key];
                    break;
                }
            }
        }
        for ($depth = 0; $depth < 3; $depth++) {
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                $raw = $decoded ?? $raw;
            }
            if (! is_array($raw)) {
                break;
            }
            foreach (['data', 'list', 'items', 'attachment', 'attachments', 'images', 'image'] as $key) {
                if (array_key_exists($key, $raw) && count($raw) === 1) {
                    $raw = $raw[$key];

                    continue 2;
                }
            }
            break;
        }
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_array($raw)) {
            return [$raw];
        }
        if ($raw === [] || array_is_list($raw)) {
            return $raw;
        }
        if (array_intersect(array_keys($raw), ['savename', 'save_name', 'filename', 'file_name', 'name']) !== []) {
            return [$raw];
        }
        if (count(array_filter($raw, 'is_scalar')) === count($raw)) {
            return array_values($raw);
        }

        return [$raw];
    }

    /** @return array<string, string> */
    private function attachmentFieldTypes(array $payload): array
    {
        $result = [];
        foreach (['attachment', 'attachments', 'images', 'image', 'data'] as $key) {
            if (array_key_exists($key, $payload)) {
                $value = $payload[$key];
                $result[$key] = is_array($value) ? 'array' : get_debug_type($value);
            }
        }

        return $result;
    }

    private function isEmptyAttachmentValue(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (is_array($value)) {
            return $value === [];
        }

        return trim((string) $value) === '';
    }

    /** @param array<string, mixed> $payload */
    private function verifySignature(array $payload, TicketUpstreamBinding $binding, bool $zjmf, bool $v2): void
    {
        $provided = trim((string) ($payload['signature'] ?? ''));
        throw_if($provided === '', new BusinessException('上游回调签名不能为空', 40100));

        if ($v2) {
            $valid = ZjmfSyncSignature::isLegacyFull($payload)
                ? ZjmfSyncSignature::verifyLegacyFull($payload, $this->legacyToken($binding))
                : ZjmfSyncSignature::verifyV2($payload, $this->legacyToken($binding));
            throw_unless($valid, new BusinessException('上游回调签名无效', 40100));

            return;
        }
        if ($zjmf) {
            throw new BusinessException('上游回调旧版签名未绑定完整业务载荷', 40100);
        }

        $secret = trim((string) config('ticket_upstream.callback_secret', ''));
        throw_if($secret === '', new BusinessException('新版上游回调签名未配置', 40100));
        $signed = $this->ksortRecursive(array_diff_key($payload, ['signature' => true]));
        $expected = hash_hmac('sha256', (string) json_encode($signed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);
        throw_unless(hash_equals($expected, $provided), new BusinessException('上游回调签名无效', 40100));
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function ksortRecursive(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->ksortRecursive($value);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, resource|null>  $locks
     * @return list<array<string, mixed>>
     */
    private function normalizeInboundAttachments(array $raw, array $locks): array
    {
        $attachments = [];
        foreach ($this->inboundAttachmentReferences($raw) as $reference) {
            $filename = $reference['filename'];
            $attachments[] = TicketUpstreamAttachmentService::metadata($filename, $locks[$filename] ?? null, $reference['name']);
        }

        return $attachments;
    }

    /** @return list<array{filename: string, name: string}> */
    private function inboundAttachmentReferences(array $raw): array
    {
        throw_if(count($raw) > 9, new BusinessException('上游附件数量超限', 42200));

        $references = [];
        foreach ($raw as $item) {
            $filename = $this->localAttachmentFilename($item);
            throw_unless(TicketUpstreamAttachmentService::isCallbackFilename($filename), new BusinessException('上游附件名称无效', 42200));
            $name = is_array($item) ? trim((string) ($item['name'] ?? $filename)) : $filename;
            $references[] = ['filename' => $filename, 'name' => $name === '' ? $filename : $name];
        }

        return $references;
    }

    /**
     * 从回调原始附件数据中提取候选文件名（去重），用于构造与清理任务一致的按文件名共享锁。
     * 只负责确定锁键，名称合法性仍由 normalizeInboundAttachments() 校验。
     *
     * @param  mixed  $raw  回调原始附件数据
     * @return list<string>
     */
    private function inboundAttachmentFilenames(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [$raw];
        }
        if (! is_array($raw)) {
            return [];
        }

        $filenames = [];
        foreach ($raw as $item) {
            $filename = $this->localAttachmentFilename($item);
            if (TicketUpstreamAttachmentService::isCallbackFilename($filename)) {
                $filenames[] = $filename;
            }
        }

        return array_values(array_unique($filenames));
    }

    private function localAttachmentFilename(mixed $item): string
    {
        if (is_string($item)) {
            return trim($item);
        }
        if (! is_array($item)) {
            return '';
        }

        foreach (['savename', 'save_name', 'filename', 'file_name', 'name'] as $key) {
            $value = trim((string) ($item[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function legacyToken(TicketUpstreamBinding $binding): string
    {
        $service = $binding->ticket?->service;
        if ($service === null) {
            return '';
        }

        $serviceId = (int) ($service->id ?? 0);

        return $serviceId > 0 ? TicketUpstreamCallbackToken::forServiceId($serviceId) : '';
    }

    /**
     * 清理上游附件上传目录中的孤儿文件：超过保留期且未被任何工单回复引用的文件会被删除。
     * 对每个待删文件先获取与 receiveReply() 共享的附件文件锁，并在锁内重新查询引用后再删除，
     * 避免回调刚校验附件但引用尚未写入数据库时误删文件；File::delete 返回 false 时计入 errors。
     * 锁被回调持有而跳过删除的文件计入 skipped（此时引用结论未知，不归入 referenced）。
     * 上游系统无法强制携带上传凭证时，该任务用于缓解匿名上传造成的磁盘占用。
     *
     * @return array{checked: int, deleted: int, referenced: int, errors: int, skipped: int}
     */
    public function cleanupOrphanUploads(?int $retentionMinutes = null, ?string $directory = null, int $limit = 100): array
    {
        $retentionMinutes = $retentionMinutes ?? (int) config('ticket_upstream.upload_unused_retention_minutes', 5);
        $directory = $directory ?? storage_path('app/'.TicketUpstreamAttachmentService::DIRECTORY);
        if ($limit <= 0 || ! is_dir($directory)) {
            return ['checked' => 0, 'deleted' => 0, 'referenced' => 0, 'errors' => 0, 'skipped' => 0];
        }

        $cutoff = now()->subMinutes($retentionMinutes);
        $files = collect(File::files($directory))
            ->sortBy(fn (\SplFileInfo $file): int => $file->getMTime())
            ->values();
        $candidateFiles = $files->lazy()->filter(
            fn (\SplFileInfo $file): bool => now()->createFromTimestamp($file->getMTime(), config('app.timezone'))->lte($cutoff)
        );
        $checked = 0;
        $referenced = 0;
        $unreferencedFiles = [];

        // 每批限制引用查询的文件数，已被长久引用的文件不能用完本轮清理预算。
        foreach ($candidateFiles->chunk($limit) as $batch) {
            $paths = $batch->map(static fn (\SplFileInfo $file): string => TicketUpstreamAttachmentService::DIRECTORY.'/'.$file->getFilename())->all();
            $referencedPaths = $this->referencedUploadPaths($paths);
            foreach ($batch as $index => $file) {
                $checked++;
                if (isset($referencedPaths[$paths[$index]])) {
                    $referenced++;

                    continue;
                }

                $unreferencedFiles[] = $file;
                if (count($unreferencedFiles) >= $limit) {
                    break 2;
                }
            }
        }

        $deleted = 0;
        $errors = 0;
        $skipped = 0;
        $locks = [];
        $lockedFiles = [];

        // 所有文件锁按文件名排序获取，和 receiveReply() 保持一致，避免锁顺序反转。
        usort($unreferencedFiles, static fn (\SplFileInfo $a, \SplFileInfo $b): int => strcmp($a->getFilename(), $b->getFilename()));

        foreach ($unreferencedFiles as $file) {
            try {
                $lock = TicketUpstreamAttachmentService::tryLockFile($file->getPathname());
                if ($lock === null) {
                    $skipped++;

                    continue;
                }

                $locks[$file->getFilename()] = $lock;
                $lockedFiles[$file->getFilename()] = $file;
            } catch (\Throwable $exception) {
                $errors++;
                Log::warning('清理上游未使用上传文件获取锁失败', [
                    'filename' => $file->getFilename(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        try {
            $lockedPaths = array_map(
                static fn (string $filename): string => TicketUpstreamAttachmentService::DIRECTORY.'/'.$filename,
                array_keys($lockedFiles)
            );
            $referencedAfterLock = $this->referencedUploadPaths($lockedPaths);

            foreach ($lockedFiles as $filename => $file) {
                $path = TicketUpstreamAttachmentService::DIRECTORY.'/'.$filename;
                if (array_key_exists($path, $referencedAfterLock)) {
                    $referenced++;

                    continue;
                }

                try {
                    if (File::delete($file->getPathname())) {
                        $deleted++;
                        Log::info('清理上游未使用上传文件', ['filename' => $filename]);
                    } else {
                        $errors++;
                        Log::warning('清理上游未使用上传文件删除失败', ['filename' => $filename]);
                    }
                } catch (\Throwable $exception) {
                    $errors++;
                    Log::warning('清理上游未使用上传文件失败', [
                        'filename' => $filename,
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $exception) {
            $errors += count($lockedFiles);
            Log::warning('清理上游未使用上传文件引用查询失败', [
                'message' => $exception->getMessage(),
            ]);
        } finally {
            TicketUpstreamAttachmentService::releaseLocks($locks);
        }

        return [
            'checked' => $checked,
            'deleted' => $deleted,
            'referenced' => $referenced,
            'errors' => $errors,
            'skipped' => $skipped,
        ];
    }

    /**
     * Return attachment paths referenced by any reply in one bounded query.
     *
     * @param  list<string>  $paths
     * @return array<string, bool>
     */
    private function referencedUploadPaths(array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        return TicketReply::query()
            ->where(function ($query) use ($paths): void {
                foreach ($paths as $path) {
                    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $path);
                    $query->orWhere('attachments', 'like', "%{$escaped}%");
                }
            })
            ->get(['attachments'])
            ->flatMap(static function (TicketReply $reply): array {
                $attachments = $reply->attachments;

                return $attachments;
            })
            ->map(static fn (array $attachment): string => (string) ($attachment['path'] ?? ''))
            ->filter(static fn (string $path): bool => $path !== '')
            ->flip()
            ->map(static fn (): bool => true)
            ->all();
    }
}
