<?php

declare(strict_types=1);

namespace App\Services\Auth\TwoFactor;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\AuthService;
use App\Services\Auth\LoginRiskControlService;
use App\Services\Auth\MessageRateLimitService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Security\EmailPolicyService;
use App\Services\System\NotificationService;
use App\Services\System\OperationLogService;
use App\Services\System\SmsService;
use App\Support\AccountIdentifier;
use App\Support\SecretLogData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 两步验证的自助恢复：验证器应用与恢复码全部丢失时，客户可以用
 * 「绑定邮箱」或「绑定手机」收一次性验证码，核验通过即重置 2FA。
 *
 * 安全模型（与业界通用做法一致）：
 * - 恢复入口只在登录第二步的挑战有效期内可用（challenge_token + UA 绑定），
 *   而挑战本身只有在密码/验证码登录成功之后才会签发——攻击者至少要先过密码。
 * - 能收到该邮箱/手机的验证码 = 持有该身份的强凭据（邮箱/手机本身有各自的
 *   密码与验证码保护），因此核验通过即重置 2FA，等同于管理员重置：
 *   吊销全部 token 并发通知，用户重新用密码登录。
 * - 重置后立即作废当前挑战（forget），防止恢复完成后挑战被重放。
 * - 发码与验证端点各自限流，验证码 5-10 分钟一次性。
 */
class TwoFactorRecoveryService
{
    private const CODE_LENGTH_MIN = 100000;

    private const CODE_LENGTH_MAX = 999999;

    private const CODE_PURPOSE = 'two_factor_recovery';

    public function __construct(
        private readonly LoginChallengeService $loginChallengeService,
        private readonly TwoFactorService $twoFactorService,
        private readonly LoginRiskControlService $loginRiskControlService,
        private readonly VerificationCodeService $codeService,
        private readonly NotificationService $notificationService,
        private readonly SmsService $smsService,
        private readonly OperationLogService $operationLogService,
        private readonly ?EmailPolicyService $emailPolicyService = null,
        private readonly ?MessageRateLimitService $messageRateLimitService = null,
    ) {}

    public function sendEmailRecoveryCode(string $challengeToken, string $email, string $ip, ?string $userAgent): void
    {
        ['user' => $user] = $this->resolveChallengeContext($challengeToken, $ip, $userAgent);
        $bound = $this->boundEmail($user);

        if (! hash_equals($bound, strtolower(trim($email)))) {
            // 不泄漏「账号是否绑定了某个邮箱」：统一提示，攻击者无法探测绑定关系
            throw new BusinessException('该邮箱与本账号绑定信息不一致', 42200, 422);
        }

        $this->assertMessageRateLimitPassed('email', $bound, $ip);

        $code = (string) random_int(self::CODE_LENGTH_MIN, self::CODE_LENGTH_MAX);

        try {
            $this->notificationService->sendEmailCode($bound, $code);
        } catch (\Throwable $exception) {
            Log::warning('发送 2FA 邮箱恢复验证码失败', SecretLogData::sanitize([
                'user_id' => (int) $user->id,
                'exception' => $exception,
            ]));

            throw new BusinessException('邮件服务暂不可用，请稍后重试', 42200, 422);
        }

        $this->messageRateLimit()->hit('email', $bound, $ip);
        $this->codeService->storeEmailCode((int) $user->id, $bound, $code, purpose: self::CODE_PURPOSE);
    }

    public function verifyEmailRecovery(
        string $challengeToken,
        string $email,
        string $code,
        string $ip,
        ?string $userAgent,
    ): void {
        $this->loginChallengeService->withChallengeLock($challengeToken, function () use ($challengeToken, $email, $code, $ip, $userAgent): void {
            ['user' => $user, 'password_digest' => $passwordDigest] = $this->resolveChallengeContext($challengeToken, $ip, $userAgent);
            $bound = $this->boundEmail($user);

            if (! hash_equals($bound, strtolower(trim($email)))) {
                throw new BusinessException('该邮箱与本账号绑定信息不一致', 42200, 422);
            }

            if (! $this->codeService->verifyEmailCode((int) $user->id, $bound, trim($code), self::CODE_PURPOSE)) {
                throw new BusinessException('邮箱验证码错误或已过期', 42200, 422);
            }

            $this->resetTwoFactor($user, 'email', $challengeToken, $ip, $passwordDigest);
        });
    }

