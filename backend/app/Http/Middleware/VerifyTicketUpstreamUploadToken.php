<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ticket\TicketUpstreamCallbackToken;
use App\Support\IpAllowlistMatcher;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class VerifyTicketUpstreamUploadToken
{
    public function handle(Request $request, Closure $next): Response
    {
        // v2 ZJMF 路由已经由 EnsureZjmfUpstreamAuthenticated 校验 JWT、账号
        // 准入和 IP 策略。该入口不携带 legacy service token，不能按旧协议
        // 强行要求 id/token，否则合法 JWT 上传会全部被拒绝。
        if ($request->attributes->get('zjmf_upstream_user') instanceof User) {
            return $next($request);
        }

        $id = (int) $request->input('id', 0);
        $token = trim((string) $request->input('token', ''));

        // 兼容模式：上游系统尚未同步凭证配套修改时，管理员可显式关闭强制校验。
        // 此模式重新暴露匿名上传风险，仅用于过渡，部署上游配套修改后必须恢复。
        $tokenRequired = filter_var(
            config('ticket_upstream.upload_token_required', true),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) ?? true;

        if (! $tokenRequired) {
            if ($id > 0 && $token !== '') {
                return $this->verifyCredential($request, $next, $id, $token);
            }

            if (! (bool) config('ticket_upstream.upload_legacy_anonymous_enabled', false)
                || ! $this->isAllowedLegacyAnonymousSource((string) $request->ip())) {
                Log::warning('上游工单附件上传兼容模式拒绝无凭证请求', [
                    'reason' => 'legacy_anonymous_source_not_allowed',
                    'ip' => $request->ip(),
                ]);

                return response()->json(['status' => 400, 'msg' => '上传失败'], 200);
            }

            Log::warning('上游工单附件上传在兼容模式下放行（未配置凭证校验）', [
                'reason' => 'upload_token_required_disabled',
                'ip' => $request->ip(),
            ]);

            return $next($request);
        }

        if ($id <= 0 || $token === '') {
            Log::warning('上游工单附件上传缺少凭证', [
                'reason' => 'missing_upload_token_fields',
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 400, 'msg' => '上传失败'], 200);
        }

        return $this->verifyCredential($request, $next, $id, $token);
    }

    private function verifyCredential(Request $request, Closure $next, int $id, string $token): Response
    {
        $service = Service::query()->find($id);
        if (! $service instanceof Service
            || ! hash_equals(TicketUpstreamCallbackToken::forServiceId((int) $service->id), $token)
        ) {
            Log::warning('上游工单附件上传凭证校验失败', [
                'service_id' => $id,
                'reason' => 'upload_token_mismatch',
            ]);

            return response()->json(['status' => 400, 'msg' => '上传失败'], 200);
        }

        return $next($request);
    }

    private function isAllowedLegacyAnonymousSource(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        $rawSources = [
            (string) Setting::getValue('ticket_upstream', 'allowed_ips', ''),
            (string) config('ticket_upstream.upload_allowed_ips', ''),
        ];
        $allowed = [];
        foreach ($rawSources as $raw) {
            foreach (preg_split('/[\s,]+/', $raw) ?: [] as $item) {
                $trimmed = trim($item);
                if ($trimmed !== '') {
                    $allowed[] = $trimmed;
                }
            }
        }
        $allowed = array_values(array_unique($allowed));

        return IpAllowlistMatcher::matchesAny($ip, $allowed);
    }
}
