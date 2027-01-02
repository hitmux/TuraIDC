<?php

declare(strict_types=1);

namespace App\Services\Auth\WebAuthn;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use App\Support\AccountIdentifier;
use App\Support\DatabaseSchema;
use App\Support\SecretLogData;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;

/**
 * Passkey（WebAuthn）注册与认证。
 *
 * 为什么依赖 lbuchs/WebAuthn（MIT，纯 PHP）：WebAuthn 的 CBOR 解析、COSE
 * 公钥转换、attestation/assertion 签名校验都是密码学细节，手写等于自己造
 * 安全漏洞；这个库无框架依赖、单类实现，比 spomky-labs 全家桶轻。
 *
 * 关键安全约束：
 * - challenge 一次性原子消费（Cache::lock + pull），且强绑定 purpose（register/login）、
 *   user_type、user_id、rp_id 与 User-Agent 指纹，防止跨意图/跨账号/跨端重放；
 * - RP ID / Origin 必须命中受信任来源白名单，拒绝伪造 Origin 头劫持 rpId；
 * - 本服务不签会话：assertion 通过后返回凭证归属，会话由 AuthService 收尾，
 *   与密码登录共用同一段行锁复验 / last_login / 登录日志 / token 签发逻辑。
 */
class WebAuthnService
{
    /** challenge 缓存时长（秒） */
    private const CHALLENGE_TTL_SECONDS = 300;

    /** Passkey Step-Up 一次性证明缓存时长（秒） */
    private const STEP_UP_PROOF_TTL_SECONDS = 300;

    /** 与 2FA / OAuth PKCE 保持一致，落到 redis_volatile 防止业务缓存清理误伤 */
    private const CHALLENGE_STORE = 'redis_volatile';

    /**
     * 浏览器侧认证器弹窗的超时（秒）。
     *
     * 与 challenge 缓存时长分开：避免系统认证弹窗挂满 5 分钟；服务端一次性 challenge 保留 300 秒。
     */
    private const AUTHENTICATOR_TIMEOUT_SECONDS = 60;

    /** Passkey 允许的 attestation 传输格式：我们不做 attestation 白名单校验 */
    private const ATTESTATION_FORMATS = ['none', 'android-key', 'android-safetynet', 'apple', 'fido-u2f', 'packed', 'tpm'];

    /** 每账号最多绑定的 Passkey 数量（防止无限绑定） */
    private const MAX_CREDENTIALS = 10;

    /**
     * 下发注册挑战（已登录用户添加 Passkey）。
     *
     * @return array{publicKey: array<string, mixed>, challenge_token: string}
     */
    public function createRegistrationOptions(
        string $userType,
        int $userId,
        string $username,
        string $displayName = '',
        ?string $userAgent = null,
        bool $stepUpVerified = false,
    ): array {
        $this->assertCredentialQuota($userType, $userId);

        $excludeIds = WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->pluck('credential_id')
            ->map(fn ($id) => $this->decodeBase64Url((string) $id))
            ->filter()
            ->values()
            ->all();

        $rpId = $this->resolveRpId($userType);
        $webAuthn = $this->makeWebAuthn($rpId);

        $args = $webAuthn->getCreateArgs(
            $userId.':'.$username,
            $username,
            $displayName !== '' ? $displayName : $username,
            self::AUTHENTICATOR_TIMEOUT_SECONDS,
            true,   // resident key：支持无用户名登录
            true,   // 要求用户验证（生物识别 / PIN）
            null,
            $excludeIds,
        );

        return [
            'publicKey' => $args->publicKey,
            'challenge_token' => $this->storeChallenge(
                challenge: $webAuthn->getChallenge(),
                purpose: 'register',
                userType: $userType,
                userId: $userId,
                rpId: $rpId,
                userAgent: $userAgent,
                stepUpVerified: $stepUpVerified,
            ),
        ];
    }

