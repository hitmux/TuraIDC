<?php

declare(strict_types=1);

namespace App\Services\Auth\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Auth\SocialLoginService;
use App\Services\Referral\ReferralService;
use App\Services\Security\EmailPolicyService;
use App\Services\System\OperationLogService;
use App\Support\TextSanitizer;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 第三方登录编排（配置驱动的通用 OAuth）。
 *
 * 分工：
 * - 本服务负责「状态机」：发起授权、回调校验、身份落库、登录意图分流；
 * - OAuthDriverInterface 负责「协议细节」；
 * - SocialLoginService 负责「绑定关系」（已有实现，直接复用，避免第二套真源）；
 * - AuthService::issueClientSession 负责「签发 token」，两步验证、禁用拦截与邮箱黑名单由它内部兜底。
 *
 * 关键安全约束：
 * 1. state 一次性消费（SocialLoginService::consumeState 原子锁 + pull）；
 * 2. PKCE verifier 只存在服务端缓存里，不经过浏览器；
 * 3. 回调后不直接把 token 塞进 URL，而是换一个 30 秒的一次性 exchange code，
 *    由前端用 XHR 换正式 token（URL 会进浏览器历史与 Referer）；
 * 4. 自动注册严格走 EmailPolicyService 准入（邮箱黑名单 / 后缀白名单 / Gmail 同源去重）。
 */
class OAuthLoginService
{
    private const PKCE_CACHE_PREFIX = 'oauth:pkce:';

    private const PKCE_STORE = 'redis_volatile';

    private const EXCHANGE_CACHE_PREFIX = 'oauth:exchange:';

    private const EXCHANGE_TTL_SECONDS = 30;

    public function __construct(
        private readonly SocialLoginService $socialLoginService,
        private readonly AuthService $authService,
        private readonly OAuthDriverFactory $driverFactory,
        private readonly ?EmailPolicyService $emailPolicyService = null,
        private readonly ?OperationLogService $operationLogService = null,
    ) {}

    /**
     * 发起授权：返回前端该跳去的地址。
     *
     * @param  array{intent: string, user_id?: int|null, redirect_to?: string, browser_nonce?: string}  $context
     * @return array{url: string, state: string}
     */
    public function start(string $providerCode, array $context, string $callbackUrl): array
    {
        $provider = $this->resolveEnabledProvider($providerCode);
        $driver = $this->driverFactory->make($provider);

        // intent 是契约里的必填项，由调用方（控制器）固定传入
        $intent = (string) $context['intent'];

        // GitHub 不支持 PKCE，此时 verifier 留空，驱动自行忽略
        $codeVerifier = Str::random(64);
        $browserNonce = trim((string) ($context['browser_nonce'] ?? ''));

        $state = $this->socialLoginService->issueState($provider->code, $provider->code, [
            'intent' => $intent,
            'user_id' => $context['user_id'] ?? null,
        ]);

        Cache::store(self::PKCE_STORE)->put(
            self::PKCE_CACHE_PREFIX.sha1($state),
            [
                'code_verifier' => $codeVerifier,
                'redirect_to' => (string) ($context['redirect_to'] ?? ''),
                'browser_nonce_hash' => $browserNonce !== '' ? hash('sha256', $browserNonce) : '',
            ],
            600
        );

        return [
            'url' => $driver->authorizationUrl($provider, $callbackUrl, $state, $codeVerifier),
            'state' => $state,
        ];
    }

