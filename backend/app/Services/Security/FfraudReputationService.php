<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Exceptions\BusinessException;
use App\Services\System\SettingService;
use App\Support\OutboundEndpointPolicy;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 注册期 FFraud（https://ffraud.com/docs）IP + 邮箱信誉验证服务。
 *
 * 协议与端点（按官方文档）：
 * - 免密钥公开层：
 *   - IP 信誉：GET  https://api.ffraud.com/public/ip/{ip}
 *   - 邮箱信誉：POST https://api.ffraud.com/public/email/check   body: {"email":"..."}
 * - 免费 API Key 认证层（X-API-Key: ff_live_...）：
 *   - IP 信誉：POST https://api.ffraud.com/v1/ip/check         body: {"ip":"..."}
 *   - 邮箱信誉：POST https://api.ffraud.com/v1/email/check      body: {"email":"..."}
 *
 * 所有出站请求均受 OutboundEndpointPolicy（强制 HTTPS + DNS pinning + 禁重定向）约束，
 * 响应结果按配置 TTL 缓存以减少注册发码与注册提交的重复调用。
 */
class FfraudReputationService
{
    /** 注册信誉校验拒绝时的业务错误码 */
    public const REJECTED_ERROR_CODE = 42221;

    private const IP_CACHE_PREFIX = 'sec:ffraud:ip:v1:';

    private const EMAIL_CACHE_PREFIX = 'sec:ffraud:email:v1:';

    public function __construct(
        private readonly SettingService $settings,
    ) {}

    /**
     * 当前生效的 FFraud 配置（已合并 config/security_access.php 与后台安全策略设置）。
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->settings->getFfraudConfig();
    }

    /**
     * 管理端展示用的脱敏配置（绝不返回明文 API Key）。
     *
     * @return array<string, mixed>
     */
    public function publicPolicyConfig(): array
    {
        $config = $this->config();
        $hasApiKey = trim((string) ($config['api_key'] ?? '')) !== '';
        unset($config['api_key']);
        $config['has_api_key'] = $hasApiKey;

        return $config;
    }

    /**
     * 注册链路统一入口：依次检查来源 IP 信誉与候选邮箱信誉，任一命中策略即抛出 BusinessException。
     */
    public function assertRegistrationAllowed(?string $ip, ?string $email = null, string $scene = 'register'): void
    {
        $config = $this->config();
        if (! (bool) ($config['enabled'] ?? false)) {
            return;
        }

        if ((bool) ($config['check_ip'] ?? true)) {
            $ipResult = $this->evaluateIp($ip, $config);
            if (! $ipResult['allowed']) {
                Log::info('[security:ffraud] registration blocked by ip reputation', [
                    'scene' => $scene,
                    'risk' => $ipResult['risk'],
                    'fraud_score' => $ipResult['fraud_score'],
                    'reason_code' => $ipResult['reason_code'],
                    'threat_tags' => $ipResult['threat_tags'],
                ]);

                throw new BusinessException(
                    $ipResult['message'],
                    self::REJECTED_ERROR_CODE,
                    422,
                    [
                        'scope' => 'ffraud_reputation',
                        'check' => 'ip',
                        'reason_code' => $ipResult['reason_code'],
                        'risk' => $ipResult['risk'],
                        'fraud_score' => $ipResult['fraud_score'],
                    ]
                );
            }
        }

        $trimmedEmail = trim((string) ($email ?? ''));
        if ($trimmedEmail !== '' && (bool) ($config['check_email'] ?? true)) {
            $emailResult = $this->evaluateEmail($trimmedEmail, $config);
            if (! $emailResult['allowed']) {
                Log::info('[security:ffraud] registration blocked by email reputation', [
                    'scene' => $scene,
                    'email_type' => $emailResult['email_type'],
                    'reason_code' => $emailResult['reason_code'],
                    'has_did_you_mean' => $emailResult['did_you_mean'] !== null,
                ]);

                $payload = [
                    'scope' => 'ffraud_reputation',
                    'check' => 'email',
                    'reason_code' => $emailResult['reason_code'],
                    'email_type' => $emailResult['email_type'],
                ];
                if ($emailResult['did_you_mean'] !== null) {
                    $payload['did_you_mean'] = $emailResult['did_you_mean'];
                }

                throw new BusinessException(
                    $emailResult['message'],
                    self::REJECTED_ERROR_CODE,
                    422,
                    $payload
                );
            }
        }
    }