    /**
     * 校验 attestation 并落库。
     *
     * @param  array<string, mixed>  $payload
     */
    public function register(
        string $userType,
        int $userId,
        array $payload,
        ?string $userAgent = null,
        bool $requireStepUp = false,
    ): WebAuthnCredential {
        $rpId = $this->resolveRpId($userType);
        $consumed = $this->consumeChallenge(
            token: (string) ($payload['challenge_token'] ?? ''),
            expectedPurpose: 'register',
            expectedUserType: $userType,
            expectedUserId: $userId,
            expectedRpId: $rpId,
            userAgent: $userAgent,
        );
        if ($requireStepUp && ! $consumed['step_up_verified']) {
            throw new BusinessException('请先完成安全身份验证后再添加 Passkey', 40300, 403);
        }

        $challenge = $consumed['challenge'];
        $clientDataJson = $this->decodeBase64Url((string) ($payload['client_data_json'] ?? ''));
        $this->assertTrustedClientDataOrigin($userType, $clientDataJson);

        $webAuthn = $this->makeWebAuthn($rpId);

        try {
            $data = $webAuthn->processCreate(
                $clientDataJson,
                $this->decodeBase64Url((string) ($payload['attestation_object'] ?? '')),
                $challenge,
                true,
                true,
            );
        } catch (\Throwable $exception) {
            Log::warning('Passkey 注册校验失败', SecretLogData::sanitize([
                'user_type' => $userType,
                'user_id' => $userId,
                'exception' => $exception,
            ]));

            throw new BusinessException('Passkey 校验失败，请重试', 42200, 422);
        }

        $credentialIdBinary = $data->credentialId instanceof ByteBuffer
            ? $data->credentialId->getBinaryString()
            : (string) $data->credentialId;
        $credentialId = $this->encodeBase64Url($credentialIdBinary);
        $hash = hash('sha256', $credentialId);

        $transports = collect((array) ($payload['transports'] ?? []))
            ->map(fn ($item) => strtolower(trim((string) $item)))
            ->filter(fn (string $item) => in_array($item, ['usb', 'nfc', 'ble', 'hybrid', 'internal'], true))
            ->unique()
            ->values()
            ->all();

        // 在行锁事务内复核配额与唯一性，堵住并发注册突破 MAX_CREDENTIALS 上限
        return DB::transaction(function () use ($userType, $userId, $credentialId, $hash, $data, $payload, $transports): WebAuthnCredential {
            if ($userType === UserTwoFactor::TYPE_ADMIN) {
                AdminUser::query()->whereKey($userId)->lockForUpdate()->first();
            } else {
                User::query()->whereKey($userId)->lockForUpdate()->first();
            }

            $this->assertCredentialQuota($userType, $userId);

            if (WebAuthnCredential::query()->where('credential_hash', $hash)->exists()) {
                throw new BusinessException('该 Passkey 已经绑定过了', 42200, 422);
            }

            return WebAuthnCredential::query()->create([
                'user_type' => $userType,
                'user_id' => $userId,
                'credential_id' => $credentialId,
                'credential_hash' => $hash,
                'public_key' => (string) $data->credentialPublicKey,
                'sign_count' => max((int) $data->signatureCounter, 0),
                'aaguid' => $this->normalizeAaguid($data->AAGUID ?? null),
                'label' => Str::substr(trim((string) ($payload['label'] ?? '')), 0, 100),
                'transports' => $transports,
            ]);
        });
    }