    /**
     * 处理回调：换令牌、取资料、决定 登录/注册/绑定，最后发一次性 exchange code。
     *
     * redirect_to 只在绑定流程出现（回调 302 落回发起页），登录流程固定回登录页。
     *
     * @return array{action: string, code: string, token?: string, requires_2fa?: bool, challenge_token?: string, register_intent?: string, redirect_to?: string}
     */
    public function handleCallback(
        string $code,
        string $state,
        string $ip,
        ?string $userAgent,
        ?string $browserNonce = null,
    ): array {
        $statePayload = $this->socialLoginService->consumeState($state);
        $provider = $this->resolveEnabledProvider($statePayload['provider']);

        $pkce = Cache::store(self::PKCE_STORE)->pull(self::PKCE_CACHE_PREFIX.sha1($state));
        if (! is_array($pkce)) {
            // fail-closed：PKCE / browser_nonce 上下文丢失时绝不静默跳过安全校验
            throw new BusinessException('第三方登录安全校验已过期，请重新发起', 42200, 422);
        }

        $codeVerifier = trim((string) ($pkce['code_verifier'] ?? ''));
        if ($codeVerifier === '') {
            throw new BusinessException('第三方登录安全校验失败，请重新发起', 42200, 422);
        }

        $redirectTo = (string) ($pkce['redirect_to'] ?? '');
        $expectedNonceHash = (string) ($pkce['browser_nonce_hash'] ?? '');

        if ($expectedNonceHash !== '') {
            $actualNonce = trim((string) $browserNonce);
            if ($actualNonce === '' || ! hash_equals($expectedNonceHash, hash('sha256', $actualNonce))) {
                throw new BusinessException('第三方登录安全校验失败，请重新发起', 42200, 422);
            }
        }

        $driver = $this->driverFactory->make($provider);
        $token = $driver->exchangeCode($provider, $code, $this->callbackUrl(), $codeVerifier);
        $profile = $driver->fetchProfile($provider, $token);
        $emailVerified = ($profile['email_verified'] ?? false) === true;

        $intent = $statePayload['intent'];

        // 绑定意图：把当前登录账号与该第三方身份关联，不签发新 token
        if ($intent === 'bind') {
            $userId = (int) ($statePayload['user_id'] ?? 0);
            $user = $userId > 0 ? User::query()->find($userId) : null;

            if (! $user instanceof User) {
                throw new BusinessException('绑定第三方账号需要先登录', 40100, 401);
            }

            if ((int) $user->status !== 1 || $user->trashed()) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            if (trim((string) ($user->email ?? '')) !== '') {
                $this->emailPolicy()->assertNotBanned((string) $user->email, $ip);
            }

            $this->socialLoginService->bind($user, $provider->code, $provider->code, [
                'social_uid' => $profile['uid'],
                'nickname' => $profile['nickname'],
                'email' => $profile['email'],
                'avatar' => $profile['avatar'],
            ]);

            $result = [
                'action' => 'bound',
                'code' => $this->issueExchangeCode(['action' => 'bound', 'user_id' => (int) $user->id]),
            ];
            if ($redirectTo !== '') {
                $result['redirect_to'] = $redirectTo;
            }

            return $result;
        }

        if ($profile['email'] !== '') {
            $this->emailPolicy()->assertNotBanned($profile['email'], $ip);
        }

        // 登录意图：先看这个第三方身份有没有绑过本地账号
        $boundUser = $this->socialLoginService->findBoundUser($provider->code, $provider->code, $profile['uid']);
        $pendingSocialBind = null;

        if (! $boundUser instanceof User) {
            // 没绑过：只有上游确认「邮箱已验证」且站长显式开启该服务商的「邮箱可信」开关，
            // 才能按邮箱认领本地账号或自动注册（默认关闭，防不可靠 IdP 导致账号接管）。
            $emailTrusted = (bool) ($provider->email_claim_enabled ?? false);
            $emailVerified = $emailTrusted && $emailVerified;

            // 查本地是否有同邮箱账号
            $existingByEmail = $profile['email'] !== ''
                ? User::query()->where('email', $profile['email'])->first()
                : null;

            if ($existingByEmail instanceof User) {
                // 仅当上游明确验证该邮箱（email_verified === true）时才允许自动关联本地账号，阻断 Pre-Account Takeover
                if (! $emailVerified) {
                    throw new BusinessException(
                        '该第三方账号邮箱尚未验证，无法自动关联已有本地账号，请先本地登录后前往个人中心绑定',
                        42200,
                        422
                    );
                }

                $boundUser = $existingByEmail;

                if ((int) $boundUser->status !== 1 || $boundUser->trashed()) {
                    throw new BusinessException('账号已被禁用', 40300, 403);
                }

                if (trim((string) ($boundUser->email ?? '')) !== '') {
                    $this->emailPolicy()->assertNotBanned((string) $boundUser->email, $ip);
                }

                // 若目标账号开启了两步验证，不能在 2FA 校验通过前提前写入绑定表；
                // 交由 AuthService::issueClientSession / verifyTwoFactorLogin 在签发正式会话时原子落库绑定。
                $pendingSocialBind = [
                    'provider' => $provider->code,
                    'channel' => $provider->code,
                    'profile' => [
                        'social_uid' => $profile['uid'],
                        'nickname' => $profile['nickname'],
                        'email' => $profile['email'],
                        'avatar' => $profile['avatar'],
                    ],
                ];
            } elseif (! $provider->auto_register || ! $emailVerified) {
                // 无现有绑定且无同邮箱本地账号：未开启自动注册或邮箱尚未验证时，
                // 统一复用 SocialLoginService 的一次性 register_intent 令牌衔接注册页，
                // 不把第三方 PII 放进 URL query。
                $registerIntent = $this->socialLoginService->issueRegisterIntent(
                    $provider->code,
                    $provider->code,
                    [
                        'social_uid' => $profile['uid'],
                        'nickname' => $profile['nickname'],
                        'email' => $profile['email'],
                        'avatar' => $profile['avatar'],
                    ]
                );
                return [
                    'action' => 'register',
                    'code' => $this->issueExchangeCode([
                        'action' => 'register',
                        'provider' => $provider->code,
                        'register_intent' => $registerIntent,
                    ]),
                    'register_intent' => $registerIntent,
                ];
            } else {
                $boundUser = $this->registerFromProfile($provider, $profile, $ip);
            }
        }

        if ((int) $boundUser->status !== 1 || $boundUser->trashed()) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        if (trim((string) ($boundUser->email ?? '')) !== '') {
            $this->emailPolicy()->assertNotBanned((string) $boundUser->email, $ip);
        }

        // 不在回调阶段提前签发 PAT 或 2FA 挑战，也不在易失缓存中落明文 Bearer Token；
        // 仅签发 30 秒一次性 exchange code，推迟至 exchange() 时在行锁事务内复核账号状态、
        // 邮箱策略与密码摘要后再原子签发正式会话或 2FA 挑战。
        $exchangePayload = [
            'action' => 'login',
            'user_id' => (int) $boundUser->id,
            'provider' => (string) $provider->code,
            'driver' => (string) $provider->driver,
            'password_digest' => hash('sha256', (string) $boundUser->password),
            'pending_social_bind' => $pendingSocialBind,
            'issued_at' => now()->format('Y-m-d H:i:s'),
        ];

        return [
            'action' => 'login',
            'code' => $this->issueExchangeCode($exchangePayload),
        ];
    }

