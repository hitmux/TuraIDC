<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Service;
use App\Services\Ticket\TicketDeliveryService;
use App\Services\Ticket\TicketUpstreamCallbackToken;
use App\Services\ZjmfUpstream\ZjmfSyncSignature;
use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class VerifyTicketUpstreamCallbackSignature
{
    public function __construct(
        private readonly TicketDeliveryService $delivery,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/v2/client/tickets/upstream/replies')) {
            return $this->verifyModern($request, $next);
        }

        $isTicketReply = $request->is('api/ticket_reply/sync');
        $isHostSync = $request->is('api/host/sync');
        if (! $isTicketReply && ! $isHostSync) {
            return ApiResponseBuilder::error(40300, '未知回调路径', null, 403);
        }

        $payload = $request->all();
        foreach (['signature', 'signature_version', 'event_id', 'rid', 'tid', 'id', 'token', 'timestamp', 'nonce', 'rand_str', 'content', 'admin_name'] as $field) {
            if (isset($payload[$field]) && ! is_scalar($payload[$field])) {
                return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
            }
        }

        // v2 与 legacy_full 都校验完整载荷；旧 identity-only MD5 不再接收入站。
        $signatureVersion = strtolower(trim((string) ($payload['signature_version'] ?? '')));
        if ($signatureVersion !== '' && $signatureVersion !== ZjmfSyncSignature::VERSION_V2 && $signatureVersion !== ZjmfSyncSignature::VERSION_LEGACY_FULL && $signatureVersion !== 'legacy') {
            $this->recordLegacyFailure($isTicketReply, $request, 'unsupported_signature_version', '上游回调签名版本不受支持');

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        if (ZjmfSyncSignature::isV2($payload) || ZjmfSyncSignature::isLegacyFull($payload)) {
            return $this->verifySyncV2($request, $next, $isTicketReply);
        }

        // 旧版 identity-only MD5 只覆盖 id/token/rand_str，不能绑定业务载荷。
        // 即使历史兼容开关开启，也必须升级到 legacy_full 完整载荷 HMAC。
        if ($signatureVersion === 'legacy' || $signatureVersion === '') {
            $this->recordLegacyFailure($isTicketReply, $request, 'legacy_signature_unsupported', '上游回调旧版签名未绑定完整业务载荷');

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
    }

    /**
     * v2 签名校验：token 取本系统为该服务登记的凭据（上游推送时不带 token），
     * timestamp 与 nonce 由 ZjmfSyncSignature 校验，这里额外做一次重放拦截。
     */
    private function verifySyncV2(Request $request, Closure $next, bool $isTicketReply): Response
    {
        $payload = $request->all();
        if ($isTicketReply
            && trim((string) ($payload['event_id'] ?? '')) === ''
            && trim((string) ($payload['rid'] ?? '')) === '') {
            $this->recordLegacyFailure($isTicketReply, $request, 'missing_event_id', '上游工单回调缺少稳定事件标识');

            return response()->json(['status' => 400, 'msg' => '缺少上游工单事件标识 event_id 或 rid'], 200);
        }
        $id = (int) ($payload['id'] ?? 0);

        if ($id <= 0) {
            $this->recordLegacyFailure($isTicketReply, $request, 'missing_v2_id', '上游回调缺少 id');

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        try {
            $service = Service::query()->find($id);
            $token = $this->legacyToken($service);
        } catch (\Throwable $exception) {
            Log::warning('上游回调 v2 token 生成失败', ['service_id' => $id, 'message' => $exception->getMessage()]);

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        if ($token === '') {
            $this->recordLegacyFailure($isTicketReply, $request, 'v2_token_missing', '上游回调 v2 凭据未配置或服务不存在');
            Log::warning('上游回调 v2 凭据为空', [
                'callback_path' => $request->path(),
                'service_id' => $id,
                'reason' => 'v2_token_missing',
            ]);

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        $bodyToken = trim((string) ($payload['token'] ?? ''));
        if ($bodyToken !== '' && ! hash_equals($token, $bodyToken)) {
            $this->recordLegacyFailure($isTicketReply, $request, 'v2_token_mismatch', '上游回调 v2 凭据与服务不匹配');
            Log::warning('上游回调 v2 凭据不匹配', [
                'callback_path' => $request->path(),
                'service_id' => $id,
                'reason' => 'v2_token_mismatch',
            ]);

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        $valid = ZjmfSyncSignature::isLegacyFull($payload)
            ? ZjmfSyncSignature::verifyLegacyFull($payload, $token)
            : ZjmfSyncSignature::verifyV2($payload, $token);
        if (! $valid) {
            $this->recordLegacyFailure($isTicketReply, $request, 'v2_signature_mismatch', '上游回调 v2 签名验证失败');
            Log::warning('上游回调 v2 签名验证失败', [
                'callback_path' => $request->path(),
                'service_id' => $id,
                'reason' => 'v2_signature_mismatch',
            ]);

            return response()->json(['status' => 400, 'msg' => '签名验证失败'], 200);
        }

        // nonce 与工单回复在同一数据库事务内消费；失败回滚后允许重试。
        $request->attributes->set(
            'upstream_signature_version',
            ZjmfSyncSignature::isLegacyFull($payload)
                ? ZjmfSyncSignature::VERSION_LEGACY_FULL
                : ZjmfSyncSignature::VERSION_V2
        );

        return $next($request);
    }

    private function recordLegacyFailure(bool $isTicketReply, Request $request, string $reason, string $message): void
    {
        if (! $isTicketReply) {
            return;
        }

        $this->delivery->recordInboundCallbackFailure(
            (string) $request->input('tid', ''),
            $reason,
            $message
        );
    }

    private function verifyModern(Request $request, Closure $next): Response
    {
        $payload = $request->all();
        foreach (['signature', 'signature_version', 'event_id', 'rid', 'tid', 'id', 'supplier_id', 'service_id', 'token', 'timestamp', 'nonce', 'content', 'admin_name'] as $field) {
            if (isset($payload[$field]) && ! is_scalar($payload[$field])) {
                return ApiResponseBuilder::error(40100, '上游回调签名无效', null, 401);
            }
        }
        $signature = is_scalar($payload['signature'] ?? null) ? trim((string) $payload['signature']) : '';
        $secret = trim((string) config('ticket_upstream.callback_secret', ''));
        if ($signature === '' || $secret === '') {
            $this->delivery->recordInboundCallbackFailure(
                (string) $request->input('tid', ''),
                $signature === '' ? 'missing_signature' : 'callback_secret_missing',
                '上游工单新版回调签名字段缺失'
            );
            Log::warning('上游工单新版回调签名字段缺失', [
                'callback_path' => $request->path(),
                'reason' => $signature === '' ? 'missing_signature' : 'callback_secret_missing',
            ]);

            return ApiResponseBuilder::error(40100, '上游回调签名无效', null, 401);
        }

        unset($payload['signature']);
        $this->ksortRecursive($payload);
        $expected = hash_hmac('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);
        if (! hash_equals($expected, $signature)) {
            $this->delivery->recordInboundCallbackFailure(
                (string) $request->input('tid', ''),
                'modern_signature_mismatch',
                '上游工单新版回调签名验证失败'
            );
            Log::warning('上游工单新版回调签名验证失败', [
                'callback_path' => $request->path(),
                'upstream_ticket_id' => trim((string) $request->input('tid', '')) ?: null,
                'reason' => 'modern_signature_mismatch',
            ]);

            return ApiResponseBuilder::error(40100, '上游回调签名无效', null, 401);
        }

        // 默认强制校验 timestamp + nonce 防重放字段；仅显式关闭配置时兼容历史旧客户端。
        $timestampValue = $payload['timestamp'] ?? null;
        $nonceValue = $payload['nonce'] ?? null;
        if (! array_key_exists('timestamp', $payload) && ! array_key_exists('nonce', $payload)
            && ! config('ticket_upstream.callback_require_freshness', true)) {
            return $next($request);
        }

        if (! is_scalar($timestampValue) || ! is_scalar($nonceValue)
            || trim((string) $timestampValue) === '' || trim((string) $nonceValue) === ''
            || ! ctype_digit((string) $timestampValue)) {
            $this->delivery->recordInboundCallbackFailure(
                (string) $request->input('tid', ''),
                'modern_replay_fields_invalid',
                '上游工单新版回调时间戳或随机串参数非法'
            );

            return ApiResponseBuilder::error(40100, '上游回调签名无效', null, 401);
        }

        $timestamp = (int) $timestampValue;
        if (abs(time() - $timestamp) > 300) {
            $this->delivery->recordInboundCallbackFailure(
                (string) $request->input('tid', ''),
                'modern_timestamp_expired',
                '上游工单新版回调时间戳已过期'
            );

            return ApiResponseBuilder::error(40100, '上游回调签名无效', null, 401);
        }

        $nonce = trim((string) $nonceValue);
        $tid = trim((string) ($payload['tid'] ?? ''));
        $supplierId = trim((string) ($payload['supplier_id'] ?? ''));
        $serviceId = trim((string) ($payload['service_id'] ?? $payload['id'] ?? ''));
        $nonceKey = 'ticket_upstream:modern_nonce:'.hash('sha256', (string) json_encode([$request->path(), $supplierId, $serviceId, $tid, $nonce], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! Cache::add($nonceKey, 1, 600)) {
            $this->delivery->recordInboundCallbackFailure(
                $tid,
                'modern_nonce_replayed',
                '上游工单新版回调检测到重放请求'
            );

            return ApiResponseBuilder::error(40100, '上游回调重放请求已被拒绝', null, 401);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            Cache::forget($nonceKey);

            throw $exception;
        }

        if ($response->getStatusCode() >= 500) {
            Cache::forget($nonceKey);
        }

        return $response;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function ksortRecursive(array &$data): void
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }
        unset($value);
    }

    private function legacyToken(?Service $service): string
    {
        if (! $service instanceof Service) {
            return '';
        }

        return TicketUpstreamCallbackToken::forServiceId((int) $service->id);
    }
}