    /**
     * 无密码登录第一步：按账号名下发 allowCredentials 挑战。
     *
     * 账号不存在、没绑 Passkey、账号禁用都返回同一个错误：这个接口免鉴权，
     * 错误文案不能变成「这个账号有没有 Passkey」的探测器；响应亦不暴露内部 user_id。
     *
     * @return array{publicKey: array<string, mixed>, challenge_token: string}
     */
    public function createLoginOptions(string $userType, string $identifier, ?string $userAgent = null): array
    {
        // 先校验 Origin/RP ID，避免非法跨站请求探测账号是否绑定 Passkey
        $rpId = $this->resolveRpId($userType);

        $user = $this->findAuthUser($userType, $identifier);
        $credentials = $user === null
            ? collect()
            : WebAuthnCredential::query()->forIdentity($userType, (int) $user->id)->get();

        if ($user === null || $credentials->isEmpty()) {
            throw new BusinessException('该账号未绑定 Passkey', 42200, 422);
        }

        if ((int) $user->status !== 1 || ($user instanceof User && $user->trashed())) {
            throw new BusinessException('该账号未绑定 Passkey', 42200, 422);
        }

        $webAuthn = $this->makeWebAuthn($rpId);

        $args = $webAuthn->getGetArgs(
            $credentials->map(fn (WebAuthnCredential $credential) => $this->decodeBase64Url((string) $credential->credential_id))
                ->filter()
                ->values()
                ->all(),
            self::AUTHENTICATOR_TIMEOUT_SECONDS,
            true,
            true,
            true,
            true,
            true,
            true,
        );

        return [
            'publicKey' => $args->publicKey,
            'challenge_token' => $this->storeChallenge(
                challenge: $webAuthn->getChallenge(),
                purpose: 'login',
                userType: $userType,
                userId: (int) $user->id,
                rpId: $rpId,
                userAgent: $userAgent,
            ),
        ];
    }

    /**
     * 校验 assertion。通过后返回凭证（其 user_id 即登录账号），并回写计数器。
     *
     * 仅从服务端 challenge 缓存载荷解析 user_id，忽略客户端回传的任何 user_id 字段。
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyLogin(string $userType, array $payload, ?string $userAgent = null): WebAuthnCredential
    {
        return $this->verifyAssertion($userType, 'login', null, $payload, $userAgent);
    }

    /**
     * 下发已有 Passkey 的 Step-Up 校验挑战（用于无密码 / 纯 OAuth 用户新增或删除备用 Passkey）。
     *
     * 使用独立 purpose='step_up'，与 login / register 挑战完全隔离，杜绝跨意图重放。
     *
     * @return array{publicKey: array<string, mixed>, challenge_token: string}
     */
    public function createStepUpOptions(string $userType, int $userId, ?string $userAgent = null): array
    {
        $rpId = $this->resolveRpId($userType);
        $credentials = WebAuthnCredential::query()->forIdentity($userType, $userId)->get();

        if ($credentials->isEmpty()) {
            throw new BusinessException('该账号未绑定 Passkey', 42200, 422);
        }

        $webAuthn = $this->makeWebAuthn($rpId);
        $args = $webAuthn->getGetArgs(
            $credentials->map(fn (WebAuthnCredential $credential) => $this->decodeBase64Url((string) $credential->credential_id))
                ->filter()
                ->values()
                ->all(),
            self::AUTHENTICATOR_TIMEOUT_SECONDS,
            true,
            true,
            true,
            true,
            true,
            true,
        );

        return [
            'publicKey' => $args->publicKey,
            'challenge_token' => $this->storeChallenge(
                challenge: $webAuthn->getChallenge(),
                purpose: 'step_up',
                userType: $userType,
                userId: $userId,
                rpId: $rpId,
                userAgent: $userAgent,
            ),
        ];
    }

    /**
     * 校验用于安全操作 Step-Up 的 Passkey assertion（强制绑定当前身份与 purpose='step_up'）。
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyStepUpAssertion(
        string $userType,
        int $userId,
        array $payload,
        ?string $userAgent = null,
    ): WebAuthnCredential {
        return $this->verifyAssertion($userType, 'step_up', $userId, $payload, $userAgent);
    }

    /**
     * 签发短时一次性 Passkey Step-Up 证明令牌（例如 Passkey 登录或 Step-Up 断言通过后签发，
     * 供紧随其后的 Passkey 新增/删除操作消费，避免无密码用户死锁）。
     */
    public function issueStepUpProof(string $userType, int $userId, ?string $userAgent = null): string
    {
        $token = Str::random(48);
        $uaHash = $this->hashUserAgent($userAgent);

        Cache::store(self::CHALLENGE_STORE)->put(
            $this->stepUpProofCacheKey($token),
            [
                'user_type' => $userType,
                'user_id' => $userId,
                'ua_hash' => $uaHash !== '' ? $uaHash : null,
            ],
            self::STEP_UP_PROOF_TTL_SECONDS,
        );

        return $token;
    }

