<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\Security\ListEmailBlocksRequest;
use App\Http\Requests\Admin\V2\Security\ListIpBlocksRequest;
use App\Http\Requests\Admin\V2\Security\StoreEmailBlockRequest;
use App\Http\Requests\Admin\V2\Security\StoreIpBlockRequest;
use App\Http\Requests\Admin\V2\Security\UpdateSecurityPolicyRequest;
use App\Http\Resources\Admin\V2\SecurityEmailBlockResource;
use App\Http\Resources\Admin\V2\SecurityIpBlockResource;
use App\Models\SecurityEmailBlock;
use App\Models\SecurityIpBlock;
use App\Services\Auth\AuthPageTurnstileGateService;
use App\Services\Security\EdgeWafSyncService;
use App\Services\Security\EmailPolicyService;
use App\Services\Security\FfraudReputationService;
use App\Services\Security\IpBlockService;
use App\Services\System\SettingService;
use App\Support\ApiResponseBuilder;
use App\Support\SqlLike;
use App\Support\SubmittedSecret;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;

class SecurityAccessController extends Controller
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly EmailPolicyService $emailPolicy,
        private readonly IpBlockService $ipBlocks,
        private readonly EdgeWafSyncService $edgeSync,
        private readonly FfraudReputationService $ffraud,
        private readonly AuthPageTurnstileGateService $turnstileGate,
    ) {}

    public function policy(): JsonResponse
    {
        return $this->success([
            'email' => $this->emailPolicy->whitelistConfig(),
            'ip_block' => [
                'enabled' => (bool) config('security_access.ip_block.enabled', true),
                'observe_only' => (bool) config('security_access.ip_block.observe_only', false),
                'waf_auto_ban_enabled' => (bool) config('security_access.ip_block.waf_auto_ban_enabled', true),
                'email_ban_auto_ban_enabled' => (bool) config('security_access.email_ban.auto_ban_ip_enabled', true),
            ],
            'edge_sync' => $this->edgeSync->statusSummary(),
            'ffraud' => $this->ffraud->publicPolicyConfig(),
            'turnstile_gate' => $this->turnstileGate->policySummary(),
        ]);
    }

    public function updatePolicy(UpdateSecurityPolicyRequest $request): JsonResponse
    {
        $payload = [];

        if ($request->exists('email_domain_whitelist_enabled')) {
            $payload['email_domain_whitelist_enabled'] = $request->boolean('email_domain_whitelist_enabled') ? '1' : '0';
        }

        $domains = $request->normalizedWhitelistDomains();
        if ($domains !== null) {
            $payload['email_domain_whitelist'] = implode(',', $domains);
        }

        if ($request->exists('email_block_plus_alias')) {
            $payload['email_block_plus_alias'] = $request->boolean('email_block_plus_alias') ? '1' : '0';
        }

        if ($request->exists('email_block_gmail_dots')) {
            $payload['email_block_gmail_dots'] = $request->boolean('email_block_gmail_dots') ? '1' : '0';
        }

        foreach ([
            'ffraud_enabled',
            'ffraud_check_ip',
            'ffraud_check_email',
            'ffraud_ip_block_tor',
            'ffraud_ip_block_proxy',
            'ffraud_ip_block_vpn',
            'ffraud_ip_block_hosting',
            'ffraud_ip_block_abuser',
            'ffraud_email_block_disposable',
            'ffraud_email_block_alias',
            'ffraud_email_block_spammer',
            'ffraud_email_block_role',
        ] as $boolField) {
            if ($request->exists($boolField)) {
                $payload[$boolField] = $request->boolean($boolField) ? '1' : '0';
            }
        }

        if ($request->exists('ffraud_fail_mode')) {
            $payload['ffraud_fail_mode'] = (string) $request->validated('ffraud_fail_mode');
        }

        if ($request->exists('ffraud_timeout_seconds')) {
            $payload['ffraud_timeout_seconds'] = (string) (int) $request->validated('ffraud_timeout_seconds');
        }

        if ($request->exists('ffraud_ip_max_fraud_score')) {
            $payload['ffraud_ip_max_fraud_score'] = (string) (int) $request->validated('ffraud_ip_max_fraud_score');
        }

        $clearFfraudApiKey = $request->boolean('ffraud_clear_api_key');
        if (! $clearFfraudApiKey && $request->exists('ffraud_api_key')) {
            $rawKey = (string) ($request->validated('ffraud_api_key') ?? '');
            SubmittedSecret::rejectMask($rawKey);
            if (trim($rawKey) !== '') {
                $payload['ffraud_api_key'] = trim($rawKey);
            }
        }

        if ($payload !== []) {
            $this->settings->saveGroupSettings(SettingService::SECURITY_ACCESS_GROUP, $payload);
        }

        if ($clearFfraudApiKey) {
            $this->settings->clearSensitiveSetting(SettingService::SECURITY_ACCESS_GROUP, 'ffraud_api_key');
        }

        return $this->success([
            'email' => $this->emailPolicy->whitelistConfig(),
            'ffraud' => $this->ffraud->publicPolicyConfig(),
            'turnstile_gate' => $this->turnstileGate->policySummary(),
        ], '安全准入策略已更新');
    }

    public function emailBlocks(ListEmailBlocksRequest $request): JsonResponse
    {
        $data = $request->validated();
        $page = $request->pageNumber();
        $pageSize = $request->pageSize();
        $keyword = trim((string) ($data['keyword'] ?? ''));
        $matchType = trim((string) ($data['match_type'] ?? ''));

        $query = SecurityEmailBlock::query()->orderByDesc('id');

        if ($keyword !== '') {
            $query->where('pattern', 'like', SqlLike::contains($keyword));
        }

        if (in_array($matchType, [
            SecurityEmailBlock::TYPE_EXACT,
            SecurityEmailBlock::TYPE_CANONICAL,
            SecurityEmailBlock::TYPE_DOMAIN,
        ], true)) {
            $query->where('match_type', $matchType);
        }

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return $this->paginate($paginator, SecurityEmailBlockResource::class);
    }

    public function storeEmailBlock(StoreEmailBlockRequest $request): JsonResponse
    {
        $matchType = (string) $request->validated('match_type', SecurityEmailBlock::TYPE_CANONICAL);
        $reason = $request->cleanReason();
        $expiresAt = $request->filled('expires_at') ? Carbon::parse((string) $request->validated('expires_at')) : null;
        $enforce = $request->boolean('enforce_existing_users', true);
        $admin = $request->user();
        $adminId = $admin !== null ? ((int) $admin->id ?: null) : null;

        $blocks = [];
        $disabledUsers = 0;
        $revokedTokens = 0;
        $disabledApiKeys = 0;

        foreach ($request->resolvedTargets() as $target) {
            $result = $this->emailPolicy->ban(
                rawTarget: $target,
                matchType: $matchType,
                source: SecurityEmailBlock::SOURCE_MANUAL,
                reason: $reason,
                expiresAt: $expiresAt,
                createdBy: $adminId,
                enforceExistingUsers: $enforce,
            );
            $blocks[] = $result['block'];
            $disabledUsers += $result['disabled_users'];
            $revokedTokens += $result['revoked_tokens'];
            $disabledApiKeys += $result['disabled_api_keys'];
        }

        return $this->success([
            'count' => count($blocks),
            'items' => SecurityEmailBlockResource::collection($blocks)->resolve($request),
            'enforcement' => [
                'disabled_users' => $disabledUsers,
                'revoked_tokens' => $revokedTokens,
                'disabled_api_keys' => $disabledApiKeys,
            ],
        ], '邮箱黑名单已添加并生效');
    }

    public function destroyEmailBlock(int $block): JsonResponse
    {
        if (! $this->emailPolicy->unbanById($block)) {
            return ApiResponseBuilder::error(40400, '黑名单记录不存在', null, 404);
        }

        return $this->success(null, '邮箱黑名单条目已停用');
    }

    public function ipBlocks(ListIpBlocksRequest $request): JsonResponse
    {
        $data = $request->validated();
        $page = $request->pageNumber();
        $pageSize = $request->pageSize();
        $keyword = trim((string) ($data['keyword'] ?? ''));
        $matchType = trim((string) ($data['match_type'] ?? ''));

        $query = SecurityIpBlock::query()->orderByDesc('id');

        if ($keyword !== '') {
            $query->where('target', 'like', SqlLike::contains($keyword));
        }

        if (in_array($matchType, [SecurityIpBlock::TYPE_IP, SecurityIpBlock::TYPE_CIDR], true)) {
            $query->where('match_type', $matchType);
        }

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return $this->paginate($paginator, SecurityIpBlockResource::class);
    }

    public function storeIpBlock(StoreIpBlockRequest $request): JsonResponse
    {
        $reason = $request->cleanReason();
        $expiresAt = $request->filled('expires_at') ? Carbon::parse((string) $request->validated('expires_at')) : null;
        $syncToEdge = $request->boolean('sync_to_edge', false);
        $admin = $request->user();
        $adminId = $admin !== null ? ((int) $admin->id ?: null) : null;

        $items = [];
        foreach ($request->resolvedTargets() as $target) {
            $items[] = $this->ipBlocks->blockTarget(
                rawTarget: $target,
                source: SecurityIpBlock::SOURCE_MANUAL,
                reason: $reason,
                expiresAt: $expiresAt,
                createdBy: $adminId,
                syncToEdge: $syncToEdge,
                operatorIp: $request->ip(),
            );
        }

        return $this->success([
            'count' => count($items),
            'items' => SecurityIpBlockResource::collection($items)->resolve($request),
        ], 'IP 黑名单已添加并生效');
    }

    public function destroyIpBlock(int $block): JsonResponse
    {
        if (! $this->ipBlocks->unblockById($block)) {
            return ApiResponseBuilder::error(40400, 'IP 黑名单记录不存在', null, 404);
        }

        return $this->success(null, 'IP 黑名单条目已解封');
    }
}