    public function sendPhoneRecoveryCode(string $challengeToken, string $phone, string $ip, ?string $userAgent): void
    {
        ['user' => $user] = $this->resolveChallengeContext($challengeToken, $ip, $userAgent);
        $bound = $this->boundPhone($user);

        if (! hash_equals($bound, AccountIdentifier::normalizePhone($phone))) {
            throw new BusinessException('该手机号与本账号绑定信息不一致', 42200, 422);
        }

        $this->assertMessageRateLimitPassed('sms', $bound, $ip);

        $code = (string) random_int(self::CODE_LENGTH_MIN, self::CODE_LENGTH_MAX);

        try {
            $this->smsService->sendVerifyCode($bound, $code, ['purpose' => self::CODE_PURPOSE]);
        } catch (\Throwable $exception) {
            Log::warning('发送 2FA 短信恢复验证码失败', SecretLogData::sanitize([
                'user_id' => (int) $user->id,
                'exception' => $exception,
            ]));

            throw new BusinessException('短信服务暂不可用，请稍后重试', 42200, 422);
        }

        $this->messageRateLimit()->hit('sms', $bound, $ip);
        $this->codeService->storePhoneCode((int) $user->id, $bound, $code, purpose: self::CODE_PURPOSE);
    }

    public function verifyPhoneRecovery(
        string $challengeToken,
        string $phone,
        string $code,
        string $ip,
        ?string $userAgent,
    ): void {
        $this->loginChallengeService->withChallengeLock($challengeToken, function () use ($challengeToken, $phone, $code, $ip, $userAgent): void {
            ['user' => $user, 'password_digest' => $passwordDigest] = $this->resolveChallengeContext($challengeToken, $ip, $userAgent);
            $bound = $this->boundPhone($user);

            if (! hash_equals($bound, AccountIdentifier::normalizePhone($phone))) {
                throw new BusinessException('该手机号与本账号绑定信息不一致', 42200, 422);
            }

            if (! $this->codeService->verifyPhoneCode((int) $user->id, $bound, trim($code), self::CODE_PURPOSE)) {
                throw new BusinessException('短信验证码错误或已过期', 42200, 422);
            }

            $this->resetTwoFactor($user, 'phone', $challengeToken, $ip, $passwordDigest);
        });
    }

    /**
     * 恢复的最后一步：在同一行锁事务内复核账号/密码摘要/冷却期，并原子完成重置 2FA 与吊销全部会话，
     * 随后作废挑战、清理风控并写入审计。
     *
     * 吊销全部 token 是刻意的：能通过恢复流程说明验证器已不可用，原有会话
     * 一并失效，用户重新用密码登录——这与管理员重置的行为保持一致。
     */
    private function resetTwoFactor(
        User $user,
        string $channel,
        string $challengeToken,
        string $ip,
        string $issuedPasswordDigest = '',
    ): void {
        $userId = (int) $user->id;

        DB::transaction(function () use ($userId, $challengeToken, $ip, $issuedPasswordDigest): void {
            $lockedUser = User::query()->lockForUpdate()->find($userId);

            if (! $lockedUser instanceof User || (int) $lockedUser->status !== 1 || $lockedUser->trashed()) {
                throw new BusinessException('账号不存在或已被禁用', 40300, 403);
            }

            if (trim((string) ($lockedUser->email ?? '')) !== '') {
                ($this->emailPolicyService ?? app(EmailPolicyService::class))->assertNotBanned((string) $lockedUser->email, $ip);
            }

            if ($issuedPasswordDigest !== ''
                && ! hash_equals($issuedPasswordDigest, hash('sha256', (string) $lockedUser->password))) {
                $this->loginChallengeService->forget($challengeToken);

                throw new BusinessException('登录验证已失效，请重新登录', 42200, 422);
            }

            if (AuthService::hasPasswordResetCooldown($userId)) {
                throw new BusinessException('密码刚重置不久，暂不可通过邮箱/短信自助关闭两步验证，请联系客服或使用恢复码', 42200, 422);
            }

            if (AuthService::hasContactChangeCooldown($userId)) {
                throw new BusinessException('手机或邮箱刚发生绑定或变更，24 小时内暂不可自助关闭两步验证，请使用恢复码或联系客服', 42200, 422);
            }

            if (AuthService::hasPersistedRecoveryCooldown($userId)) {
                throw new BusinessException('账号近期发生密码重置或联系方式变更，24 小时内暂不可自助关闭两步验证，请使用恢复码或联系客服', 42200, 422);
            }

            $this->twoFactorService->resetFor(UserTwoFactor::TYPE_CLIENT, $userId);
            $lockedUser->tokens()->delete();
        });

        $this->loginChallengeService->forget($challengeToken);
        // 恢复成功等同一次成功登录：清掉该账号的 2FA 风控失败计数（必须指定 2FA 作用域）。
        $this->loginRiskControlService->clearSuccessfulLogin(
            UserTwoFactor::TYPE_CLIENT.':'.$userId,
            $ip,
            LoginRiskControlService::SCOPE_CLIENT_TWO_FACTOR,
        );

        $this->operationLogService->write(
            userId: $userId,
            userType: 'client',
            action: 'client.two_factor.recover',
            module: 'auth',
            targetId: $userId,
            detail: ['channel' => $channel, 'ip' => $ip],
            ipAddress: $ip,
        );
    }