    /**
     * 原子消费一次性 Passkey Step-Up 证明令牌，校验身份与 UA 绑定。
     */
    public function consumeStepUpProof(
        string $userType,
        int $userId,
        string $token,
        ?string $userAgent = null,
    ): void {
        $token = trim($token);
        if ($token === '') {
            throw new BusinessException('缺少安全验证凭证，请重试', 42200, 422);
        }

        $key = $this->stepUpProofCacheKey($token);
        $cache = Cache::store(self::CHALLENGE_STORE);
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new BusinessException('验证会话并发锁不可用，请稍后重试', 50000, 500);
        }

        $cached = $store->lock($key.':consume', 10)->get(static fn () => $cache->pull($key));
        if (! is_array($cached)
            || (string) ($cached['user_type'] ?? '') !== $userType
            || (int) ($cached['user_id'] ?? 0) !== $userId) {
            throw new BusinessException('安全验证凭证已过期，请重新验证', 41000, 410);
        }

        $issuedUaHash = trim((string) ($cached['ua_hash'] ?? ''));
        if ($issuedUaHash !== '') {
            $currentUaHash = $this->hashUserAgent($userAgent);
            if ($currentUaHash === '' || ! hash_equals($issuedUaHash, $currentUaHash)) {
                throw new BusinessException('安全验证凭证已过期，请重新验证', 41000, 410);
            }
        }
    }

    /**
     * 物理撤销指定身份名下的全部 Passkey 凭证，返回删除条数。
     */
    public function revokeAllCredentials(string $userType, int $userId): int
    {
        if (! DatabaseSchema::hasTable('webauthn_credentials')) {
            return 0;
        }

        return (int) WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function verifyAssertion(
        string $userType,
        string $expectedPurpose,
        ?int $expectedUserId,
        array $payload,
        ?string $userAgent = null,
    ): WebAuthnCredential {
        $rpId = $this->resolveRpId($userType);

        $consumed = $this->consumeChallenge(
            token: (string) ($payload['challenge_token'] ?? ''),
            expectedPurpose: $expectedPurpose,
            expectedUserType: $userType,
            expectedUserId: $expectedUserId,
            expectedRpId: $rpId,
            userAgent: $userAgent,
        );
        $challenge = $consumed['challenge'];
        $resolvedUserId = $consumed['user_id'];

        $clientDataJson = $this->decodeBase64Url((string) ($payload['client_data_json'] ?? ''));
        $this->assertTrustedClientDataOrigin($userType, $clientDataJson);

        // 在事务内以行锁串行化读取凭证、验签与 sign_count 单调递增回写，防并发重放与计数器回退
        return DB::transaction(function () use ($userType, $resolvedUserId, $payload, $clientDataJson, $challenge, $rpId): WebAuthnCredential {
            $credential = WebAuthnCredential::query()
                ->forIdentity($userType, $resolvedUserId)
                ->where('credential_hash', hash('sha256', trim((string) ($payload['credential_id'] ?? ''))))
                ->lockForUpdate()
                ->first();

            if (! $credential instanceof WebAuthnCredential) {
                throw new BusinessException('Passkey 校验失败', 42200, 422);
            }

            $webAuthn = $this->makeWebAuthn($rpId);
            $currentSignCount = max((int) $credential->sign_count, 0);

            try {
                $webAuthn->processGet(
                    $clientDataJson,
                    $this->decodeBase64Url((string) ($payload['authenticator_data'] ?? '')),
                    $this->decodeBase64Url((string) ($payload['signature'] ?? '')),
                    (string) $credential->public_key,
                    $challenge,
                    $currentSignCount,
                    true,
                    true,
                );
            } catch (\Throwable $exception) {
                Log::warning('Passkey 断言校验失败', SecretLogData::sanitize([
                    'user_type' => $userType,
                    'user_id' => $resolvedUserId,
                    'exception' => $exception,
                ]));

                throw new BusinessException('Passkey 校验失败，请重试', 42200, 422);
            }

            $newSignCount = max((int) $webAuthn->getSignatureCounter(), 0);
            $updates = ['last_used_at' => now()];
            if ($newSignCount > $currentSignCount) {
                $updates['sign_count'] = $newSignCount;
            }

            $credential->forceFill($updates)->save();

            return $credential;
        });
    }

    /**
     * @return array<int, array{id: int, label: string, transports: array<int, string>, created_at: string|null, last_used_at: string|null}>
     */
    public function listCredentials(string $userType, int $userId): array
    {
        return WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (WebAuthnCredential $credential) => [
                'id' => (int) $credential->id,
                'label' => (string) $credential->label,
                'transports' => (array) ($credential->transports ?? []),
                'created_at' => $credential->created_at?->toIso8601String(),
                'last_used_at' => $credential->last_used_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    public function deleteCredential(string $userType, int $userId, int $credentialId): void
    {
        $deleted = WebAuthnCredential::query()
            ->forIdentity($userType, $userId)
            ->whereKey($credentialId)
            ->delete();

        if ($deleted === 0) {
            throw new BusinessException('Passkey 不存在', 40400, 404);
        }
    }

    public function hasCredentials(string $userType, int $userId): bool
    {
        return WebAuthnCredential::query()->forIdentity($userType, $userId)->exists();
    }

    private function assertCredentialQuota(string $userType, int $userId): void
    {
        $count = WebAuthnCredential::query()->forIdentity($userType, $userId)->count();

        if ($count >= self::MAX_CREDENTIALS) {
            throw new BusinessException('Passkey 数量已达上限（'.self::MAX_CREDENTIALS.' 个），请先删除不用的设备', 42200, 422);
        }
    }

    /**
     * 登录名解析：管理员按 username，客户按邮箱或手机号。
     */
    private function findAuthUser(string $userType, string $identifier): AdminUser|User|null
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        if ($userType === UserTwoFactor::TYPE_ADMIN) {
            return AdminUser::query()->where('username', $identifier)->first();
        }

        $accountType = AccountIdentifier::detectType($identifier);
        if ($accountType === 'email') {
            return User::query()->where('email', AccountIdentifier::normalizeEmail($identifier))->first();
        }

        if ($accountType === 'phone') {
            $matches = User::query()
                ->where('phone', AccountIdentifier::normalizePhone($identifier))
                ->limit(2)
                ->get();

            return $matches->count() === 1 ? $matches->first() : null;
        }

        return null;
    }

    /**
     * 在交由 lbuchs/WebAuthn 校验前，严格校验 clientDataJSON.origin 精确命中受信任来源白名单，
     * 避免依赖第三方库未锚定点号边界的正则匹配导致同后缀/子域名绕过。
     */
    private function assertTrustedClientDataOrigin(string $userType, string $clientDataJson): void
    {
        $clientData = json_decode($clientDataJson, true);
        if (! is_array($clientData) || ! is_string($clientData['origin'] ?? null)) {
            throw new BusinessException('Passkey 来源校验失败，请重试', 42200, 422);
        }

        $normalizedOrigin = $this->normalizeOrigin($clientData['origin']);
        $trustedOrigins = $this->trustedOriginsFor($userType);

        if ($normalizedOrigin === '' || ! in_array($normalizedOrigin, $trustedOrigins, true)) {
            throw new BusinessException('Passkey 请求来源不受信任', 40300, 403);
        }
    }

    private function makeWebAuthn(string $rpId): WebAuthn
    {
        $rpName = trim((string) config('app.name')) !== '' ? (string) config('app.name') : 'TuraIDC';

        // 第四参数 useBase64UrlEncoding=true：challenge / credentialId 输出
        // base64url，前端 navigator.credentials 直接可用；服务端再按需解码。
        return new WebAuthn($rpName, $rpId, self::ATTESTATION_FORMATS, true);
    }

    /**
     * Passkey 的 rpId 必须是「受信任的发起认证页面域名」，绝不能盲信任意 Origin 或 Host 头。
     *
     * 规则：
     * - 请求携带 Origin 头时，必须命中当前角色允许的受信任来源（管理端仅认 admin_url 与 app.url，不混入 cors.allowed_origins），
     *   未命中一律 403 拒绝，防止攻击者伪造 Origin 劫持 rpId 与客户端来源校验；
     * - 请求未携带 Origin 头（同域部署或 CLI/测试）时，退回请求 host，但仍必须命中可信 Origin 主机集合，阻断 Host 头投毒。
     */
    private function resolveRpId(string $userType): string
    {
        $origin = trim((string) request()->headers->get('Origin', ''));
        $trustedOrigins = $this->trustedOriginsFor($userType);

        if ($origin !== '') {
            $normalizedOrigin = $this->normalizeOrigin($origin);
            if ($normalizedOrigin === '') {
                throw new BusinessException('Passkey 请求来源不受信任', 40300, 403);
            }

            if (! in_array($normalizedOrigin, $trustedOrigins, true)) {
                throw new BusinessException('Passkey 请求来源不受信任', 40300, 403);
            }

            $originHost = parse_url($origin, PHP_URL_HOST);
            if (is_string($originHost) && $originHost !== '') {
                return strtolower($originHost);
            }
        }

        $trustedHosts = $this->trustedHostsFromOrigins($trustedOrigins);
        $host = strtolower(trim((string) request()->getHost()));
        if ($host !== '') {
            if ($trustedHosts !== [] && ! in_array($host, $trustedHosts, true)) {
                throw new BusinessException('Passkey 请求来源不受信任', 40300, 403);
            }

            return $host;
        }

        $fallback = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: '');

        return $fallback !== '' ? strtolower($fallback) : 'localhost';
    }

    /**
     * @return list<string>
     */
    private function trustedOriginsFor(string $userType): array
    {
        $candidates = $userType === UserTwoFactor::TYPE_ADMIN
            ? [(string) config('app.admin_url', ''), (string) config('app.url', '')]
            : [(string) config('app.client_console_url', ''), (string) config('app.frontend_url', ''), (string) config('app.url', '')];

        if ($userType !== UserTwoFactor::TYPE_ADMIN) {
            foreach ((array) config('cors.allowed_origins', []) as $extra) {
                if (is_string($extra) && trim($extra) !== '') {
                    $candidates[] = $extra;
                }
            }
        }

        $origins = [];
        foreach ($candidates as $url) {
            $normalized = $this->normalizeOrigin($url);
            if ($normalized !== '') {
                $origins[$normalized] = true;
            }
        }

        return array_keys($origins);
    }

    /**
     * @param  list<string>  $trustedOrigins
     * @return list<string>
     */
    private function trustedHostsFromOrigins(array $trustedOrigins): array
    {
        $hosts = [];
        foreach ($trustedOrigins as $origin) {
            $host = parse_url($origin, PHP_URL_HOST);
            if (is_string($host) && trim($host) !== '') {
                $hosts[strtolower(trim($host))] = true;
            }
        }

        return array_keys($hosts);
    }

    private function normalizeOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host']));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return $scheme.'://'.$host.':'.$port;
    }

    private function storeChallenge(
        ByteBuffer $challenge,
        string $purpose,
        string $userType,
        int $userId,
        string $rpId,
        ?string $userAgent,
        bool $stepUpVerified = false,
    ): string {
        $token = Str::random(48);
        $uaHash = $this->hashUserAgent($userAgent);

        Cache::store(self::CHALLENGE_STORE)->put(
            $this->challengeCacheKey($token),
            [
                'challenge' => base64_encode($challenge->getBinaryString()),
                'purpose' => $purpose,
                'user_type' => $userType,
                'user_id' => $userId,
                'rp_id' => $rpId,
                'ua_hash' => $uaHash !== '' ? $uaHash : null,
                'step_up_verified' => $stepUpVerified,
            ],
            self::CHALLENGE_TTL_SECONDS,
        );

        return $token;
    }

    /**
     * 原子取出即删：一次挑战只能验证一次，并核对 purpose / user_type / user_id / rp_id / UA 绑定。
     *
     * @return array{challenge: string, user_id: int, step_up_verified: bool}
     */
    private function consumeChallenge(
        string $token,
        string $expectedPurpose,
        string $expectedUserType,
        ?int $expectedUserId,
        string $expectedRpId,
        ?string $userAgent,
    ): array {
        $token = trim($token);

        if ($token === '') {
            throw new BusinessException('缺少验证会话，请重试', 42200, 422);
        }

        $key = $this->challengeCacheKey($token);
        $cache = Cache::store(self::CHALLENGE_STORE);
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new BusinessException('验证会话并发锁不可用，请稍后重试', 50000, 500);
        }
        $cached = $store->lock($key.':consume', 10)->get(static fn () => $cache->pull($key));

        if (! is_array($cached) || ! is_string($cached['challenge'] ?? null)) {
            throw new BusinessException('验证会话已过期，请重试', 41000, 410);
        }

        $cachedUserId = (int) ($cached['user_id'] ?? 0);
        if ($cachedUserId <= 0
            || (string) ($cached['purpose'] ?? '') !== $expectedPurpose
            || (string) ($cached['user_type'] ?? '') !== $expectedUserType
            || ($expectedUserId !== null && $cachedUserId !== $expectedUserId)
            || (string) ($cached['rp_id'] ?? '') !== $expectedRpId) {
            throw new BusinessException('验证会话已过期，请重试', 41000, 410);
        }

        $issuedUaHash = trim((string) ($cached['ua_hash'] ?? ''));
        if ($issuedUaHash !== '') {
            $currentUaHash = $this->hashUserAgent($userAgent);
            if ($currentUaHash === '' || ! hash_equals($issuedUaHash, $currentUaHash)) {
                throw new BusinessException('验证会话已过期，请重试', 41000, 410);
            }
        }

        $binary = base64_decode($cached['challenge'], true);

        if (! is_string($binary) || $binary === '') {
            throw new BusinessException('验证会话已过期，请重试', 41000, 410);
        }

        return [
            'challenge' => $binary,
            'user_id' => $cachedUserId,
            'step_up_verified' => (bool) ($cached['step_up_verified'] ?? false),
        ];
    }

    private function hashUserAgent(?string $userAgent): string
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $userAgent), 'UTF-8')) ?? '';

        return $normalized !== '' ? hash('sha256', $normalized) : '';
    }

    private function challengeCacheKey(string $token): string
    {
        return 'webauthn:challenge:'.hash('sha256', $token);
    }

    private function stepUpProofCacheKey(string $token): string
    {
        return 'webauthn:step_up_proof:'.hash('sha256', $token);
    }

    private function normalizeAaguid(mixed $raw): ?string
    {
        $value = $raw instanceof ByteBuffer
            ? $raw->getBinaryString()
            : (is_string($raw) ? $raw : '');

        if ($value === '') {
            return null;
        }

        // WebAuthn 标准 AAGUID 为 16 字节二进制，需转换为小写 UUID 文本以兼容 MySQL utf8mb4 strict 模式
        if (strlen($value) === 16) {
            if ($value === str_repeat("\x00", 16)) {
                return null;
            }

            $hex = bin2hex($value);

            return sprintf(
                '%s-%s-%s-%s-%s',
                substr($hex, 0, 8),
                substr($hex, 8, 4),
                substr($hex, 12, 4),
                substr($hex, 16, 4),
                substr($hex, 20, 12),
            );
        }

        $trimmed = trim($value);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $trimmed) === 1) {
            return strtolower($trimmed);
        }

        return null;
    }

    private function encodeBase64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function decodeBase64Url(string $encoded): string
    {
        $encoded = trim($encoded);

        if ($encoded === '') {
            return '';
        }

        $normalized = strtr($encoded, '-_', '+/');
        $normalized .= str_repeat('=', (4 - strlen($normalized) % 4) % 4);
        $decoded = base64_decode($normalized, true);

        return is_string($decoded) ? $decoded : '';
    }
}