    /**
     * 用一次性 exchange code 换正式结果（前端 XHR 调用，避免 token 出现在 URL 或易失缓存中）。
     *
     * @return array<string, mixed>
     */
    public function exchange(string $code, string $ip = '', ?string $userAgent = null): array
    {
        $key = self::EXCHANGE_CACHE_PREFIX.sha1(trim($code));
        $cache = Cache::store(self::PKCE_STORE);
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new BusinessException('登录凭据并发锁不可用，请稍后重试', 50000, 500);
        }
        $payload = $store->lock($key.':consume', 10)->get(static fn () => $cache->pull($key));

        if (! is_array($payload)) {
            throw new BusinessException('登录凭据已失效，请重新发起第三方登录', 42200, 422);
        }

        if ((string) ($payload['action'] ?? '') !== 'login') {
            return $payload;
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        $user = $userId > 0 ? User::query()->find($userId) : null;

        if (! $user instanceof User || (int) $user->status !== 1 || $user->trashed()) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        $expectedPasswordDigest = is_string($payload['password_digest'] ?? null)
            ? trim($payload['password_digest'])
            : '';
        $pendingSocialBind = is_array($payload['pending_social_bind'] ?? null)
            ? $payload['pending_social_bind']
            : null;

        // 统一走既有会话签发：行锁事务内原子校验账号状态、密码摘要、邮箱黑名单与两步验证
        $session = $this->authService->issueClientSession(
            user: $user,
            ip: $ip,
            userAgent: $userAgent,
            pendingSocialBind: $pendingSocialBind,
            expectedPasswordDigest: $expectedPasswordDigest !== '' ? $expectedPasswordDigest : null,
        );

        $requiresTwoFactor = ! empty($session['requires_2fa']);
        $action = $requiresTwoFactor ? 'requires_2fa' : 'login';

        $this->operationLogs()->write(
            userId: (int) $user->id,
            userType: 'client',
            action: 'client.oauth.login',
            module: 'auth',
            targetId: (int) $user->id,
            detail: [
                'provider' => (string) ($payload['provider'] ?? ''),
                'driver' => (string) ($payload['driver'] ?? ''),
                'requires_2fa' => $requiresTwoFactor,
            ],
            ipAddress: $ip !== '' ? $ip : null,
        );

        $response = [
            'action' => $action,
            'user_id' => (int) $user->id,
            'token' => (string) ($session['token'] ?? ''),
            // 与密码登录同构的会话载荷：前端 applySessionPayload 直接消费，
            // 不需要为了拿用户资料再多打一次 /auth/info
            'user' => $session['user'] ?? null,
            'requires_2fa' => $requiresTwoFactor,
            'challenge_token' => (string) ($session['challenge_token'] ?? ''),
        ];

        if ($requiresTwoFactor) {
            $response['methods'] = (array) ($session['methods'] ?? []);
            $response['expires_at'] = (string) ($session['expires_at'] ?? '');
            $response['expires_in'] = (int) ($session['expires_in'] ?? 0);
            $response['login_method'] = (string) ($session['login_method'] ?? 'social');
            $response['can_self_recover'] = (bool) ($session['can_self_recover'] ?? false);
        }

        return $response;
    }