    /**
     * 从挑战解出待恢复的客户端账号与密码摘要。
     *
     * 强安全约束：
     * - 仅允许密码登录触发的挑战进入邮箱/短信自助恢复，阻断「验证码登录 + 邮箱/短信恢复」单因素清空 2FA；
     * - 密码刚重置（24 小时冷却期内）拒绝通过邮箱/短信自助清空 2FA，阻断「邮箱找回密码 → 密码登录 → 邮箱清空 2FA」单因素绕过；
     * - 改密后在途挑战立即作废。
     *
     * @return array{user: User, password_digest: string}
     */
    private function resolveChallengeContext(string $challengeToken, string $ip, ?string $userAgent): array
    {
        $challenge = $this->loginChallengeService->peek($challengeToken, UserTwoFactor::TYPE_CLIENT, $userAgent);

        if ($challenge === null) {
            throw new BusinessException('两步验证挑战已过期，请重新登录', 41000, 410);
        }

        if (($challenge['login_method'] ?? '') !== 'password') {
            throw new BusinessException('仅支持密码登录触发的两步验证自助恢复', 42200, 422);
        }

        $user = User::query()->find((int) $challenge['user_id']);

        if (! $user instanceof User || (int) $user->status !== 1 || $user->trashed()) {
            throw new BusinessException('账号不存在或已被禁用', 40300, 403);
        }

        if (trim((string) ($user->email ?? '')) !== '') {
            ($this->emailPolicyService ?? app(EmailPolicyService::class))->assertNotBanned((string) $user->email, $ip);
        }

        $issuedPasswordDigest = trim((string) ($challenge['password_digest'] ?? ''));
        if ($issuedPasswordDigest !== ''
            && ! hash_equals($issuedPasswordDigest, hash('sha256', (string) $user->password))) {
            $this->loginChallengeService->forget($challengeToken);

            throw new BusinessException('登录验证已失效，请重新登录', 42200, 422);
        }

        if (AuthService::hasPasswordResetCooldown((int) $user->id)) {
            throw new BusinessException('密码刚重置不久，暂不可通过邮箱/短信自助关闭两步验证，请联系客服或使用恢复码', 42200, 422);
        }

        if (AuthService::hasContactChangeCooldown((int) $user->id)) {
            throw new BusinessException('手机或邮箱刚发生绑定或变更，24 小时内暂不可自助关闭两步验证，请使用恢复码或联系客服', 42200, 422);
        }

        if (AuthService::hasPersistedRecoveryCooldown((int) $user->id)) {
            throw new BusinessException('账号近期发生密码重置或联系方式变更，24 小时内暂不可自助关闭两步验证，请使用恢复码或联系客服', 42200, 422);
        }

        return [
            'user' => $user,
            'password_digest' => $issuedPasswordDigest,
        ];
    }

    private function assertMessageRateLimitPassed(string $channel, string $target, string $ip): void
    {
        $result = $this->messageRateLimit()->check($channel, $target, $ip);

        if (! ($result['ok'] ?? false)) {
            throw new BusinessException((string) ($result['message'] ?? '发送过于频繁，请稍后重试'), 42200, 422);
        }
    }

    private function messageRateLimit(): MessageRateLimitService
    {
        return $this->messageRateLimitService ?? app(MessageRateLimitService::class);
    }

    private function boundEmail(User $user): string
    {
        $email = strtolower(trim((string) $user->email));

        if ($email === '') {
            throw new BusinessException('账号未绑定邮箱，无法使用邮箱恢复', 42200, 422);
        }

        return $email;
    }

    private function boundPhone(User $user): string
    {
        $phone = AccountIdentifier::normalizePhone((string) $user->phone);

        if ($phone === '') {
            throw new BusinessException('账号未绑定手机号，无法使用手机恢复', 42200, 422);
        }

        return $phone;
    }
}
