<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\BusinessException;
use App\Http\Middleware\EnforceAdminIpAllowlist;
use App\Jobs\SendClientLoginEmailAlertJob;
use App\Jobs\SendClientLoginFailureEmailAlertJob;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use App\Services\Auth\Contracts\TwoFactorAuthenticator;
use App\Services\Auth\TwoFactor\LoginChallengeService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use App\Services\OpenApi\ApiAccessService;
use App\Services\Referral\ReferralService;
use App\Services\Security\EmailPolicyService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\User\AdminRoleBridgeService;
use App\Support\AccountIdentifier;
use App\Support\AdminPermissions;
use App\Support\DatabaseSchema;
use App\Support\SensitiveDataSanitizer;
use App\Support\TextSanitizer;
use Carbon\CarbonInterface;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthService
{
    private const ADMIN_LOGIN_AS_CODE_TTL_SECONDS = 120;

    private const ADMIN_LOGIN_MAX_FAILED_ATTEMPTS = 5;

    /** 账号级全局锁定阈值：仅当来自多 IP 轮换攻击（>=3 个不同 IP 且累计 >=5 次）时才生效，防止单 IP 恶意锁死管理员账号 */
    private const ADMIN_LOGIN_GLOBAL_MAX_FAILED_ATTEMPTS = 5;

    /** 触发管理员账号级全局锁定所需的最少不同失败来源 IP 数 */
    private const ADMIN_LOGIN_GLOBAL_MIN_IPS = 3;

    private const ADMIN_LOGIN_FAILED_WINDOW_SECONDS = 1800;

    private const REDIS_ATOMIC_INCR_WITH_TTL_SCRIPT = <<<'LUA'
local current = redis.call('INCR', KEYS[1])
if current == 1 or redis.call('TTL', KEYS[1]) < 0 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
end
return current
LUA;

    private const REDIS_ATOMIC_SADD_WITH_TTL_SCRIPT = <<<'LUA'
redis.call('SADD', KEYS[1], ARGV[1])
if redis.call('TTL', KEYS[1]) < 0 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]))
end
return redis.call('SCARD', KEYS[1])
LUA;

    /** 密码重置后的 2FA 自助恢复冷却期（24 小时），阻断单因素「重置密码 → 自助关闭 2FA」链 */
    public const PASSWORD_RESET_COOLDOWN_PREFIX = '2fa:pwd_reset_cooldown:';

    /** 手机/邮箱首次绑定或换绑后的 2FA 自助恢复冷却期（24 小时），阻断「改绑联系方式 → 自助关闭 2FA」链 */
    public const CONTACT_CHANGE_COOLDOWN_PREFIX = '2fa:contact_change_cooldown:';

    public const PASSWORD_RESET_COOLDOWN_SECONDS = 86400;

    private const PASSWORD_TIMING_GUARD_HASH = '$2y$10$9i4SuhzLa07GghDFTutcTeB5w1sRFYJhPguXpXxeSElBVdggfyff2';

    private const CLIENT_LOGIN_COLUMNS = [
        'id',
        'email',
        'phone',
        'password',
        'nickname',
        'status',
        'login_email_alert',
        'login_notify',
        'login_location_alert',
        'password_change_alert',
        'phone_change_alert',
        'email_change_alert',
        'marketing_alert',
        'last_login_ip',
    ];

    public function __construct(
        private NotificationService $notificationService,
        private ReferralService $referralService,
        private OperationLogService $operationLogService,
        private AdminRoleBridgeService $adminRoleBridgeService,
        private LoginRiskControlService $loginRiskControlService,
        private LegacyPasswordVerifier $legacyPasswordVerifier,
        private TwoFactorAuthenticator $twoFactorAuthenticator,
        private LoginChallengeService $loginChallengeService,
        private ?EmailPolicyService $emailPolicyService = null,
    ) {}

    /**
     * 客户登录
     */
    public function clientLogin(string $account, #[\SensitiveParameter] string $password, string $ip, ?string $userAgent = null): array
    {
        $passwordDigest = null;
        ['user' => $user, 'login_at' => $loginAt, 'result' => $token] = $this->authenticateClientPassword(
            $account,
            $password,
            $ip,
            $userAgent,
            function (User $lockedUser) use (&$passwordDigest): ?string {
                // 两步验证：密码（含持锁复验）已全部通过，但不签发正式 token，
                // 只签发 5 分钟挑战，交给 verifyTwoFactorLogin 完成第二步。
                if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, (int) $lockedUser->id)) {
                    $passwordDigest = hash('sha256', (string) $lockedUser->password);

                    return null;
                }

                return $lockedUser->createToken('client-token')->plainTextToken;
            },
        );

        if ($token === null) {
            return $this->issueClientTwoFactorChallenge(
                (int) $user->id,
                'password',
                $ip,
                $userAgent,
                $passwordDigest,
                null,
                AccountIdentifier::normalizeAccount($account),
            );
        }

        return [
            'token' => $token,
            'user' => $this->clientUserPayload($user, $ip, $loginAt),
        ];
    }

    /**
     * 仅供外部对接令牌签发使用。凭据摘要与审批代次来自同一次持锁验密。
     *
     * @return array{user_id: int, api_version: int, credential: string}
     */
    public function clientIntegrationPasswordLogin(string $account, #[\SensitiveParameter] string $password, string $ip, ?string $userAgent = null): array
    {
        $login = $this->authenticateClientPassword($account, $password, $ip, $userAgent, static function (User $lockedUser): array {
            app(ApiAccessService::class)->assertApproved($lockedUser);

            return [
                'user_id' => (int) $lockedUser->id,
                'api_version' => (int) $lockedUser->api_access_version,
                'credential' => hash('sha256', (string) $lockedUser->password),
            ];
        });

        return $login['result'];
    }

    /**
     * @template T
     *
     * @param  callable(User): T  $onVerified
     * @return array{user: User, login_at: string, result: T}
     */
    private function authenticateClientPassword(string $account, #[\SensitiveParameter] string $password, string $ip, ?string $userAgent, callable $onVerified): array
    {
        $accountType = AccountIdentifier::detectType($account);
        if (! $accountType) {
            throw new BusinessException('请输入正确的邮箱或手机号', 42200, 422);
        }

        $normalizedAccount = AccountIdentifier::normalizeAccount($account);
        if ($accountType === 'email') {
            $this->emailPolicy()->assertNotBanned($normalizedAccount, $ip);
        }

        $user = $this->findClientByAccount($accountType, $normalizedAccount);

        $passwordValid = $user
            ? $this->verifyPassword($password, $user->password ?? '')
            : Hash::check($password, self::PASSWORD_TIMING_GUARD_HASH);

        if (! $user) {
            throw new BusinessException('账号或密码错误', 40100, 422);
        }

        if (! $passwordValid) {
            throw new BusinessException('账号或密码错误', 40100, 422);
        }

        // 防手机号登录绕过：验密通过后再校验关联邮箱是否被永久封禁，避免未认证枚举手机号黑名单状态。
        if (trim((string) ($user->email ?? '')) !== '') {
            $this->emailPolicy()->assertNotBanned((string) $user->email, $ip);
        }

        if ($user->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        $loginAt = now()->format('Y-m-d H:i:s');

        // 无锁校验用来快速拒绝错误凭据。持锁后重新验密，并在同一事务内签发站内令牌
        // 或取得外部令牌所需的版本快照，使改密、撤销审批与签发使用一致的状态。
        $result = DB::transaction(function () use ($user, $password, $onVerified) {
            $lockedUser = User::query()->lockForUpdate()->find((int) $user->id);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('账号或密码错误', 40100, 422);
            }

            $rehashAfterLock = false;
            if (! $this->verifyPassword($password, (string) ($lockedUser->password ?? ''), $rehashAfterLock)) {
                throw new BusinessException('账号或密码错误', 40100, 422);
            }

            if ((int) $lockedUser->status !== 1) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            if ($rehashAfterLock) {
                $lockedUser->forceFill(['password' => Hash::make($password)])->save();
            }

            return $onVerified($lockedUser);
        });

        // 仅在真正签发会话/凭据时落库 last_login 与派发登录提醒；
        // 返回 null（进入两步验证挑战阶段）时延迟到第二步完成后执行。
        if ($result !== null) {
            $this->finishClientLoginAfterResponse(
                userId: (int) $user->id,
                loginAt: $loginAt,
                ip: $ip,
                email: trim((string) $user->email),
                displayName: (string) $user->display_name,
                userAgent: $userAgent,
                loginNotifyEnabled: (bool) (($user->login_notify ?? null) ?? $user->login_email_alert),
                loginLocationAlertEnabled: (bool) ($user->login_location_alert ?? true),
                previousIp: trim((string) ($user->last_login_ip ?? '')),
            );
        }

        return ['user' => $user, 'login_at' => $loginAt, 'result' => $result];
    }

    /**
     * 客户验证码登录
     */
    public function clientLoginByCode(string $account, #[\SensitiveParameter] string $code, string $ip, ?string $userAgent = null, #[\SensitiveParameter] ?string $expectedPasswordHash = null): array
    {
        $accountType = AccountIdentifier::detectType($account);
        if (! $accountType) {
            throw new BusinessException('请输入正确的邮箱或手机号', 42200, 422);
        }

        $normalizedAccount = AccountIdentifier::normalizeAccount($account);
        if ($accountType === 'email') {
            $this->emailPolicy()->assertNotBanned($normalizedAccount, $ip);
        }

        $user = $this->findClientByAccount($accountType, $normalizedAccount);

        if ($user instanceof User && trim((string) ($user->email ?? '')) !== '') {
            $this->emailPolicy()->assertNotBanned((string) $user->email, $ip);
        }

        if (! $user) {
            throw new BusinessException('账号或验证码错误', 40100, 422);
        }

        if ($user->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        $loginAt = now();
        $passwordDigest = null;
        $token = DB::transaction(function () use ($user, $expectedPasswordHash, &$passwordDigest): ?string {
            $lockedUser = User::query()->lockForUpdate()->find((int) $user->id);

            if (! $lockedUser instanceof User || (int) $lockedUser->status !== 1) {
                throw new BusinessException('账号或验证码错误', 40100, 422);
            }

            // 验证码在控制器进入本方法前已被消费。将验证时的密码哈希绑定到
            // 持锁签发阶段，避免密码重置先提交后，旧验证码又在锁释放后签发新会话。
            if ($expectedPasswordHash !== null
                && ! hash_equals(
                    $expectedPasswordHash,
                    (string) ($lockedUser->password ?? '')
                )) {
                throw new BusinessException('验证码已失效，请重新获取', 40100, 422);
            }

            // 两步验证：验证码通道同样受 2FA 约束——拿到短信/邮箱验证码只证明
            // 「持有该账号的联系方式」，并不等价于本人；正式 token 仍要过第二因素。
            if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, (int) $lockedUser->id)) {
                $passwordDigest = hash('sha256', (string) $lockedUser->password);

                return null;
            }

            return $lockedUser->createToken('client-token')->plainTextToken;
        });

        if ($token === null) {
            return $this->issueClientTwoFactorChallenge(
                (int) $user->id,
                'code',
                $ip,
                $userAgent,
                $passwordDigest,
                null,
                $normalizedAccount,
            );
        }

        return $this->finalizeClientLogin($user, $ip, $userAgent, $token, $loginAt);
    }

    /**
     * Passkey（WebAuthn）断言通过后的客户登录。
     *
     * 与管理员侧同口径：断言本身就意味着「持有私钥 + 完成用户验证」，是强因子，
     * 不再叠加 TOTP——否则用户绑了通行密钥反而还得多掏一次验证码，等于把更安全
     * 的方式做成更麻烦的方式。已开 2FA 的账号仍可用密码 + 验证码登录。
     *
     * @return array<string, mixed>
     */
    public function clientLoginWithPasskey(int $userId, string $ip, ?string $userAgent = null): array
    {
        $user = User::query()->find($userId);

        if (! $user instanceof User) {
            throw new BusinessException('账号不存在', 40400, 404);
        }

        if (trim((string) ($user->email ?? '')) !== '') {
            $this->emailPolicy()->assertNotBanned((string) $user->email, $ip);
        }

        [$lockedUser, $token, $loginAt] = DB::transaction(function () use ($userId, $ip): array {
            $lockedUser = User::query()->lockForUpdate()->find($userId);

            if (! $lockedUser instanceof User || (int) $lockedUser->status !== 1 || $lockedUser->trashed()) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            if (trim((string) ($lockedUser->email ?? '')) !== '') {
                $this->emailPolicy()->assertNotBanned((string) $lockedUser->email, $ip);
            }

            $token = $lockedUser->createToken('client-token')->plainTextToken;

            return [$lockedUser, $token, now()];
        });

        return $this->finalizeClientLogin(
            user: $lockedUser,
            ip: $ip,
            userAgent: $userAgent,
            token: $token,
            loginAt: $loginAt,
        );
    }

    /**
     * 第三方登录通过后的签发。
     *
     * 与 clientLoginByCode 的尾部完全一致：都走 finishClientLoginAfterResponse
     * （登录通知、异地提醒、last_login 落库）并返回同一形状的载荷。
     * 抽出来是因为第三方登录已经完成了身份校验，不该再走密码或验证码路径。
     *
     * 第三方登录同样不豁免两步验证：聚合登录回调被伪造 / 第三方账号被盗
     * 时，2FA 是最后一道门。代登录（login-as）是唯一豁免通道，见
     * exchangeAdminLoginAsCode 的说明。
     *
     * 返回「已签发会话」或「两步验证挑战」两种载荷之一：
     * 调用方必须先判 `requires_2fa`，不能假定 `token` 一定可用。
     *
     * @param  array{provider: string, channel: string, profile: array<string, mixed>}|null  $pendingSocialBind
     * @return array<string, mixed>
     */
    public function issueClientSession(
        User $user,
        string $ip,
        ?string $userAgent = null,
        ?array $pendingSocialBind = null,
        #[\SensitiveParameter] ?string $expectedPasswordDigest = null,
    ): array {
        if (trim((string) ($user->email ?? '')) !== '') {
            $this->emailPolicy()->assertNotBanned((string) $user->email, $ip);
        }

        if ((int) $user->status !== 1 || $user->trashed()) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        $normalizedExpectedDigest = trim((string) ($expectedPasswordDigest ?? ''));
        $loginAt = now();
        $passwordDigest = null;
        $token = DB::transaction(function () use ($user, $ip, $pendingSocialBind, $normalizedExpectedDigest, &$passwordDigest): ?string {
            $lockedUser = User::query()->lockForUpdate()->find((int) $user->id);

            if (! $lockedUser instanceof User || (int) $lockedUser->status !== 1 || $lockedUser->trashed()) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            if ($normalizedExpectedDigest !== ''
                && ! hash_equals($normalizedExpectedDigest, hash('sha256', (string) $lockedUser->password))) {
                throw new BusinessException('登录验证已失效，请重新登录', 42200, 422);
            }

            if (trim((string) ($lockedUser->email ?? '')) !== '') {
                $this->emailPolicy()->assertNotBanned((string) $lockedUser->email, $ip);
            }

            if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, (int) $lockedUser->id)) {
                $passwordDigest = hash('sha256', (string) $lockedUser->password);

                return null;
            }

            if ($pendingSocialBind !== null) {
                app(SocialLoginService::class)->bind(
                    $lockedUser,
                    (string) $pendingSocialBind['provider'],
                    (string) $pendingSocialBind['channel'],
                    (array) $pendingSocialBind['profile'],
                );
            }

            return $lockedUser->createToken('client-token')->plainTextToken;
        });

        if ($token === null) {
            return $this->issueClientTwoFactorChallenge(
                (int) $user->id,
                'social',
                $ip,
                $userAgent,
                $passwordDigest,
                $pendingSocialBind,
            );
        }

        return $this->finalizeClientLogin($user, $ip, $userAgent, $token, $loginAt);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientUserPayload(User $user, string $ip, string $loginAt): array
    {
        return [
            'id' => $user->id,
            'email' => (string) ($user->email ?? ''),
            'phone' => (string) ($user->phone ?? ''),
            'nickname' => $user->nickname,
            'display_name' => (string) ($user->display_name ?? ''),
            'login_email_alert' => (int) $user->login_email_alert,
            'login_notify' => (int) (($user->login_notify ?? null) ?? $user->login_email_alert),
            'login_location_alert' => (int) ($user->login_location_alert ?? 1),
            'password_change_alert' => (int) ($user->password_change_alert ?? 1),
            'phone_change_alert' => (int) ($user->phone_change_alert ?? 1),
            'email_change_alert' => (int) ($user->email_change_alert ?? 1),
            'marketing_alert' => (int) ($user->marketing_alert ?? 0),
            'cash_balance' => (string) $user->balance,
            'credit_limit' => (string) $user->credit_limit,
            'referral_frozen_balance' => (string) $user->referral_frozen_amount,
            'referral_available_balance' => (string) $user->referral_available_amount,
            'referral_pending_withdrawal_balance' => (string) $user->referral_withdrawing_amount,
            'referral_withdrawn_balance' => (string) $user->referral_withdrawn_amount,
            'last_login_at' => $loginAt,
            'last_login_ip' => $ip,
        ];
    }

    /**
     * 签发正式客户端 token 并统一走登录后副作用。
     *
     * 密码 / 验证码 / 第三方 / 两步验证四条登录路径在「正式 token」
     * 这一步的收尾完全一致，收敛到这里避免四处复制登录通知逻辑。
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    private function issueClientSessionToken(User $user, string $ip, ?string $userAgent): array
    {
        return $this->finalizeClientLogin(
            user: $user,
            ip: $ip,
            userAgent: $userAgent,
            token: $user->createToken('client-token')->plainTextToken,
            loginAt: now(),
        );
    }

    /**
     * @return array{token: string, user: array<string, mixed>}
     */
    private function finalizeClientLogin(
        User $user,
        string $ip,
        ?string $userAgent,
        #[\SensitiveParameter] string $token,
        CarbonInterface $loginAt,
    ): array {
        $this->finishClientLoginAfterResponse(
            userId: (int) $user->id,
            loginAt: $loginAt->format('Y-m-d H:i:s'),
            ip: $ip,
            email: trim((string) $user->email),
            displayName: (string) $user->display_name,
            userAgent: $userAgent,
            loginNotifyEnabled: (bool) (($user->login_notify ?? null) ?? $user->login_email_alert),
            loginLocationAlertEnabled: (bool) ($user->login_location_alert ?? true),
            previousIp: trim((string) ($user->last_login_ip ?? '')),
        );

        return [
            'token' => $token,
            'user' => $this->clientUserPayload($user, $ip, $loginAt->format('Y-m-d H:i:s')),
        ];
    }

    /**
     * 已启用两步验证的客户端登录：不签发正式 token，只签发 5 分钟挑战。
     *
     * 响应与成功登录保持同构（token 字段留空），前端凭 requires_2fa 进入第二步；
     * user_id 只存在于挑战的缓存值里，接口不接受任何请求体传入的账号标识。
     *
     * @param  array{provider: string, channel: string, profile: array<string, mixed>}|null  $pendingSocialBind
     * @return array<string, mixed>
     */
    private function issueClientTwoFactorChallenge(
        int $userId,
        string $loginMethod,
        string $ip,
        ?string $userAgent,
        #[\SensitiveParameter] ?string $passwordDigest = null,
        ?array $pendingSocialBind = null,
        ?string $loginAccount = null,
    ): array {
        return $this->twoFactorChallengePayload(
            UserTwoFactor::TYPE_CLIENT,
            $userId,
            $loginMethod,
            $ip,
            $userAgent,
            $passwordDigest,
            $pendingSocialBind,
            $loginAccount,
        );
    }

    /**
     * @param  array{provider: string, channel: string, profile: array<string, mixed>}|null  $pendingSocialBind
     * @return array<string, mixed>
     */
    private function twoFactorChallengePayload(
        string $userType,
        int $userId,
        string $loginMethod,
        string $ip,
        ?string $userAgent,
        #[\SensitiveParameter] ?string $passwordDigest = null,
        ?array $pendingSocialBind = null,
        ?string $loginAccount = null,
    ): array {
        $normalizedLoginMethod = in_array($loginMethod, ['password', 'code', 'social', 'register'], true)
            ? $loginMethod
            : 'password';
        $challenge = $this->loginChallengeService->issue(
            $userType,
            $userId,
            $normalizedLoginMethod,
            $ip,
            $userAgent,
            $passwordDigest,
            $pendingSocialBind,
            $loginAccount,
        );

        $payload = [
            'requires_2fa' => true,
            'token' => '',
            'methods' => $challenge['methods'],
            'challenge_token' => $challenge['challenge_token'],
            'expires_at' => $challenge['expires_at'],
            'expires_in' => $challenge['expires_in'],
        ];

        if ($userType === UserTwoFactor::TYPE_CLIENT) {
            $payload['login_method'] = $normalizedLoginMethod;
            $payload['can_self_recover'] = $normalizedLoginMethod === 'password';
        }

        return $payload;
    }

    /**
     * 客户注册
     */
    public function clientRegister(#[\SensitiveParameter] array $data, string $ip): array
    {
        $accountType = AccountIdentifier::detectType((string) ($data['account'] ?? ''));
        if (! $accountType) {
            throw new BusinessException('请输入正确的邮箱或手机号', 42200, 422);
        }

        $account = AccountIdentifier::normalizeAccount((string) $data['account']);

        // 仅写入通过本次验证码核验的主联系方式，显式丢弃未核验的附带手机/邮箱，防止未验证联系方式被绑定入库
        if ($accountType === 'email') {
            $email = $account;
            $phone = null;
        } else {
            $phone = $account;
            $email = null;
        }

        $gmailLock = null;
        if ($email !== null && $email !== '') {
            $gmailLock = $this->emailPolicy()->assertNewEmailAllowed($email, $ip, null, acquireLock: true);
        }

        try {
            $this->ensureUniqueClientEmail($email);
            $this->ensureUniqueClientPhone($phone);

            $storablePhone = $phone !== null && $phone !== '' ? $phone : null;
            $social = app(SocialLoginService::class);
            $intent = isset($data['social_register_intent'])
                ? $social->consumeRegisterIntent((string) $data['social_register_intent'])
                : null;

            $user = DB::transaction(function () use ($data, $ip, $email, $storablePhone, $social, $intent) {
                $nickname = TextSanitizer::clean((string) ($data['nickname'] ?? ''));
                $normalizedNickname = $nickname !== '' ? $nickname : '';

                $user = User::create([
                    'email' => $email,
                    'password' => $data['password'],
                    'phone' => $storablePhone,
                    'nickname' => $normalizedNickname,
                    'login_email_alert' => $email !== null ? 1 : 0,
                    'last_login_at' => now(),
                    'last_login_ip' => $ip,
                ]);

                if ($intent !== null) {
                    $social->bind($user, $intent['provider'], $intent['channel'], $intent['profile']);
                }

                $this->referralService->ensureReferralCode($user);
                $this->referralService->bindReferrer($user, $data['referral_code'] ?? null, [
                    'ip' => $ip,
                ]);

                return $user->fresh() ?? $user;
            });
        } finally {
            $gmailLock?->release();
        }

        if ($user->referrer_user_id) {
            $this->operationLogService->write(
                userId: $user->id,
                userType: 'client',
                action: 'client.register.referral_bound',
                module: 'referral',
                targetId: $user->id,
                detail: [
                    'referrer_user_id' => $user->referrer_user_id,
                    'referral_code' => $data['referral_code'] ?? '',
                ],
                ipAddress: $ip,
            );
        }

        $token = $user->createToken('client-token')->plainTextToken;

        // 注册是引导用户开启两步验证的最佳时机（刚注册、安全意识最强），
        // 前端据此在注册成功页/安全设置里高亮 2FA 入口。只做提示，不强制。
        return [
            'token' => $token,
            'two_factor_recommended' => true,
            'user' => [
                'id' => $user->id,
                'email' => (string) ($user->email ?? ''),
                'phone' => (string) ($user->phone ?? ''),
                'nickname' => $user->nickname,
                'display_name' => (string) ($user->display_name ?? ''),
                'cash_balance' => '0.00',
                'credit_limit' => '0.00',
                'referral_frozen_balance' => '0.00',
                'referral_available_balance' => '0.00',
                'referral_pending_withdrawal_balance' => '0.00',
                'referral_withdrawn_balance' => '0.00',
                'last_login_at' => now()->format('Y-m-d H:i:s'),
                'last_login_ip' => $ip,
            ],
        ];
    }

    public function notifyClientLoginFailureOnce(string $account, string $ip, ?string $userAgent = null): void
    {
        $accountType = AccountIdentifier::detectType($account);
        if (! $accountType) {
            return;
        }

        $normalizedAccount = AccountIdentifier::normalizeAccount($account);
        $user = $this->resolveClientForFailureAlert($accountType, $normalizedAccount);
        if (! $user) {
            return;
        }

        $email = trim((string) $user->email);
        if ($email === '' || ! (bool) $user->login_email_alert) {
            return;
        }

        if (! $this->loginRiskControlService->acquireFailureAlertLock($normalizedAccount)) {
            return;
        }

        $this->dispatchClientLoginFailureAlert(
            userId: (int) $user->id,
            email: $email,
            displayName: (string) $user->display_name,
            account: $normalizedAccount,
            attemptAt: now()->format('Y-m-d H:i:s'),
            ip: $ip,
            userAgent: $userAgent,
        );
    }

    public function findClientByAccount(string $accountType, string $account): ?User
    {
        if ($accountType === 'email') {
            return User::query()
                ->withReadAggregates()
                ->select(self::CLIENT_LOGIN_COLUMNS)
                ->where('email', AccountIdentifier::normalizeEmail($account))
                ->first();
        }

        $phone = AccountIdentifier::normalizePhone($account);
        $matches = User::query()
            ->withReadAggregates()
            ->select(self::CLIENT_LOGIN_COLUMNS)
            ->where('phone', $phone)
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            throw new BusinessException('该手机号关联了多个账号，请联系客服处理', 42200, 422);
        }

        return $matches->first();
    }

    public function ensureUniqueClientEmail(?string $email, ?int $ignoreUserId = null): void
    {
        if ($email === null || $email === '') {
            return;
        }

        $query = User::query()->where('email', $email);
        if ($ignoreUserId !== null) {
            $query->where('id', '<>', $ignoreUserId);
        }

        if ($query->exists()) {
            throw new BusinessException('邮箱已被注册', 40900, 409);
        }
    }

    public function ensureUniqueClientPhone(?string $phone, ?int $ignoreUserId = null): void
    {
        if ($phone === null || $phone === '') {
            return;
        }

        $query = User::query()->where('phone', $phone);
        if ($ignoreUserId !== null) {
            $query->where('id', '<>', $ignoreUserId);
        }

        if ($query->exists()) {
            throw new BusinessException('手机号已被注册', 40900, 409);
        }
    }

    /**
     * 忘记密码流程重置客户密码，并吊销全部已签发 token。
     *
     * 原实现是裸的两条语句，各自 autocommit：UPDATE 提交后行锁即释放，delete 是独立
     * 语句，中间的窗口比 updateClientPassword 更宽。与登录侧的 lockForUpdate 配对后，
     * 「改密 + 吊销」成为一个不可分割的临界区，并发登录无法在吊销之后签出新 token。
     */
    public function resetClientPassword(User $user, #[\SensitiveParameter] string $password): void
    {
        if (trim((string) ($user->email ?? '')) !== '') {
            $this->emailPolicy()->assertNotBanned((string) $user->email);
        }

        DB::transaction(function () use ($user, $password): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);

            $lockedUser->update([
                'password' => $password,
            ]);
            $lockedUser->tokens()->delete();
            // 忘记密码重置属于高危账户恢复动作：同步物理撤销全部 Passkey，阻断旧设备免密重入
            if (DatabaseSchema::hasTable('webauthn_credentials')) {
                WebAuthnCredential::query()
                    ->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $lockedUser->id)
                    ->delete();
            }
            $this->persistTwoFactorRecoveryCooldown((int) $lockedUser->id);
            app(VerificationCodeService::class)->invalidateLoginCodes(
                (int) $lockedUser->id,
                (string) ($lockedUser->email ?? ''),
                (string) ($lockedUser->phone ?? ''),
            );
        });

        $this->markPasswordResetCooldown((int) $user->id, 'reset_password', persistToDb: false);
    }

    public static function passwordResetCooldownKey(int $userId): string
    {
        return self::PASSWORD_RESET_COOLDOWN_PREFIX.$userId;
    }

    public static function hasPasswordResetCooldown(int $userId): bool
    {
        return $userId > 0 && Cache::store('redis_volatile')->has(self::passwordResetCooldownKey($userId));
    }

    private function markPasswordResetCooldown(int $userId, string $channel, bool $persistToDb = true): void
    {
        if ($persistToDb) {
            $this->persistTwoFactorRecoveryCooldown($userId);
        }

        Cache::store('redis_volatile')->put(
            self::passwordResetCooldownKey($userId),
            [
                'channel' => $channel,
                'reset_at' => now()->format('Y-m-d H:i:s'),
            ],
            now()->addSeconds(self::PASSWORD_RESET_COOLDOWN_SECONDS),
        );
    }

    public static function contactChangeCooldownKey(int $userId): string
    {
        return self::CONTACT_CHANGE_COOLDOWN_PREFIX.$userId;
    }

    public static function hasContactChangeCooldown(int $userId): bool
    {
        return $userId > 0 && Cache::store('redis_volatile')->has(self::contactChangeCooldownKey($userId));
    }

    public function markContactChangeCooldown(int $userId, string $channel, bool $persistToDb = true): void
    {
        if ($persistToDb) {
            $this->persistTwoFactorRecoveryCooldown($userId);
        }

        Cache::store('redis_volatile')->put(
            self::contactChangeCooldownKey($userId),
            [
                'channel' => $channel,
                'changed_at' => now()->format('Y-m-d H:i:s'),
            ],
            now()->addSeconds(self::PASSWORD_RESET_COOLDOWN_SECONDS),
        );
    }

    /**
     * 检查持久化在数据库中的 2FA 自助恢复冷却期是否仍处于生效状态（防 Redis 驱逐/重启绕过）。
     */
    public static function hasPersistedRecoveryCooldown(int $userId): bool
    {
        if ($userId <= 0
            || ! DatabaseSchema::hasTable('user_two_factors')
            || ! DatabaseSchema::hasColumn('user_two_factors', 'recovery_blocked_until')) {
            return false;
        }

        $record = UserTwoFactor::query()
            ->forIdentity(UserTwoFactor::TYPE_CLIENT, $userId)
            ->first(['id', 'recovery_blocked_until']);

        return $record instanceof UserTwoFactor && $record->isRecoveryBlocked();
    }

    /**
     * 将 24 小时 2FA 自助恢复冷却截止时间持久化到 user_two_factors（持行锁取 max，避免 NULL 覆盖或缩短原冷却期）。
     */
    private function persistTwoFactorRecoveryCooldown(int $userId): void
    {
        if ($userId <= 0
            || ! DatabaseSchema::hasTable('user_two_factors')
            || ! DatabaseSchema::hasColumn('user_two_factors', 'recovery_blocked_until')) {
            return;
        }

        $blockedUntil = now()->addSeconds(self::PASSWORD_RESET_COOLDOWN_SECONDS);

        DB::transaction(function () use ($userId, $blockedUntil): void {
            $record = UserTwoFactor::query()
                ->forIdentity(UserTwoFactor::TYPE_CLIENT, $userId)
                ->lockForUpdate()
                ->first();

            if (! $record instanceof UserTwoFactor) {
                return;
            }

            $effectiveUntil = $record->recovery_blocked_until !== null && $record->recovery_blocked_until->greaterThan($blockedUntil)
                ? $record->recovery_blocked_until
                : $blockedUntil;

            $record->forceFill(['recovery_blocked_until' => $effectiveUntil])->save();
        });
    }

    /**
     * 判断客户是否持有可用的本地密码哈希（bcrypt / argon2），
     * 用于区分纯 OAuth 占位（!oauth_unusable:）与已设密码账号。
     */
    public function userHasUsablePassword(User $user): bool
    {
        return $this->isUsablePasswordHash((string) ($user->password ?? ''));
    }

    /**
     * 统一校验客户手机/邮箱的换绑与首次绑定强因子核验：
     * - 换绑（$oldValue !== ''）：核验原通道 old_code；若已开启 2FA，同时要求第二因子 Step-Up；
     * - 首次绑定（$oldValue === ''）：
     *   1. 已开启 2FA：有可用密码则校验密码 + 2FA Step-Up，否则校验第二因子 Step-Up；
     *   2. 未开启 2FA 且有可用密码：强制校验登录密码（接入 LoginRiskControlService 防爆破）；
     *   3. 纯 OAuth 无可用密码：若另一联系通道已绑则强制校验另一通道 old_code，否则要求先设密码。
     */
    public function verifyClientContactChange(
        User $user,
        string $channel,
        string $oldValue,
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?string $twoFactorCode,
        #[\SensitiveParameter] ?string $recoveryCode,
        #[\SensitiveParameter] ?string $oldCode,
        string $ip,
        ?TwoFactorService $twoFactorService = null,
    ): void {
        $userId = (int) $user->id;
        $trimmedOld = trim($oldValue);
        $normalizedOldCode = trim((string) ($oldCode ?? ''));
        $twoFactor = $twoFactorService
            ?? ($this->twoFactorAuthenticator instanceof TwoFactorService
                ? $this->twoFactorAuthenticator
                : app(TwoFactorService::class));
        $twoFactorEnabled = $this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, $userId);
        $codeService = app(VerificationCodeService::class);

        // 1. 换绑流程：保留原有 old_code 校验，开启 2FA 时叠加第二因子核验
        if ($trimmedOld !== '') {
            $verifiedOld = $channel === 'phone'
                ? $codeService->verifyPhoneCode($userId, $trimmedOld, $normalizedOldCode, 'verify_bound_phone')
                : $codeService->verifyEmailCode($userId, $trimmedOld, $normalizedOldCode, 'verify_bound_email');

            if (! $verifiedOld) {
                throw new BusinessException(
                    $channel === 'phone' ? '原手机验证码错误或已过期' : '原邮箱验证码错误或已过期',
                    42200,
                    422
                );
            }

            if ($twoFactorEnabled) {
                $twoFactor->verifySecondFactorStepUp(
                    UserTwoFactor::TYPE_CLIENT,
                    $userId,
                    $twoFactorCode,
                    $recoveryCode,
                    $ip,
                );
            }

            return;
        }

        // 2. 首次绑定流程：按账号安全因子分层校验
        $hasUsablePassword = $this->userHasUsablePassword($user);

        if ($twoFactorEnabled) {
            if ($hasUsablePassword) {
                $twoFactor->verifyStepUp(
                    UserTwoFactor::TYPE_CLIENT,
                    $userId,
                    (string) ($password ?? ''),
                    $twoFactorCode,
                    $recoveryCode,
                    $ip,
                );
            } else {
                $twoFactor->verifySecondFactorStepUp(
                    UserTwoFactor::TYPE_CLIENT,
                    $userId,
                    $twoFactorCode,
                    $recoveryCode,
                    $ip,
                );
            }

            return;
        }

        if ($hasUsablePassword) {
            $plainPassword = (string) ($password ?? '');
            if (trim($plainPassword) === '') {
                throw new BusinessException('首次绑定需验证登录密码', 42200, 422);
            }

            $lockAccount = AccountIdentifier::normalizeAccount((string) ($user->email ?: ($user->phone ?: 'user#'.$userId)));
            if ($this->loginRiskControlService->isLoginLocked(
                $lockAccount,
                $ip,
                false,
                LoginRiskControlService::SCOPE_CLIENT,
                captchaActive: false,
            )) {
                throw new BusinessException('尝试次数过多，请稍后再试', 42900, 429);
            }

            $storedPassword = (string) ($user->password ?? '');
            if (! $this->isUsablePasswordHash($storedPassword) || ! Hash::check($plainPassword, $storedPassword)) {
                $this->loginRiskControlService->recordFailedAttempt(
                    $lockAccount,
                    $ip,
                    LoginRiskControlService::SCOPE_CLIENT,
                );

                throw new BusinessException('登录密码错误', 42200, 422);
            }

            $this->loginRiskControlService->clearSuccessfulLogin(
                $lockAccount,
                $ip,
                LoginRiskControlService::SCOPE_CLIENT,
            );

            return;
        }

        // 纯 OAuth 且无可用密码：核验另一已绑通道的 old_code；若双通道均空则要求先设密码
        if ($channel === 'phone') {
            $boundEmail = trim((string) ($user->email ?? ''));
            if ($boundEmail !== '') {
                if ($normalizedOldCode === ''
                    || ! $codeService->verifyEmailCode($userId, $boundEmail, $normalizedOldCode, 'verify_bound_email')) {
                    throw new BusinessException('原邮箱验证码错误或已过期', 42200, 422);
                }

                return;
            }
        } else {
            $boundPhone = trim((string) ($user->phone ?? ''));
            if ($boundPhone !== '') {
                if ($normalizedOldCode === ''
                    || ! $codeService->verifyPhoneCode($userId, $boundPhone, $normalizedOldCode, 'verify_bound_phone')) {
                    throw new BusinessException('原手机验证码错误或已过期', 42200, 422);
                }

                return;
            }
        }

        throw new BusinessException('请先设置登录密码后再绑定手机号或邮箱', 42200, 422);
    }

    /**
     * 校验客户端 Passkey 敏感操作（注册挑战下发 / 删除凭证）的 Step-Up 身份核验。
     *
     * 支持以下任一强因子，避免无密码 / 纯 OAuth 用户新增或删除备用 Passkey 时死锁：
     * 1. 已有 Passkey 的 WebAuthn assertion（passkey_assertion）或一次性 Passkey Step-Up 证明（step_up_token）；
     * 2. 当前登录密码（开启 2FA 时叠加校验 TOTP / 恢复码）；
     * 3. 已绑定邮箱或手机验证码（开启 2FA 时叠加校验 TOTP / 恢复码）；
     * 4. 已开启 2FA 时的 TOTP 验证码或恢复码。
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyClientPasskeyStepUp(
        User $user,
        #[\SensitiveParameter] array $payload,
        string $ip,
        ?string $userAgent = null,
        ?TwoFactorService $twoFactorService = null,
        ?WebAuthnService $webAuthnService = null,
    ): void {
        $userId = (int) $user->id;
        $twoFactor = $twoFactorService
            ?? ($this->twoFactorAuthenticator instanceof TwoFactorService
                ? $this->twoFactorAuthenticator
                : app(TwoFactorService::class));
        $webAuthn = $webAuthnService ?? app(WebAuthnService::class);

        $assertion = is_array($payload['passkey_assertion'] ?? null) ? $payload['passkey_assertion'] : null;
        if ($assertion !== null && trim((string) ($assertion['challenge_token'] ?? '')) !== '') {
            $webAuthn->verifyStepUpAssertion(UserTwoFactor::TYPE_CLIENT, $userId, $assertion, $userAgent);

            return;
        }

        $stepUpToken = trim((string) ($payload['step_up_token'] ?? ''));
        if ($stepUpToken !== '') {
            $webAuthn->consumeStepUpProof(UserTwoFactor::TYPE_CLIENT, $userId, $stepUpToken, $userAgent);

            return;
        }

        $password = (string) ($payload['password'] ?? '');
        $code = isset($payload['code']) && trim((string) $payload['code']) !== ''
            ? trim((string) $payload['code'])
            : null;
        $recoveryCode = isset($payload['recovery_code']) && trim((string) $payload['recovery_code']) !== ''
            ? trim((string) $payload['recovery_code'])
            : null;

        if (trim($password) !== '') {
            $twoFactor->verifyStepUp(
                userType: UserTwoFactor::TYPE_CLIENT,
                userId: $userId,
                password: $password,
                code: $code,
                recoveryCode: $recoveryCode,
                ip: $ip,
                requireSecondFactorOnlyWhenEnabled: true,
            );

            return;
        }

        $twoFactorEnabled = $this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, $userId);
        $emailCode = trim((string) ($payload['email_code'] ?? ''));
        $phoneCode = trim((string) ($payload['phone_code'] ?? ''));

        if ($emailCode !== '') {
            $boundEmail = trim((string) ($user->email ?? ''));
            if ($boundEmail === '') {
                throw new BusinessException('当前账号未绑定邮箱，无法使用邮箱验证码核验', 42200, 422);
            }

            $codeService = app(VerificationCodeService::class);
            $verified = $codeService->verifyEmailCode($userId, $boundEmail, $emailCode, 'passkey_step_up');
            if (! $verified) {
                throw new BusinessException('邮箱验证码错误或已过期', 42200, 422);
            }

            if ($twoFactorEnabled) {
                $twoFactor->verifySecondFactorStepUp(UserTwoFactor::TYPE_CLIENT, $userId, $code, $recoveryCode, $ip);
            }

            return;
        }

        if ($phoneCode !== '') {
            $boundPhone = trim((string) ($user->phone ?? ''));
            if ($boundPhone === '') {
                throw new BusinessException('当前账号未绑定手机号，无法使用短信验证码核验', 42200, 422);
            }

            $codeService = app(VerificationCodeService::class);
            $verified = $codeService->verifyPhoneCode($userId, $boundPhone, $phoneCode, 'passkey_step_up');
            if (! $verified) {
                throw new BusinessException('短信验证码错误或已过期', 42200, 422);
            }

            if ($twoFactorEnabled) {
                $twoFactor->verifySecondFactorStepUp(UserTwoFactor::TYPE_CLIENT, $userId, $code, $recoveryCode, $ip);
            }

            return;
        }

        if ($code !== null || $recoveryCode !== null) {
            if (! $twoFactorEnabled) {
                throw new BusinessException('当前账号未开启两步验证，请使用登录密码、已绑定联系方式验证码或已有 Passkey 完成验证', 42200, 422);
            }

            $twoFactor->verifySecondFactorStepUp(UserTwoFactor::TYPE_CLIENT, $userId, $code, $recoveryCode, $ip);

            return;
        }

        throw new BusinessException('请先完成安全身份验证（登录密码、两步验证码、已绑定联系方式验证码或已有 Passkey）', 42200, 422);
    }

    public function updateClientProfile(User $user, array $data, array $context = []): User
    {
        $nickname = TextSanitizer::clean((string) ($data['nickname'] ?? ''));
        $normalizedNickname = $nickname !== '' ? $nickname : null;
        $qq = isset($data['qq']) ? TextSanitizer::clean((string) $data['qq']) : null;
        $normalizedQq = $qq !== '' ? $qq : null;
        // 请求未携带 qq 时不能写库：否则 update 会把已保存的 QQ 号清空。
        // 只有显式传值才更新该字段（传空串仍然表示清除）。
        $hasQq = array_key_exists('qq', $data);

        return DB::transaction(function () use ($user, $normalizedNickname, $normalizedQq, $hasQq, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);

            $update = ['nickname' => $normalizedNickname];
            if ($hasQq) {
                $update['qq'] = $normalizedQq;
            }
            $lockedUser->update($update);

            $detail = ['nickname' => $normalizedNickname ?? ''];
            if ($hasQq) {
                // QQ 属于个人信息，操作日志只记录脱敏后的号码，避免原文落库
                $detail['qq'] = $this->maskQq($normalizedQq);
            }

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'profile.nickname.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail($detail, $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            return $this->refreshClientUser($lockedUser);
        });
    }

    /** QQ 号脱敏：保留前 2 位与末 1 位，其余打码，仅用于日志展示 */
    private function maskQq(?string $qq): string
    {
        $value = trim((string) $qq);
        if ($value === '') {
            return '';
        }

        $length = mb_strlen($value);
        if ($length <= 3) {
            return mb_substr($value, 0, 1).str_repeat('*', max($length - 1, 0));
        }

        return mb_substr($value, 0, 2).str_repeat('*', $length - 3).mb_substr($value, -1);
    }

    public function updateClientAlipayAccount(User $user, array $data, array $context = []): User
    {
        $realName = TextSanitizer::clean((string) ($data['real_name'] ?? ''));
        $account = AccountIdentifier::normalizePhone((string) ($data['account'] ?? ''));

        return DB::transaction(function () use ($user, $realName, $account, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $lockedUser->update([
                'alipay_real_name' => $realName,
                'alipay_account' => $account,
            ]);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'profile.alipay.bind',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail([
                    'real_name' => $realName,
                    'account' => $account,
                ], $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            return $this->refreshClientUser($lockedUser);
        });
    }

    public function updateClientNotificationPreferences(User $user, array $data, array $context = []): User
    {
        $normalized = $this->normalizeNotificationPreferences($data);

        return DB::transaction(function () use ($user, $normalized, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $lockedUser->update($normalized);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'profile.notification.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail($normalized, $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            return $this->refreshClientUser($lockedUser);
        });
    }

    public function updateClientPhone(User $user, string $phone, array $context = []): User
    {
        $normalizedPhone = AccountIdentifier::normalizePhone($phone);

        $freshUser = DB::transaction(function () use ($user, $normalizedPhone, $context) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
            $this->ensureUniqueClientPhone($normalizedPhone, (int) $lockedUser->id);
            $oldPhone = trim((string) ($lockedUser->phone ?? ''));
            $notificationEmail = trim((string) ($lockedUser->email ?? ''));
            $displayName = (string) $lockedUser->display_name;
            $alertEnabled = (bool) ($lockedUser->phone_change_alert ?? true);

            $lockedUser->update([
                'phone' => $normalizedPhone,
            ]);
            $this->persistTwoFactorRecoveryCooldown((int) $lockedUser->id);

            $this->operationLogService->write(
                userId: (int) $lockedUser->id,
                userType: 'client',
                action: 'security.phone.update',
                module: 'auth',
                targetId: (int) $lockedUser->id,
                detail: $this->buildClientAuthLogDetail([
                    'phone' => $normalizedPhone,
                ], $context),
                ipAddress: $this->resolveContextIpAddress($context),
            );

            $freshUser = $this->refreshClientUser($lockedUser);

            if ($alertEnabled && $notificationEmail !== '') {
                $this->dispatchPhoneChangedAlert(
                    email: $notificationEmail,
                    displayName: $displayName,
                    oldPhone: $oldPhone,
                    newPhone: $normalizedPhone,
                    changedAt: now()->format('Y-m-d H:i:s'),
                    ip: (string) ($context['ip_address'] ?? ''),
                    userAgent: $context['user_agent'] ?? null,
                );
            }

            return $freshUser;
        });

        $this->markContactChangeCooldown((int) $freshUser->id, 'phone', persistToDb: false);

        return $freshUser;
    }

    public function updateClientEmail(User $user, string $email, array $context = []): User
    {
        $normalizedEmail = AccountIdentifier::normalizeEmail($email);
        $gmailLock = $this->emailPolicy()->assertNewEmailAllowed(
            $normalizedEmail,
            $this->resolveContextIpAddress($context),
            (int) $user->id,
            acquireLock: true
        );

        try {
            $freshUser = DB::transaction(function () use ($user, $normalizedEmail, $context) {
                $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
                $this->ensureUniqueClientEmail($normalizedEmail, (int) $lockedUser->id);
                $oldEmail = trim((string) ($lockedUser->email ?? ''));
                $displayName = (string) $lockedUser->display_name;
                $emailChangeAlertEnabled = (bool) ($lockedUser->email_change_alert ?? true);
                $loginNotifyEnabled = (bool) (($lockedUser->login_notify ?? null) ?? $lockedUser->login_email_alert);

                $lockedUser->update([
                    'email' => $normalizedEmail,
                    'login_email_alert' => $loginNotifyEnabled && $normalizedEmail !== '' ? 1 : 0,
                ]);
                $this->persistTwoFactorRecoveryCooldown((int) $lockedUser->id);

                $this->operationLogService->write(
                    userId: (int) $lockedUser->id,
                    userType: 'client',
                    action: 'security.email.update',
                    module: 'auth',
                    targetId: (int) $lockedUser->id,
                    detail: $this->buildClientAuthLogDetail([
                        'email' => $normalizedEmail,
                    ], $context),
                    ipAddress: $this->resolveContextIpAddress($context),
                );

                $freshUser = $this->refreshClientUser($lockedUser);

                if ($emailChangeAlertEnabled) {
                    $this->dispatchEmailChangedAlert(
                        oldEmail: $oldEmail,
                        newEmail: $normalizedEmail,
                        displayName: $displayName,
                        changedAt: now()->format('Y-m-d H:i:s'),
                        ip: (string) ($context['ip_address'] ?? ''),
                        userAgent: $context['user_agent'] ?? null,
                    );
                }

                return $freshUser;
            });
        } finally {
            $gmailLock?->release();
        }

        $this->markContactChangeCooldown((int) $freshUser->id, 'email', persistToDb: false);

        return $freshUser;
    }

    public function updateClientPassword(
        User $user,
        #[\SensitiveParameter] string $oldPassword,
        #[\SensitiveParameter] string $newPassword,
        array $context = [],
        bool $revokePasskeys = false,
    ): void {
        $ip = $this->resolveContextIpAddress($context) ?? '';
        $lockAccount = AccountIdentifier::normalizeAccount((string) ($user->email ?: ($user->phone ?: 'user#'.$user->id)));
        $shouldRevokePasskeys = $revokePasskeys || (bool) ($context['revoke_passkeys'] ?? false);

        if ($this->loginRiskControlService->isLoginLocked(
            $lockAccount,
            $ip,
            false,
            LoginRiskControlService::SCOPE_CLIENT,
            captchaActive: false
        )) {
            throw new BusinessException('尝试次数过多，请稍后再试', 42900, 429);
        }

        try {
            DB::transaction(function () use ($user, $oldPassword, $newPassword, $context, $shouldRevokePasskeys): void {
                $lockedUser = User::query()->lockForUpdate()->findOrFail((int) $user->id);
                $notificationEmail = trim((string) ($lockedUser->email ?? ''));
                $displayName = (string) $lockedUser->display_name;
                $alertEnabled = (bool) ($lockedUser->password_change_alert ?? true);

                // 非 bcrypt 格式（旧站迁移密码等）一律视为无效，绝不交给 Hash::check，避免 500。
                if (! $this->isBcryptHash((string) $lockedUser->password)) {
                    throw new BusinessException('原密码错误', 42200, 422);
                }

                if (! Hash::check($oldPassword, (string) $lockedUser->password)) {
                    throw new BusinessException('原密码错误', 42200, 422);
                }

                $lockedUser->update([
                    'password' => $newPassword,
                ]);

                $lockedUser->tokens()->delete();

                // 自助改密默认保留硬件 Passkey，仅在用户显式勾选 revoke_passkeys 时一并物理撤销
                $revokedPasskeysCount = 0;
                if ($shouldRevokePasskeys && DatabaseSchema::hasTable('webauthn_credentials')) {
                    $revokedPasskeysCount = (int) WebAuthnCredential::query()
                        ->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $lockedUser->id)
                        ->delete();
                }

                app(VerificationCodeService::class)->invalidateLoginCodes(
                    (int) $lockedUser->id,
                    (string) ($lockedUser->email ?? ''),
                    (string) ($lockedUser->phone ?? ''),
                );

                $this->operationLogService->write(
                    userId: (int) $lockedUser->id,
                    userType: 'client',
                    action: 'security.password.update',
                    module: 'auth',
                    targetId: (int) $lockedUser->id,
                    detail: $this->buildClientAuthLogDetail([
                        'logout_all_tokens' => true,
                        'passkeys_revoked' => $revokedPasskeysCount,
                    ], $context),
                    ipAddress: $this->resolveContextIpAddress($context),
                );

                if ($alertEnabled && $notificationEmail !== '') {
                    $this->dispatchPasswordChangedAlert(
                        email: $notificationEmail,
                        displayName: $displayName,
                        changedAt: now()->format('Y-m-d H:i:s'),
                        ip: (string) ($context['ip_address'] ?? ''),
                        userAgent: $context['user_agent'] ?? null,
                    );
                }
            });
        } catch (BusinessException $exception) {
            if ($exception->getMessage() === '原密码错误') {
                $this->loginRiskControlService->recordFailedAttempt(
                    $lockAccount,
                    $ip,
                    LoginRiskControlService::SCOPE_CLIENT
                );
            }

            throw $exception;
        }

        $this->loginRiskControlService->clearSuccessfulLogin(
            $lockAccount,
            $ip,
            LoginRiskControlService::SCOPE_CLIENT
        );
    }

    /**
     * 管理员登录
     */
    public function adminLogin(string $username, #[\SensitiveParameter] string $password, string $ip, ?string $userAgent = null): array
    {
        if (! AdminUser::query()->exists()) {
            throw new BusinessException('后台管理员未初始化，请先执行数据初始化', 42200, 422);
        }

        $normalizedUsername = mb_strtolower(trim($username));
        $this->ensureAdminLoginNotLocked($normalizedUsername, $ip);

        $admin = AdminUser::query()
            ->with('role')
            ->where('username', $username)
            ->first();

        // 防止时序攻击：即使用户不存在或非 bcrypt 哈希也执行 Hash::check
        $passwordValid = ($admin !== null && $this->isBcryptHash((string) $admin->password))
            ? Hash::check($password, (string) $admin->password)
            : Hash::check($password, self::PASSWORD_TIMING_GUARD_HASH);

        if ($admin === null || ! $passwordValid) {
            $this->recordAdminLoginFailure($normalizedUsername, $ip);

            throw new BusinessException('用户名或密码错误', 40100, 401);
        }

        if ($admin->status !== 1) {
            throw new BusinessException('账号已被禁用', 40300, 403);
        }

        if (! EnforceAdminIpAllowlist::isAllowedAdminUsername((string) $admin->username)) {
            throw new BusinessException('当前管理员账号无权登录管理后台', 40300, 403);
        }

        // 与 resetPassword / updateOwnPassword 保持同一行锁序列：持锁后复验密码与启用态再签发令牌，
        // 避免并发改密/停用吊销令牌后，登录事务仍落出旧凭据的新会话。
        try {
            [$lockedAdmin, $token, $passwordDigest] = DB::transaction(function () use ($admin, $password, $ip): array {
                $lockedAdmin = AdminUser::query()
                    ->with('role')
                    ->lockForUpdate()
                    ->find((int) $admin->id);

                if (! $lockedAdmin instanceof AdminUser
                    || ! $this->isBcryptHash((string) $lockedAdmin->password)
                    || ! Hash::check($password, (string) $lockedAdmin->password)) {
                    throw new BusinessException('用户名或密码错误', 40100, 401);
                }

                if ((int) $lockedAdmin->status !== 1) {
                    throw new BusinessException('账号已被禁用', 40300, 403);
                }

                if (! EnforceAdminIpAllowlist::isAllowedAdminUsername((string) $lockedAdmin->username)) {
                    throw new BusinessException('当前管理员账号无权登录管理后台', 40300, 403);
                }

                // 两步验证：密码已通过，但管理端是权限最高的入口，正式 token 必须等第二因素。
                // 挑战阶段不写 last_login、不写 admin.login 日志——那都是「真正登进来」的语义，
                // 第二步失败时不能留下「登录成功」的痕迹。
                if ($this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_ADMIN, (int) $lockedAdmin->id)) {
                    return [$lockedAdmin, null, hash('sha256', (string) $lockedAdmin->password)];
                }

                $lockedAdmin->update([
                    'last_login_at' => now(),
                    'last_login_ip' => $ip,
                ]);
                $this->adminRoleBridgeService->syncPrimaryRole($lockedAdmin);
                $lockedAdmin->unsetRelation('roles');

                $token = $lockedAdmin->createToken('admin-token')->plainTextToken;

                return [$lockedAdmin, $token, null];
            });
        } catch (BusinessException $exception) {
            if ($exception->getErrorCode() === 40100) {
                $this->recordAdminLoginFailure($normalizedUsername, $ip);
            }

            throw $exception;
        }

        if ($token === null) {
            return $this->twoFactorChallengePayload(
                UserTwoFactor::TYPE_ADMIN,
                (int) $lockedAdmin->id,
                'password',
                $ip,
                $userAgent,
                $passwordDigest,
                null,
                $normalizedUsername,
            );
        }

        $this->clearAdminLoginFailures($normalizedUsername, $ip);

        return $this->recordAdminLoginAndFormat($lockedAdmin, $token, $ip, 'password');
    }

    /**
     * Passkey 登录的会话收尾（管理端）。
     *
     * 断言已在 WebAuthnService 校验通过（设备私钥签名 + 用户验证），这里在行锁内
     * 复验管理员启用状态并执行与密码登录完全相同的收尾：last_login、角色同步、
     * 登录日志、签发 token。不叠加 TOTP 第二步——Passkey 本身是强因子。
     */
    public function adminLoginWithPasskey(int $adminId, string $ip): array
    {
        [$lockedAdmin, $token] = DB::transaction(function () use ($adminId, $ip): array {
            $lockedAdmin = AdminUser::query()
                ->with('role')
                ->lockForUpdate()
                ->find($adminId);

            if (! $lockedAdmin instanceof AdminUser) {
                throw new BusinessException('账号不存在', 40400, 404);
            }

            if ((int) $lockedAdmin->status !== 1) {
                throw new BusinessException('账号已被禁用', 40300, 403);
            }

            if (! EnforceAdminIpAllowlist::isAllowedAdminUsername((string) $lockedAdmin->username)) {
                throw new BusinessException('当前管理员账号无权登录管理后台', 40300, 403);
            }

            $lockedAdmin->update([
                'last_login_at' => now(),
                'last_login_ip' => $ip,
            ]);
            $this->adminRoleBridgeService->syncPrimaryRole($lockedAdmin);
            $lockedAdmin->unsetRelation('roles');

            $token = $lockedAdmin->createToken('admin-token')->plainTextToken;

            return [$lockedAdmin, $token];
        });

        return $this->recordAdminLoginAndFormat($lockedAdmin, $token, $ip, 'passkey');
    }

    /**
     * 管理员登录审计落库与响应组装。
     *
     * @return array{token: string, admin: array<string, mixed>}
     */
    private function recordAdminLoginAndFormat(AdminUser $lockedAdmin, #[\SensitiveParameter] string $token, string $ip, string $loginMethod = 'password'): array
    {
        $this->operationLogService->write(
            userId: (int) $lockedAdmin->id,
            userType: 'admin',
            action: 'admin.login',
            module: 'auth',
            targetId: (int) $lockedAdmin->id,
            detail: [
                'admin_username' => (string) $lockedAdmin->username,
                'admin_nickname' => (string) ($lockedAdmin->nickname ?? ''),
                'role_name' => $lockedAdmin->resolvedRoleLabel(),
                'login_method' => $loginMethod,
            ],
            ipAddress: $ip,
        );

        return [
            'token' => $token,
            'admin' => [
                'id' => $lockedAdmin->id,
                'username' => $lockedAdmin->username,
                'nickname' => $lockedAdmin->nickname,
                'email' => (string) ($lockedAdmin->email ?? ''),
                'role' => $lockedAdmin->resolvedRoleLabel(),
                'permissions' => $lockedAdmin->resolvedPermissions(),
            ],
        ];
    }

    /**
     * 两步验证登录的第二步：校验挑战与验证码，通过后签发正式会话。
     *
     * 使用挑战级互斥锁串行化校验与作废，防止并发请求重放同一 challenge_token；
     * 验码失败保留挑战供重试，验码成功后才作废挑战。
     */
    public function verifyTwoFactorLogin(
        string $userType,
        #[\SensitiveParameter] string $challengeToken,
        #[\SensitiveParameter] ?string $code,
        #[\SensitiveParameter] ?string $recoveryCode,
        string $ip,
        ?string $userAgent = null,
    ): array {
        if (! in_array($userType, [UserTwoFactor::TYPE_CLIENT, UserTwoFactor::TYPE_ADMIN], true)) {
            throw new BusinessException('验证请求无效', 42200, 422);
        }

        return $this->loginChallengeService->withChallengeLock($challengeToken, function () use (
            $userType,
            $challengeToken,
            $code,
            $recoveryCode,
            $ip,
            $userAgent
        ): array {
            $challenge = $this->loginChallengeService->resolve($challengeToken, $userType, $userAgent);
            if ($challenge === null) {
                throw new BusinessException('验证会话已过期，请重新登录', 41000, 410);
            }

            $userId = (int) $challenge['user_id'];
            $issuedPasswordDigest = trim((string) ($challenge['password_digest'] ?? ''));

            // 若在 2FA 挑战签发后账号发生了改密/重置密码，立即作废在途挑战，阻断旧凭据继续换取正式会话
            if ($issuedPasswordDigest !== '') {
                $currentPassword = $userType === UserTwoFactor::TYPE_ADMIN
                    ? AdminUser::query()->whereKey($userId)->value('password')
                    : User::query()->whereKey($userId)->value('password');

                if (! is_string($currentPassword)
                    || ! hash_equals($issuedPasswordDigest, hash('sha256', $currentPassword))) {
                    $this->loginChallengeService->forget($challengeToken);

                    throw new BusinessException('登录验证已失效，请重新登录', 42200, 422);
                }
            }

            if (! $this->twoFactorAuthenticator->verifyForLogin($userType, $userId, $code, $recoveryCode, $ip)) {
                throw new BusinessException('验证码错误或已过期', 42200, 422);
            }

            if ($userType === UserTwoFactor::TYPE_ADMIN) {
                [$lockedAdmin, $token] = DB::transaction(function () use ($userId, $ip, $issuedPasswordDigest, $challengeToken): array {
                    $lockedAdmin = AdminUser::query()
                        ->with('role')
                        ->lockForUpdate()
                        ->find($userId);

                    if (! $lockedAdmin instanceof AdminUser) {
                        throw new BusinessException('账号不存在', 40400, 404);
                    }

                    if ((int) $lockedAdmin->status !== 1) {
                        throw new BusinessException('账号已被禁用', 40300, 403);
                    }

                    if (! EnforceAdminIpAllowlist::isAllowedAdminUsername((string) $lockedAdmin->username)) {
                        $this->loginChallengeService->forget($challengeToken);

                        throw new BusinessException('当前管理员账号无权登录管理后台', 40300, 403);
                    }

                    if ($issuedPasswordDigest !== ''
                        && ! hash_equals($issuedPasswordDigest, hash('sha256', (string) $lockedAdmin->password))) {
                        $this->loginChallengeService->forget($challengeToken);

                        throw new BusinessException('登录验证已失效，请重新登录', 42200, 422);
                    }

                    if (! $this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_ADMIN, $userId)) {
                        throw new BusinessException('该账号已关闭两步验证，请重新登录', 42200, 422);
                    }

                    $lockedAdmin->update([
                        'last_login_at' => now(),
                        'last_login_ip' => $ip,
                    ]);
                    $this->adminRoleBridgeService->syncPrimaryRole($lockedAdmin);
                    $lockedAdmin->unsetRelation('roles');

                    return [$lockedAdmin, $lockedAdmin->createToken('admin-token')->plainTextToken];
                });

                $this->loginChallengeService->forget($challengeToken);
                $adminAccount = trim((string) ($challenge['login_account'] ?? ''));
                if ($adminAccount === '') {
                    $adminAccount = mb_strtolower(trim((string) $lockedAdmin->username));
                }
                $this->clearAdminLoginFailures($adminAccount, $ip);

                $challengeIp = trim((string) ($challenge['ip'] ?? ''));
                if ($challengeIp !== '' && $challengeIp !== trim($ip)) {
                    $this->loginRiskControlService->clearSuccessfulLogin(
                        $adminAccount,
                        $challengeIp,
                        LoginRiskControlService::SCOPE_ADMIN,
                    );
                }

                return $this->recordAdminLoginAndFormat($lockedAdmin, $token, $ip, '2fa');
            }

            // 客户端签发同样要与「改密即吊销 / 邮箱封禁 / 停用」串行：持锁复验可用性与邮箱黑名单后再 createToken，
            // 否则两步验证的第二步会绕过 clientLogin 里的行锁与风控窗口。
            $pendingSocialBind = is_array($challenge['pending_social_bind'] ?? null)
                ? $challenge['pending_social_bind']
                : null;
            $fallbackAccount = '';

            $result = DB::transaction(function () use ($userId, $ip, $userAgent, $issuedPasswordDigest, $challengeToken, $pendingSocialBind, &$fallbackAccount): array {
                $lockedUser = User::query()->lockForUpdate()->find($userId);

                if (! $lockedUser instanceof User) {
                    throw new BusinessException('账号不存在', 40400, 404);
                }

                if ((int) $lockedUser->status !== 1 || $lockedUser->trashed()) {
                    throw new BusinessException('账号已被禁用', 40300, 403);
                }

                if ($issuedPasswordDigest !== ''
                    && ! hash_equals($issuedPasswordDigest, hash('sha256', (string) $lockedUser->password))) {
                    $this->loginChallengeService->forget($challengeToken);

                    throw new BusinessException('登录验证已失效，请重新登录', 42200, 422);
                }

                if (trim((string) ($lockedUser->email ?? '')) !== '') {
                    $this->emailPolicy()->assertNotBanned((string) $lockedUser->email, $ip);
                }

                if (! $this->twoFactorAuthenticator->enabledFor(UserTwoFactor::TYPE_CLIENT, $userId)) {
                    // 验证期间 2FA 被关闭（另一会话完成了解绑）：不再补发正式 token
                    throw new BusinessException('该账号已关闭两步验证，请重新登录', 42200, 422);
                }

                if ($pendingSocialBind !== null) {
                    app(SocialLoginService::class)->bind(
                        $lockedUser,
                        (string) $pendingSocialBind['provider'],
                        (string) $pendingSocialBind['channel'],
                        (array) $pendingSocialBind['profile'],
                    );
                }

                $fallbackAccount = (string) ($lockedUser->email ?: ($lockedUser->phone ?: ''));

                return $this->issueClientSessionToken($lockedUser, $ip, $userAgent);
            });

            $this->loginChallengeService->forget($challengeToken);

            // 仅在第二步真正签发会话后清理第一步登录风控桶，防止攻击者用已知口令账号反复触发第一步清零 IP 维度风控。
            $loginMethod = (string) $challenge['login_method'];
            $riskScope = match ($loginMethod) {
                'code' => LoginRiskControlService::SCOPE_CLIENT_CODE,
                'password' => LoginRiskControlService::SCOPE_CLIENT,
                default => null,
            };
            if ($riskScope !== null) {
                $riskAccount = trim((string) ($challenge['login_account'] ?? ''));
                if ($riskAccount === '' && $fallbackAccount !== '') {
                    $riskAccount = AccountIdentifier::normalizeAccount($fallbackAccount);
                }
                $this->loginRiskControlService->clearSuccessfulLogin($riskAccount, $ip, $riskScope);

                $challengeIp = trim((string) ($challenge['ip'] ?? ''));
                if ($challengeIp !== '' && $challengeIp !== trim($ip)) {
                    $this->loginRiskControlService->clearSuccessfulLogin($riskAccount, $challengeIp, $riskScope);
                }
            }

            return $result;
        });
    }

    public function issueAdminLoginAsCode(User $user, array $context = []): array
    {
        $this->ensureClientAvailable($user);

        $code = Str::random(64);
        $targetUrl = $this->resolveAdminLoginAsTargetUrl();
        $cacheKey = $this->buildAdminLoginAsCacheKey($code);
        $adminId = (int) ($context['admin_id'] ?? 0);
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));
        $userAgentHash = $this->hashLoginAsUserAgent((string) ($context['user_agent'] ?? ''));

        Cache::store('redis_volatile')->put($cacheKey, [
            'user_id' => (int) $user->id,
            'admin_id' => $adminId > 0 ? $adminId : null,
            'target_password_hash' => hash('sha256', (string) ($user->password ?? '')),
            'issued_ip' => $ipAddress !== '' ? $ipAddress : null,
            'issued_user_agent_hash' => $userAgentHash !== '' ? $userAgentHash : null,
            'issued_at' => now()->format('Y-m-d H:i:s'),
        ], now()->addSeconds(self::ADMIN_LOGIN_AS_CODE_TTL_SECONDS));

        $this->operationLogService->write(
            userId: $adminId > 0 ? $adminId : null,
            userType: 'admin',
            action: 'admin.user.login_as.issue',
            module: 'auth',
            targetId: (int) $user->id,
            detail: [
                'client_user_id' => (int) $user->id,
                'expires_in_seconds' => self::ADMIN_LOGIN_AS_CODE_TTL_SECONDS,
            ],
            ipAddress: $ipAddress !== '' ? $ipAddress : null,
        );

        return [
            'login_code' => $code,
            'expires_in' => self::ADMIN_LOGIN_AS_CODE_TTL_SECONDS,
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'nickname' => (string) $user->nickname,
            ],
            'target_url' => $targetUrl,
        ];
    }

    private function resolveAdminLoginAsTargetUrl(): string
    {
        $consoleUrl = $this->normalizeConfiguredUrl((string) config('app.client_console_url', ''));
        if ($consoleUrl === '') {
            throw new BusinessException('CLIENT_CONSOLE_URL 未配置，无法生成客户端代登录链接', 50000, 500);
        }

        $configuredAdminUrl = trim((string) config('app.admin_url', ''));
        $adminUrl = $this->normalizeConfiguredUrl($configuredAdminUrl);
        if ($configuredAdminUrl !== '' && $adminUrl === '') {
            throw new BusinessException('ADMIN_URL 配置无效，无法生成客户端代登录链接', 50000, 500);
        }

        if ($adminUrl !== '' && $this->sameUrlOrigin($consoleUrl, $adminUrl)) {
            throw new BusinessException('CLIENT_CONSOLE_URL 不能与 ADMIN_URL 指向同一个地址，无法生成客户端代登录链接', 50000, 500);
        }

        // $consoleUrl 已去掉结尾斜杠，base path（单域名部署时为 /console）会保留，
        // 这里追加后得到形如 https://example.com/console/client/login-as 的地址。
        return $consoleUrl.'/client/login-as';
    }

    /**
     * 规范化对外暴露的应用地址。
     *
     * 允许带路径：多域名部署写 https://console.example.com，
     * 单域名子路径部署写 https://example.com/console，两种都要能解析。
     * 早前这里把「带路径」一律判为非法，于是单域名部署下
     * CLIENT_CONSOLE_URL 被当成未配置，代登录链路直接报 500。
     *
     * 只拒绝真正无法定位应用的情形：非 http(s)、缺 host、带 user/pass/query/fragment。
     */
    private function normalizeConfiguredUrl(string $url): string
    {
        $normalized = trim($url);
        if ($normalized === '') {
            return '';
        }

        $parts = parse_url($normalized);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return '';
        }

        // 端口必须保留：本地开发与内网非标准端口部署（https://example.com:8443/console）
        // 丢掉端口会把代登录链接指到默认端口，登录页打不开。
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme.'://'.strtolower((string) $parts['host']).$port.$path;
    }

    /**
     * 判断两个地址是否指向同一个应用。
     *
     * 同源不代表同一个应用：单域名部署下控制台（/console）与管理端（/admin）
     * 本来就同源，靠 base path 区分，postMessage 的 event.origin 因此完全相同，
     * 前端靠 document.referrer 与事件来源窗口做二次校验。
     * 所以这里比 origin + base path，而不是只比 origin。
     */
    private function sameUrlOrigin(string $left, string $right): bool
    {
        $leftOrigin = $this->urlOrigin($left);
        $rightOrigin = $this->urlOrigin($right);

        if ($leftOrigin === '' || $leftOrigin !== $rightOrigin) {
            return false;
        }

        return $this->urlBasePath($left) === $this->urlBasePath($right);
    }

    private function urlBasePath(string $url): string
    {
        $path = rtrim((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/');

        return $path;
    }

    private function urlOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === '' || $host === '') {
            return '';
        }

        $port = (int) ($parts['port'] ?? 0);
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = 0;
        }

        return $scheme.'://'.$host.($port > 0 ? ':'.$port : '');
    }

    public function exchangeAdminLoginAsCode(#[\SensitiveParameter] string $code, string $ip, ?string $userAgent = null): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new BusinessException('代登录凭证不能为空', 42200, 422);
        }

        $cache = Cache::store('redis_volatile');
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new BusinessException('代登录缓存不支持原子兑换，请联系管理员', 50000, 500);
        }
        $cacheKey = $this->buildAdminLoginAsCacheKey($code);
        // 所有兑换使用同一凭证锁，只在 UA 匹配后消费；错误浏览器不能使合法凭证失效。
        $payload = $store->lock($cacheKey.':exchange', 10)->block(3, function () use ($cache, $cacheKey, $ip, $userAgent): array {
            $payload = $cache->get($cacheKey);
            if (! is_array($payload)) {
                throw new BusinessException('代登录凭证已失效，请重新发起', 41000, 410);
            }

            $issuedUserAgentHash = trim((string) ($payload['issued_user_agent_hash'] ?? ''));
            $currentUserAgentHash = $this->hashLoginAsUserAgent((string) ($userAgent ?? ''));
            if ($issuedUserAgentHash !== ''
                && ($currentUserAgentHash === '' || ! hash_equals($issuedUserAgentHash, $currentUserAgentHash))) {
                throw new BusinessException('代登录环境校验失败，请在原浏览器窗口重新发起', 40300, 403);
            }

            $issuedIp = trim((string) ($payload['issued_ip'] ?? ''));
            $currentIp = trim($ip);
            if ($issuedIp !== '' && $currentIp !== '' && ! hash_equals($issuedIp, $currentIp)) {
                throw new BusinessException('代登录 IP 环境校验失败，请在原网络环境重新发起', 40300, 403);
            }

            $cache->forget($cacheKey);

            return $payload;
        });

        $adminId = (int) ($payload['admin_id'] ?? 0);
        if ($adminId > 0) {
            $admin = AdminUser::query()
                ->withResolvedPermissionRelations()
                ->find($adminId);

            if (! $admin instanceof AdminUser
                || (int) $admin->status !== 1
                || ! $admin->hasPermission(AdminPermissions::USER_LOGIN_AS)) {
                throw new BusinessException('签发该代登录凭证的管理员已失效或权限已收回', 40300, 403);
            }
        }

        $user = User::query()->find((int) ($payload['user_id'] ?? 0));
        if (! $user) {
            throw new BusinessException('目标用户不存在', 40400, 404);
        }

        $this->ensureClientAvailable($user);

        // 代登录同样要与改密吊销序列化：凭证在改密之前签发、在吊销之后才被交换时，
        // 无锁路径会在「全部 token 已吊销」之后又签出一个 2 小时有效的代登录 token。
        $issuedTargetPasswordHash = trim((string) ($payload['target_password_hash'] ?? ''));
        $token = DB::transaction(function () use ($user, $issuedTargetPasswordHash) {
            $lockedUser = User::query()->lockForUpdate()->find((int) $user->id);

            if (! $lockedUser instanceof User) {
                throw new BusinessException('目标用户不存在', 40400, 404);
            }

            // 持锁后复查可用性：改密事务可能同时禁用了账号。
            $this->ensureClientAvailable($lockedUser);

            if ($issuedTargetPasswordHash !== ''
                && ! hash_equals($issuedTargetPasswordHash, hash('sha256', (string) ($lockedUser->password ?? '')))) {
                throw new BusinessException('目标账号密码已变更，代登录凭证已失效', 41000, 410);
            }

            $lockedUser->tokens()->where('name', 'admin-login-as')->delete();

            return $lockedUser->createToken('admin-login-as', ['client:impersonated'], now()->addHours(2));
        });

        $this->operationLogService->write(
            userId: (int) $user->id,
            userType: 'client',
            action: 'client.login_as.exchange',
            module: 'auth',
            targetId: (int) $user->id,
            detail: [
                'admin_id' => isset($payload['admin_id']) ? (int) $payload['admin_id'] : null,
                // 代登录是唯一豁免两步验证的登录通道（管理员已在管理端完成过 2FA/密码，
                // 代登录码本身是 64 字符随机 + 单次消费 + 120s TTL）。审计里必须显式标注
                // 这次登录跳过了 2FA，否则对账「为什么这个账号没走第二因素」时无从追查。
                'two_factor_skipped' => true,
            ],
            ipAddress: $ip !== '' ? $ip : null,
        );

        return [
            'token' => $token->plainTextToken,
            'user' => [
                'id' => (int) $user->id,
                'email' => (string) $user->email,
                'nickname' => (string) $user->nickname,
            ],
        ];
    }

    private function verifyPassword(#[\SensitiveParameter] string $plaintext, #[\SensitiveParameter] string $stored, bool &$needsPasswordRehash = false): bool
    {
        $isBcrypt = $this->isBcryptHash($stored);

        // 非 bcrypt 存量哈希仅在显式配置 ZJMF_LEGACY_PASSWORD_AUTHCODE 时放行旧密码验证器链，
        // 避免留空关闭迁移窗口后仍落入插件侧无盐 MD5 验证器。
        if (! $isBcrypt && (string) config('security_access.legacy_password.zjmf_authcode', '') === '') {
            Hash::check($plaintext, self::PASSWORD_TIMING_GUARD_HASH);

            return false;
        }

        $legacyMatched = $this->legacyPasswordVerifier->verify($plaintext, $stored, $needsPasswordRehash);
        if ($legacyMatched !== null) {
            if (! $legacyMatched) {
                // 旧哈希验密失败时补齐一次 bcrypt 耗时保护，避免时序侧信道。
                Hash::check($plaintext, self::PASSWORD_TIMING_GUARD_HASH);
            }

            return $legacyMatched;
        }

        if ($isBcrypt) {
            if (! Hash::check($plaintext, $stored)) {
                return false;
            }
            if (Hash::needsRehash($stored)) {
                $needsPasswordRehash = true;
            }

            return true;
        }

        // 未命中任何旧哈希验证器或非 bcrypt 哈希时执行一次 bcrypt 耗时保护，避免时序侧信道。
        Hash::check($plaintext, self::PASSWORD_TIMING_GUARD_HASH);

        return false;
    }

    /**
     * 判断是否为可用密码哈希（bcrypt 或 argon2）。
     */
    private function isUsablePasswordHash(#[\SensitiveParameter] string $stored): bool
    {
        return $this->isBcryptHash($stored) || str_starts_with($stored, '$argon2');
    }

    /**
     * 判断是否为 bcrypt 哈希。旧站迁移密码（###+MD5 等）不属于 bcrypt，直接登录一律拒绝。
     */
    private function isBcryptHash(#[\SensitiveParameter] string $stored): bool
    {
        return str_starts_with($stored, '$2y$')
            || str_starts_with($stored, '$2a$')
            || str_starts_with($stored, '$2b$');
    }

    private function finishClientLoginAfterResponse(
        int $userId,
        string $loginAt,
        string $ip,
        string $email,
        string $displayName,
        ?string $userAgent,
        bool $loginNotifyEnabled,
        bool $loginLocationAlertEnabled,
        string $previousIp
    ): void {
        app()->terminating(function () use (
            $userId,
            $loginAt,
            $ip,
            $email,
            $displayName,
            $userAgent,
            $loginNotifyEnabled,
            $loginLocationAlertEnabled,
            $previousIp
        ): void {
            $this->persistClientLoginState($userId, $loginAt, $ip);

            if ($email !== '' && $loginNotifyEnabled) {
                $this->dispatchClientLoginEmailAlert($userId, $email, $displayName, $loginAt, $ip, $userAgent);
            }

            if (
                $email !== ''
                && $loginLocationAlertEnabled
                && $previousIp !== ''
                && $previousIp !== $ip
            ) {
                $this->dispatchClientLoginLocationAlert($userId, $email, $displayName, $loginAt, $ip, $previousIp, $userAgent);
            }
        });
    }

    private function persistClientLoginState(int $userId, string $loginAt, string $ip): void
    {
        try {
            User::query()
                ->whereKey($userId)
                ->update(['last_login_at' => $loginAt, 'last_login_ip' => $ip]);
        } catch (\Throwable $exception) {
            Log::warning('登录后更新用户登录状态失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    /**
     * 异步投递登录邮件提醒任务，避免 SMTP 同步阻塞登录响应
     */
    private function dispatchClientLoginEmailAlert(
        int $userId,
        string $email,
        string $displayName,
        string $loginAt,
        string $ip,
        ?string $userAgent
    ): void {
        // sync 队列驱动下降级为同步发送（开发环境兜底）
        if ((string) config('queue.default', 'sync') === 'sync') {
            try {
                $this->notificationService->sendLoginEmailAlertToAddress(
                    $email, $displayName, $loginAt, $ip, $userAgent
                );
            } catch (\Throwable $exception) {
                Log::warning('同步发送用户登录邮件提醒失败', SensitiveDataSanitizer::sanitize([
                    'user_id' => $userId,
                    'email' => $email,
                    'ip' => $ip,
                    'message' => $exception->getMessage(),
                ]));
            }

            return;
        }

        try {
            SendClientLoginEmailAlertJob::dispatch(
                userId: $userId,
                email: $email,
                displayName: $displayName,
                loginAt: $loginAt,
                ip: $ip,
                userAgent: $userAgent,
            );
        } catch (\Throwable $exception) {
            Log::warning('投递用户登录邮件提醒任务失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'email' => $email,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchClientLoginFailureAlert(
        int $userId,
        string $email,
        string $displayName,
        string $account,
        string $attemptAt,
        string $ip,
        ?string $userAgent
    ): void {
        if ((string) config('queue.default', 'sync') === 'sync') {
            try {
                $this->notificationService->sendLoginFailureEmailAlertToAddress(
                    $email,
                    $displayName,
                    $account,
                    $attemptAt,
                    $ip,
                    $userAgent
                );
            } catch (\Throwable $exception) {
                Log::warning('同步发送用户登录失败提醒邮件失败', SensitiveDataSanitizer::sanitize([
                    'user_id' => $userId,
                    'email' => $email,
                    'account' => $account,
                    'ip' => $ip,
                    'message' => $exception->getMessage(),
                ]));
            }

            return;
        }

        try {
            SendClientLoginFailureEmailAlertJob::dispatch(
                userId: $userId,
                email: $email,
                displayName: $displayName,
                account: $account,
                attemptAt: $attemptAt,
                ip: $ip,
                userAgent: $userAgent,
            );
        } catch (\Throwable $exception) {
            Log::warning('投递用户登录失败提醒邮件任务失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'email' => $email,
                'account' => $account,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchClientLoginLocationAlert(
        int $userId,
        string $email,
        string $displayName,
        string $loginAt,
        string $ip,
        string $previousIp,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendLoginLocationEmailAlertToAddress(
                $email,
                $displayName,
                $loginAt,
                $ip,
                $previousIp,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送用户异地登录提醒失败', SensitiveDataSanitizer::sanitize([
                'user_id' => $userId,
                'email' => $email,
                'ip' => $ip,
                'previous_ip' => $previousIp,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchPasswordChangedAlert(
        string $email,
        string $displayName,
        string $changedAt,
        string $ip,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendPasswordChangedEmailAlertToAddress(
                $email,
                $displayName,
                $changedAt,
                $ip,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送密码变更提醒失败', SensitiveDataSanitizer::sanitize([
                'email' => $email,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchPhoneChangedAlert(
        string $email,
        string $displayName,
        string $oldPhone,
        string $newPhone,
        string $changedAt,
        string $ip,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendPhoneChangedEmailAlertToAddress(
                $email,
                $displayName,
                $oldPhone,
                $newPhone,
                $changedAt,
                $ip,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送手机号变更提醒失败', SensitiveDataSanitizer::sanitize([
                'email' => $email,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    private function dispatchEmailChangedAlert(
        string $oldEmail,
        string $newEmail,
        string $displayName,
        string $changedAt,
        string $ip,
        ?string $userAgent
    ): void {
        try {
            $this->notificationService->sendEmailChangedEmailAlertToAddress(
                $oldEmail,
                $newEmail,
                $displayName,
                $changedAt,
                $ip,
                $userAgent
            );
        } catch (\Throwable $exception) {
            Log::warning('发送邮箱变更提醒失败', SensitiveDataSanitizer::sanitize([
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
                'ip' => $ip,
                'message' => $exception->getMessage(),
            ]));
        }
    }

    /**
     * @return array<string, bool|int>
     */
    private function normalizeNotificationPreferences(array $data): array
    {
        $loginNotify = (bool) ($data['login_notify'] ?? $data['login_email_alert'] ?? false);

        return [
            'login_email_alert' => $loginNotify,
            'login_notify' => $loginNotify,
            'login_location_alert' => (bool) ($data['login_location_alert'] ?? true),
            'password_change_alert' => (bool) ($data['password_change_alert'] ?? true),
            'phone_change_alert' => (bool) ($data['phone_change_alert'] ?? true),
            'email_change_alert' => (bool) ($data['email_change_alert'] ?? true),
            'marketing_alert' => (bool) ($data['marketing_alert'] ?? false),
        ];
    }

    private function resolveClientForFailureAlert(string $accountType, string $account): ?User
    {
        try {
            return $this->findClientByAccount($accountType, $account);
        } catch (BusinessException $exception) {
            if ($exception->getErrorCode() !== 42200) {
                throw $exception;
            }

            Log::warning('登录失败提醒用户解析失败', SensitiveDataSanitizer::sanitize([
                'account_type' => $accountType,
                'account' => $account,
                'message' => $exception->getMessage(),
            ]));

            return null;
        }
    }

    private function ensureClientAvailable(User $user): void
    {
        if ((int) $user->status !== 1) {
            throw new BusinessException('该客户账号已被禁用，无法代登录', 40300, 403);
        }

        if (trim((string) ($user->email ?? '')) !== '' && $this->emailPolicy()->isBanned((string) $user->email)) {
            throw new BusinessException('该客户邮箱已被永久封禁，无法代登录', EmailPolicyService::BANNED_ERROR_CODE, 403);
        }

        if ($user->trashed()) {
            throw new BusinessException('该客户账号不可用，无法代登录', 40300, 403);
        }
    }

    private function emailPolicy(): EmailPolicyService
    {
        return $this->emailPolicyService ?? app(EmailPolicyService::class);
    }

    private function refreshClientUser(User $user): User
    {
        return $user->fresh() ?? $user;
    }

    private function buildClientAuthLogDetail(array $detail, array $context = []): array
    {
        $traceId = trim((string) ($context['trace_id'] ?? ''));
        if ($traceId !== '') {
            $detail['trace_id'] = $traceId;
        }

        $userAgent = trim((string) ($context['user_agent'] ?? ''));
        if ($userAgent !== '') {
            $detail['user_agent'] = $userAgent;
        }

        return $detail;
    }

    private function resolveContextIpAddress(array $context = []): ?string
    {
        $ipAddress = trim((string) ($context['ip_address'] ?? ''));

        return $ipAddress !== '' ? $ipAddress : null;
    }

    private function buildAdminLoginAsCacheKey(#[\SensitiveParameter] string $code): string
    {
        return 'auth:admin_login_as:'.hash('sha256', $code);
    }

    private function ensureAdminLoginNotLocked(string $normalizedUsername, ?string $ip = null): void
    {
        $store = Cache::store('redis_volatile');
        $normalizedIp = trim((string) ($ip ?? ''));

        // 1. 单 IP + 账号维度锁定：优先封禁持续爆破的来源 IP，防止单 IP 发起全局锁死管理员账号的 DoS
        if ($normalizedIp !== '') {
            $ipAttempts = (int) $store->get($this->adminLoginIpFailureKey($normalizedUsername, $normalizedIp), 0);
            if ($ipAttempts >= self::ADMIN_LOGIN_MAX_FAILED_ATTEMPTS) {
                throw new BusinessException('登录失败次数过多，请 30 分钟后再试', 42900, 429);
            }
        }

        // 2. 账号级全局锁定：有 IP 上下文时仅在多 IP 轮换攻击（>=3 个不同来源 IP 且累计 >=5 次）时才生效；
        // 无 IP 上下文（CLI 等场景）保持原 5 次兜底阈值。
        $globalAttempts = (int) $store->get($this->adminLoginFailureKey($normalizedUsername), 0);
        if ($normalizedIp === '') {
            if ($globalAttempts >= self::ADMIN_LOGIN_MAX_FAILED_ATTEMPTS) {
                throw new BusinessException('登录失败次数过多，请 30 分钟后再试', 42900, 429);
            }
        } else {
            $distinctIpCount = $this->countAdminLoginFailedIps($normalizedUsername);
            if ($distinctIpCount >= self::ADMIN_LOGIN_GLOBAL_MIN_IPS
                && $globalAttempts >= self::ADMIN_LOGIN_GLOBAL_MAX_FAILED_ATTEMPTS) {
                throw new BusinessException('登录失败次数过多，请 30 分钟后再试', 42900, 429);
            }
        }

        if ($this->loginRiskControlService->isLoginLocked(
            $normalizedUsername,
            $normalizedIp !== '' ? $normalizedIp : null,
            true,
            LoginRiskControlService::SCOPE_ADMIN,
            captchaActive: false,
        )) {
            throw new BusinessException('登录失败次数过多，请稍后再试', 42900, 429);
        }
    }

    private function recordAdminLoginFailure(string $normalizedUsername, ?string $ip = null): void
    {
        $ttlSeconds = self::ADMIN_LOGIN_FAILED_WINDOW_SECONDS;

        // Redis 环境下用 Lua 原子执行 INCR + TTL<0 时 EXPIRE，根除 add/increment 间临界过期导致 TTL=-1 永久锁死
        $this->incrementVolatileCounter($this->adminLoginFailureKey($normalizedUsername), $ttlSeconds);

        $normalizedIp = trim((string) ($ip ?? ''));
        if ($normalizedIp !== '') {
            $this->incrementVolatileCounter($this->adminLoginIpFailureKey($normalizedUsername, $normalizedIp), $ttlSeconds);
            $this->recordAdminLoginFailedIp($normalizedUsername, $normalizedIp, $ttlSeconds);
        }

        $this->loginRiskControlService->recordFailedAttempt(
            $normalizedUsername,
            $ip,
            LoginRiskControlService::SCOPE_ADMIN,
        );
    }

    private function incrementVolatileCounter(string $key, int $ttlSeconds): void
    {
        $repository = Cache::store('redis_volatile');
        $store = $repository->getStore();
        if ($store instanceof RedisStore) {
            try {
                $connection = $store->connection();
                $arguments = [$store->getPrefix().$key, $ttlSeconds];
                $connection->command('eval', $connection instanceof PhpRedisConnection
                    ? [self::REDIS_ATOMIC_INCR_WITH_TTL_SCRIPT, $arguments, 1]
                    : [self::REDIS_ATOMIC_INCR_WITH_TTL_SCRIPT, 1, ...$arguments]);

                return;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $repository->add($key, 0, now()->addSeconds($ttlSeconds));
        $repository->increment($key, 1);
    }

    private function recordAdminLoginFailedIp(string $normalizedUsername, string $normalizedIp, int $ttlSeconds): void
    {
        $ipsKey = $this->adminLoginFailedIpsKey($normalizedUsername);
        $repository = Cache::store('redis_volatile');
        $store = $repository->getStore();
        if ($store instanceof RedisStore) {
            try {
                $connection = $store->connection();
                $arguments = [$store->getPrefix().$ipsKey, $normalizedIp, $ttlSeconds];
                $connection->command('eval', $connection instanceof PhpRedisConnection
                    ? [self::REDIS_ATOMIC_SADD_WITH_TTL_SCRIPT, $arguments, 1]
                    : [self::REDIS_ATOMIC_SADD_WITH_TTL_SCRIPT, 1, ...$arguments]);

                return;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $ips = (array) $repository->get($ipsKey, []);
        if (! isset($ips[$normalizedIp])) {
            $ips[$normalizedIp] = true;
            $repository->put($ipsKey, $ips, now()->addSeconds($ttlSeconds));
        }
    }

    private function countAdminLoginFailedIps(string $normalizedUsername): int
    {
        $ipsKey = $this->adminLoginFailedIpsKey($normalizedUsername);
        $repository = Cache::store('redis_volatile');
        $store = $repository->getStore();
        if ($store instanceof RedisStore) {
            try {
                $connection = $store->connection();

                return (int) $connection->command('scard', [$store->getPrefix().$ipsKey]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return count((array) $repository->get($ipsKey, []));
    }

    private function clearAdminLoginFailures(string $normalizedUsername, ?string $ip = null): void
    {
        $store = Cache::store('redis_volatile');
        $store->forget($this->adminLoginFailureKey($normalizedUsername));
        $store->forget($this->adminLoginFailedIpsKey($normalizedUsername));

        $normalizedIp = trim((string) ($ip ?? ''));
        if ($normalizedIp !== '') {
            $store->forget($this->adminLoginIpFailureKey($normalizedUsername, $normalizedIp));
        }

        $this->loginRiskControlService->clearSuccessfulLogin(
            $normalizedUsername,
            $ip,
            LoginRiskControlService::SCOPE_ADMIN,
        );
    }

    private function adminLoginFailureKey(string $normalizedUsername): string
    {
        return 'admin-login-fail:account:'.sha1($normalizedUsername);
    }

    private function adminLoginIpFailureKey(string $normalizedUsername, string $normalizedIp): string
    {
        return 'admin-login-fail:account-ip:'.sha1($normalizedUsername.'|'.$normalizedIp);
    }

    private function adminLoginFailedIpsKey(string $normalizedUsername): string
    {
        return 'admin-login-fail:ips:'.sha1($normalizedUsername);
    }

    private function hashLoginAsUserAgent(string $userAgent): string
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim($userAgent), 'UTF-8')) ?? '';

        return $normalized !== '' ? hash('sha256', $normalized) : '';
    }
}