    /**
     * 评估单个 IP 的 FFraud 信誉。
     *
     * @param  array<string, mixed>|null  $overrideConfig
     * @return array{
     *     allowed: bool,
     *     skipped: bool,
     *     reason_code: string,
     *     message: string,
     *     risk: string,
     *     fraud_score: int|null,
     *     threat_tags: list<string>
     * }
     */
    public function evaluateIp(?string $ip, ?array $overrideConfig = null): array
    {
        $config = $overrideConfig ?? $this->config();
        $normalizedIp = trim((string) ($ip ?? ''));

        // 本地回环与私网/保留段 IP 无法由 FFraud 评估（上游会返回 2001 INVALID_IP），直接跳过
        if ($normalizedIp === ''
            || filter_var($normalizedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return $this->ipAllowed(skipped: true, reasonCode: 'non_public_ip');
        }

        $data = $this->fetchIpIntelligence($normalizedIp, $config);
        if ($data === null) {
            return $this->handleIpUpstreamFailure($config);
        }

        $fraudScore = is_numeric($data['fraud_score'] ?? null) ? (int) $data['fraud_score'] : null;
        $risk = strtolower(trim((string) ($data['risk'] ?? '')));
        $threatTags = is_array($data['threat_tags'] ?? null)
            ? array_values(array_map(static fn (mixed $item): string => (string) $item, $data['threat_tags']))
            : [];

        $maxScore = max(1, min(100, (int) ($config['ip_max_fraud_score'] ?? 85)));
        $isTor = (bool) ($data['tor'] ?? false);
        $isProxy = (bool) ($data['proxy'] ?? false) || (bool) ($data['is_residential_proxy'] ?? false);
        $isVpn = (bool) ($data['vpn'] ?? false);
        $isHosting = (bool) ($data['hosting'] ?? false);
        $isAbuser = (bool) ($data['is_abuser'] ?? false);
        $recentAbuse = (bool) ($data['recent_abuse'] ?? false);

        if ($risk === 'critical' || ($fraudScore !== null && $fraudScore >= $maxScore)) {
            return $this->ipBlocked('high_fraud_score', '当前网络环境风险过高，暂不支持注册', $risk, $fraudScore, $threatTags);
        }

        if ($risk === 'high' && $recentAbuse) {
            return $this->ipBlocked('high_risk_recent_abuse', '当前 IP 存在近期滥用记录，暂不支持注册', $risk, $fraudScore, $threatTags);
        }

        if ((bool) ($config['ip_block_abuser'] ?? true) && ($isAbuser || $recentAbuse)) {
            return $this->ipBlocked('ip_abuser', '当前 IP 命中威胁情报滥用记录，暂不支持注册', $risk, $fraudScore, $threatTags);
        }

        if ((bool) ($config['ip_block_tor'] ?? true) && $isTor) {
            return $this->ipBlocked('tor_exit', '暂不支持通过 Tor 匿名网络注册账号', $risk, $fraudScore, $threatTags);
        }

        if ((bool) ($config['ip_block_proxy'] ?? true) && $isProxy) {
            return $this->ipBlocked('proxy_detected', '检测到代理网络，请关闭代理后重试注册', $risk, $fraudScore, $threatTags);
        }

        if ((bool) ($config['ip_block_vpn'] ?? false) && $isVpn) {
            return $this->ipBlocked('vpn_detected', '检测到 VPN 网络，请切换常规网络后重试注册', $risk, $fraudScore, $threatTags);
        }

        if ((bool) ($config['ip_block_hosting'] ?? false) && $isHosting) {
            return $this->ipBlocked('hosting_network', '暂不支持数据中心/机房网络直接注册，请切换常用网络', $risk, $fraudScore, $threatTags);
        }

        return [
            'allowed' => true,
            'skipped' => false,
            'reason_code' => 'ok',
            'message' => '',
            'risk' => $risk,
            'fraud_score' => $fraudScore,
            'threat_tags' => $threatTags,
        ];
    }

    /**
     * 评估单个邮箱的 FFraud 信誉。
     *
     * @param  array<string, mixed>|null  $overrideConfig
     * @return array{
     *     allowed: bool,
     *     skipped: bool,
     *     reason_code: string,
     *     message: string,
     *     email_type: string,
     *     did_you_mean: string|null,
     *     normalized_email: string|null
     * }
     */
    public function evaluateEmail(string $email, ?array $overrideConfig = null): array
    {
        $config = $overrideConfig ?? $this->config();
        $trimmed = trim($email);
        if ($trimmed === '') {
            return $this->emailAllowed(skipped: true, reasonCode: 'empty_email');
        }

        $data = $this->fetchEmailIntelligence($trimmed, $config);
        if ($data === null) {
            return $this->handleEmailUpstreamFailure($config);
        }

        $emailType = strtolower(trim((string) ($data['email_type'] ?? '')));
        $validFormat = array_key_exists('valid_format', $data) ? (bool) $data['valid_format'] : true;
        $mxFound = array_key_exists('mx_found', $data) ? $data['mx_found'] : null;
        $domainRegistered = array_key_exists('domain_registered', $data) ? $data['domain_registered'] : null;
        $isDisposable = (bool) ($data['is_disposable'] ?? false);
        $isAliasService = (bool) ($data['is_alias_service'] ?? false);
        $isKnownSpammer = (bool) ($data['is_known_spammer'] ?? false);
        $communityBlacklisted = (bool) ($data['community_blacklisted'] ?? false);
        $isRoleAddress = (bool) ($data['is_role_address'] ?? false);
        $keyedBlocked = (bool) ($data['blocked'] ?? false);
        $blockedBecause = strtolower(trim((string) ($data['blocked_because'] ?? '')));
        $didYouMean = is_string($data['did_you_mean'] ?? null) && trim((string) $data['did_you_mean']) !== ''
            ? trim((string) $data['did_you_mean'])
            : null;
        $normalizedEmail = is_string($data['normalized_email'] ?? null) && trim((string) $data['normalized_email']) !== ''
            ? trim((string) $data['normalized_email'])
            : null;

        if ($emailType === 'invalid' || ! $validFormat || $mxFound === false || $domainRegistered === false) {
            $message = $didYouMean !== null
                ? "该邮箱不可用或域名无有效收信记录，您是否想输入 {$didYouMean}？"
                : '该邮箱地址无效或域名无法接收邮件，请更换常用邮箱';

            return $this->emailBlocked('invalid_email', $message, $emailType !== '' ? $emailType : 'invalid', $didYouMean, $normalizedEmail);
        }

        if ((bool) ($config['email_block_spammer'] ?? true) && ($isKnownSpammer || $communityBlacklisted)) {
            return $this->emailBlocked('spammer_email', '该邮箱命中垃圾邮件/滥用信誉黑名单，暂不支持注册', $emailType, $didYouMean, $normalizedEmail);
        }

        $isAlias = $emailType === 'alias' || $isAliasService;
        $isTemp = $emailType === 'temp' || ($isDisposable && ! $isAlias);

        if ((bool) ($config['email_block_disposable'] ?? true) && $isTemp) {
            return $this->emailBlocked('disposable_email', '暂不支持使用临时/一次性邮箱注册，请使用常用邮箱', $emailType !== '' ? $emailType : 'temp', $didYouMean, $normalizedEmail);
        }

        if ((bool) ($config['email_block_alias'] ?? true) && $isAlias) {
            return $this->emailBlocked('alias_email', '暂不支持使用隐私转发/别名邮箱注册，请使用常用邮箱', $emailType !== '' ? $emailType : 'alias', $didYouMean, $normalizedEmail);
        }

        if ((bool) ($config['email_block_role'] ?? false) && $isRoleAddress) {
            return $this->emailBlocked('role_email', '暂不支持使用公共角色邮箱（如 admin@ / support@）注册', $emailType, $didYouMean, $normalizedEmail);
        }

        // 若配置了 FFraud API Key，尊重账户在 FFraud 侧配置的 allow/block list 与规则判定
        if ($keyedBlocked) {
            $reasonCode = $blockedBecause !== '' ? 'ffraud_'.$blockedBecause : 'ffraud_blocked';
            $message = $didYouMean !== null
                ? "该邮箱未通过信誉校验，您是否想输入 {$didYouMean}？"
                : '该邮箱未通过信誉安全校验，请更换常用邮箱';

            return $this->emailBlocked($reasonCode, $message, $emailType, $didYouMean, $normalizedEmail);
        }

        return [
            'allowed' => true,
            'skipped' => false,
            'reason_code' => 'ok',
            'message' => '',
            'email_type' => $emailType !== '' ? $emailType : 'normal',
            'did_you_mean' => $didYouMean,
            'normalized_email' => $normalizedEmail,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function fetchIpIntelligence(string $ip, array $config): ?array
    {
        $canonicalIp = $this->canonicalizeIpForUrl($ip);
        if ($canonicalIp === null) {
            return null;
        }

        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $apiBase = $this->apiBase($config);
        $cacheKey = self::IP_CACHE_PREFIX.hash('sha256', ($apiKey !== '' ? 'v1' : 'pub').'|'.$apiBase.'|'.strtolower($canonicalIp));

        $cached = $this->readCache($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $timeout = $this->timeoutSeconds($config);
        $rawEndpoint = $apiKey !== ''
            ? $apiBase.'/v1/ip/check'
            : $apiBase.'/public/ip/'.rawurlencode($canonicalIp);

        try {
            $httpOptions = [];
            $endpoint = $this->validateOutboundEndpoint($rawEndpoint, $httpOptions);

            $pending = Http::acceptJson()
                ->timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->withOptions($httpOptions);

            if ($apiKey !== '') {
                $response = $pending->withHeaders(['X-API-Key' => $apiKey])->post($endpoint, ['ip' => $canonicalIp]);
            } else {
                $response = $pending->get($endpoint);
            }

            if (! $response->successful()) {
                Log::warning('[security:ffraud] ip check non-2xx response', [
                    'status' => $response->status(),
                    'endpoint' => OutboundEndpointPolicy::maskUrl($endpoint),
                    'body' => SensitiveDataSanitizer::sanitizeText(substr($response->body(), 0, 500)),
                ]);

                return null;
            }

            $json = $response->json();
            if (! is_array($json)) {
                return null;
            }

            if (array_key_exists('success', $json) && $json['success'] === false) {
                return null;
            }

            $ttl = max(30, min(86400, (int) ($config['cache_ttl_ip_seconds'] ?? 600)));
            $this->writeCache($cacheKey, $json, $ttl);

            return $json;
        } catch (\Throwable $exception) {
            Log::warning('[security:ffraud] ip check request failed', [
                'endpoint' => OutboundEndpointPolicy::maskUrl($rawEndpoint),
                'exception' => $exception::class,
                'message' => SensitiveDataSanitizer::sanitizeText($exception->getMessage()),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    private function fetchEmailIntelligence(string $email, array $config): ?array
    {
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $apiBase = $this->apiBase($config);
        $cacheKey = self::EMAIL_CACHE_PREFIX.hash('sha256', ($apiKey !== '' ? 'v1' : 'pub').'|'.$apiBase.'|'.strtolower($email));

        $cached = $this->readCache($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $timeout = $this->timeoutSeconds($config);
        $rawEndpoint = $apiKey !== ''
            ? $apiBase.'/v1/email/check'
            : $apiBase.'/public/email/check';

        try {
            $httpOptions = [];
            $endpoint = $this->validateOutboundEndpoint($rawEndpoint, $httpOptions);

            $pending = Http::acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->withOptions($httpOptions);

            if ($apiKey !== '') {
                $pending = $pending->withHeaders(['X-API-Key' => $apiKey]);
            }

            $response = $pending->post($endpoint, ['email' => $email]);

            if (! $response->successful()) {
                Log::warning('[security:ffraud] email check non-2xx response', [
                    'status' => $response->status(),
                    'endpoint' => OutboundEndpointPolicy::maskUrl($endpoint),
                    'body' => SensitiveDataSanitizer::sanitizeText(substr($response->body(), 0, 500)),
                ]);

                return null;
            }

            $json = $response->json();
            if (! is_array($json)) {
                return null;
            }

            if (array_key_exists('success', $json) && $json['success'] === false) {
                return null;
            }

            $ttl = max(30, min(86400, (int) ($config['cache_ttl_email_seconds'] ?? 1800)));
            $this->writeCache($cacheKey, $json, $ttl);

            return $json;
        } catch (\Throwable $exception) {
            Log::warning('[security:ffraud] email check request failed', [
                'endpoint' => OutboundEndpointPolicy::maskUrl($rawEndpoint),
                'exception' => $exception::class,
                'message' => SensitiveDataSanitizer::sanitizeText($exception->getMessage()),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function handleIpUpstreamFailure(array $config): array
    {
        if (strtolower(trim((string) ($config['fail_mode'] ?? 'open'))) === 'closed') {
            return $this->ipBlocked('upstream_unavailable', '当前注册信誉校验服务暂时不可用，请稍后重试', 'unknown', null, []);
        }

        return $this->ipAllowed(skipped: true, reasonCode: 'upstream_fail_open');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function handleEmailUpstreamFailure(array $config): array
    {
        if (strtolower(trim((string) ($config['fail_mode'] ?? 'open'))) === 'closed') {
            return $this->emailBlocked('upstream_unavailable', '当前邮箱信誉校验服务暂时不可用，请稍后重试', 'unknown', null, null);
        }

        return $this->emailAllowed(skipped: true, reasonCode: 'upstream_fail_open');
    }

    /**
     * @param  list<string>  $threatTags
     */
    private function ipBlocked(string $reasonCode, string $message, string $risk, ?int $fraudScore, array $threatTags): array
    {
        return [
            'allowed' => false,
            'skipped' => false,
            'reason_code' => $reasonCode,
            'message' => $message,
            'risk' => $risk,
            'fraud_score' => $fraudScore,
            'threat_tags' => $threatTags,
        ];
    }

    private function ipAllowed(bool $skipped, string $reasonCode): array
    {
        return [
            'allowed' => true,
            'skipped' => $skipped,
            'reason_code' => $reasonCode,
            'message' => '',
            'risk' => 'none',
            'fraud_score' => null,
            'threat_tags' => [],
        ];
    }

    private function emailBlocked(string $reasonCode, string $message, string $emailType, ?string $didYouMean, ?string $normalizedEmail): array
    {
        return [
            'allowed' => false,
            'skipped' => false,
            'reason_code' => $reasonCode,
            'message' => $message,
            'email_type' => $emailType,
            'did_you_mean' => $didYouMean,
            'normalized_email' => $normalizedEmail,
        ];
    }

    private function emailAllowed(bool $skipped, string $reasonCode): array
    {
        return [
            'allowed' => true,
            'skipped' => $skipped,
            'reason_code' => $reasonCode,
            'message' => '',
            'email_type' => 'normal',
            'did_you_mean' => null,
            'normalized_email' => null,
        ];
    }

    /**
     * 校验并规范化外部 IP（仅允许合法 IPv4/IPv6 字面量），防止路径穿越或 SSRF 注入。
     *
     * @psalm-taint-escape ssrf
     */
    private function canonicalizeIpForUrl(string $ip): ?string
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return null;
        }

        $normalized = @inet_ntop($binary);

        return is_string($normalized) && $normalized !== '' ? $normalized : null;
    }

    /**
     * 通过 OutboundEndpointPolicy 完成 HTTPS、公网地址与 DNS 固定校验并返回安全端点 URL。
     *
     * @param  array<string, mixed>  $httpOptions
     *
     * @psalm-taint-escape ssrf
     */
    private function validateOutboundEndpoint(string $url, array &$httpOptions): string
    {
        $httpOptions = OutboundEndpointPolicy::httpOptions($url, httpsOnly: true);

        return $url;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function apiBase(array $config): string
    {
        $base = rtrim(trim((string) ($config['api_base'] ?? 'https://api.ffraud.com')), '/');

        return $base !== '' ? $base : 'https://api.ffraud.com';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function timeoutSeconds(array $config): int
    {
        $timeout = (int) ($config['timeout_seconds'] ?? 5);

        return max(2, min(15, $timeout));
    }

    private function readCache(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function writeCache(string $key, array $value, int $ttlSeconds): void
    {
        try {
            Cache::put($key, $value, now()->addSeconds($ttlSeconds));
        } catch (\Throwable) {
            // 缓存不可用时不阻断主流程
        }
    }
}