    /**
     * 回调地址固定由后端生成：redirect_uri 必须在服务商后台登记过，
     * 拼错一个斜杠就会 invalid_request，所以只允许一个来源。
     */
    public function callbackUrl(): string
    {
        return rtrim((string) config('idc.public_api_url', config('app.url')), '/')
            .'/api/v2/client/auth/social/oauth/callback';
    }

    /**
     * @param  array{uid: string, nickname: string, email: string, email_verified: bool, avatar: string}  $profile
     */
    private function registerFromProfile(OAuthProvider $provider, array $profile, string $ip): User
    {
        if ($profile['email'] === '') {
            throw new BusinessException('第三方账号未提供邮箱，无法自动注册，请改用邮箱注册后绑定', 42200, 422);
        }

        $gmailLock = $this->emailPolicy()->assertNewEmailAllowed($profile['email'], $ip, null, acquireLock: true);

        try {
            $this->authService->ensureUniqueClientEmail($profile['email']);

            return DB::transaction(function () use ($provider, $profile, $ip): User {
                $rawNickname = $profile['nickname'] !== '' ? $profile['nickname'] : $profile['email'];
                $nickname = Str::substr(TextSanitizer::clean($rawNickname), 0, 50);
                if ($nickname === '') {
                    $nickname = Str::substr(TextSanitizer::clean($profile['email']), 0, 50);
                }

                $user = User::query()->create([
                    'email' => $profile['email'],
                    // 第三方登录不设可用密码：先以随机串占位，随后绕过 hashed cast 写入不可用非 bcrypt 标记
                    'password' => Str::random(32),
                    'nickname' => $nickname,
                    'status' => 1,
                    'login_email_alert' => 1,
                    'last_login_at' => now(),
                    'last_login_ip' => $ip,
                ]);

                // 绕过 User 的 'password' => 'hashed' cast，写入不可用非 bcrypt 标记，
                // 使 SocialLoginService::hasPasswordLogin() 准确返回 false
                DB::table('users')
                    ->where('id', (int) $user->id)
                    ->update(['password' => '!oauth_unusable:'.bin2hex(random_bytes(16))]);
                $user->refresh();

                app(ReferralService::class)->ensureReferralCode($user);

                $this->socialLoginService->bind($user, $provider->code, $provider->code, [
                    'social_uid' => $profile['uid'],
                    'nickname' => $profile['nickname'],
                    'email' => $profile['email'],
                    'avatar' => $profile['avatar'],
                ]);

                return $user;
            });
        } finally {
            $gmailLock?->release();
        }
    }

    private function resolveEnabledProvider(string $code): OAuthProvider
    {
        $code = trim($code);

        $provider = $code !== ''
            ? OAuthProvider::query()->enabled()->where('code', $code)->first()
            : null;

        // 未启用或没配齐凭据都不该被用户端触发：给同一条提示，不泄漏配置细节
        if (! $provider instanceof OAuthProvider || ! $provider->isConfigured()) {
            throw new BusinessException('该第三方登录方式暂不可用', 42200, 422);
        }

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function issueExchangeCode(array $payload): string
    {
        $code = Str::random(48);

        Cache::store(self::PKCE_STORE)->put(self::EXCHANGE_CACHE_PREFIX.sha1($code), $payload, self::EXCHANGE_TTL_SECONDS);

        return $code;
    }

    private function emailPolicy(): EmailPolicyService
    {
        return $this->emailPolicyService ?? app(EmailPolicyService::class);
    }

    private function operationLogs(): OperationLogService
    {
        return $this->operationLogService ?? app(OperationLogService::class);
    }
}
