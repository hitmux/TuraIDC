<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ForbidAdminImpersonationMutation;
use App\Http\Requests\Auth\V2\VerifyTurnstileGateRequest;
use App\Http\Requests\Client\V2\Auth\ExchangeLoginAsCodeRequest;
use App\Http\Requests\Client\V2\Auth\LoginByCodeRequest;
use App\Http\Requests\Client\V2\Auth\LoginRequest;
use App\Http\Requests\Client\V2\Auth\RegisterRequest;
use App\Http\Requests\Client\V2\Auth\ResetPasswordRequest;
use App\Http\Requests\Client\V2\Auth\SendEmailCodeRequest;
use App\Http\Requests\Client\V2\Auth\SendPhoneCodeRequest;
use App\Http\Requests\Client\V2\Auth\UpdateAlipayAccountRequest;
use App\Http\Requests\Client\V2\Auth\UpdateEmailRequest;
use App\Http\Requests\Client\V2\Auth\UpdateNotificationPreferencesRequest;
use App\Http\Requests\Client\V2\Auth\UpdatePasswordRequest;
use App\Http\Requests\Client\V2\Auth\UpdatePhoneRequest;
use App\Http\Requests\Client\V2\Auth\UpdateProfileRequest;
use App\Jobs\SendLoginVerificationCodeJob;
use App\Models\MessageLog;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\AccountPolicyService;
use App\Services\Auth\AuthPageTurnstileGateService;
use App\Services\Auth\AuthService;
use App\Services\Auth\CaptchaPolicyService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\LoginRiskControlService;
use App\Services\Auth\MessageRateLimitService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\VerificationCodeService;
use App\Services\Security\EmailPolicyService;
use App\Services\Security\FfraudReputationService;
use App\Services\System\NotificationService;
use App\Services\System\SmsService;
use App\Support\AccountIdentifier;
use App\Support\OptionalFeature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    public function __construct(
        private AuthService $authService,
        private GeeTestService $geeTestService,
        private CaptchaPolicyService $captchaPolicyService,
        private LoginRiskControlService $loginRiskControlService,
        private MessageRateLimitService $messageRateLimitService,
        private NotificationService $notificationService,
        private SmsService $smsService,
        private VerificationCodeService $codeService,
        private AccountPolicyService $accountPolicy,
        private EmailPolicyService $emailPolicyService,
        private TwoFactorService $twoFactorService,
        private AuthPageTurnstileGateService $turnstileGateService,
        private FfraudReputationService $ffraudReputationService,
    ) {}

    /**
     * 客户登录
     */
    public function login(LoginRequest $request)
    {
        $data = $request->validated();

        $normalizedAccount = AccountIdentifier::normalizeAccount((string) $data['account']);
        $requestIp = (string) $request->ip();

        if (AccountIdentifier::detectType($normalizedAccount) === 'email') {
            $this->emailPolicyService->assertNotBanned($normalizedAccount, $requestIp);
        }

        $captchaActive = $this->captchaPolicyService->requiresCaptcha(CaptchaPolicyService::SCENE_CLIENT_LOGIN);

        // 本场景不受验证码保护时（插件未启用，或登录开关被关掉）启用兜底锁定：
        // 失败次数超阈值直接拒绝登录，避免该入口完全裸奔。
        if ($this->loginRiskControlService->isLoginLocked(
            $normalizedAccount,
            $requestIp,
            captchaActive: $captchaActive
        )) {
            return $this->error(42900, '登录尝试次数过多，请稍后再试');
        }

        if ($response = $this->ensureCaptchaVerified($request, CaptchaPolicyService::SCENE_CLIENT_LOGIN)) {
            return $response;
        }

        try {
            $result = $this->authService->clientLogin(
                $normalizedAccount,
                (string) $data['password'],
                $requestIp,
                $request->userAgent()
            );
        } catch (BusinessException $exception) {
            if ($exception->getErrorCode() === 40100) {
                $this->loginRiskControlService->recordFailedAttempt($normalizedAccount, $requestIp);
                $this->authService->notifyClientLoginFailureOnce(
                    $normalizedAccount,
                    $requestIp,
                    $request->userAgent()
                );
            }

            throw $exception;
        }

        if (empty($result['requires_2fa'])) {
            $this->loginRiskControlService->clearSuccessfulLogin($normalizedAccount, $requestIp);

            // 登录阶段已通过 Cloudflare Turnstile 验证时，同步为刚签发的会话令牌标记门禁通过，避免重复弹窗
            if ($captchaActive
                && $this->geeTestService->getProvider() === 'turnstile'
                && is_string($result['token'] ?? null)
                && is_numeric($result['user']['id'] ?? null)) {
                $this->turnstileGateService->markVerifiedForPlainToken(
                    AuthPageTurnstileGateService::SCOPE_CLIENT,
                    (int) $result['user']['id'],
                    (string) $result['token']
                );
            }
        }

        return $this->success($result, '登录成功');
    }

    /**
     * 客户验证码登录
     */
    public function loginByCode(LoginByCodeRequest $request)
    {
        $data = $request->validated();

        $account = AccountIdentifier::normalizeAccount((string) $data['account']);
        $accountType = AccountIdentifier::detectType($account);
        $code = (string) $data['code'];

        if ($accountType === 'email') {
            $this->emailPolicyService->assertNotBanned($account, (string) $request->ip());
        }

        // 验证码插件未启用时的兜底锁定：防止验证码登录通道被爆破。
        // 验证码本身就是第二因素，不连带密码通道的账号维度软锁定（避免第三方用密码通道失败锁定他人验证码登录）。
        // 同 resetPassword：本通道的人机验证已在发码入口完成，此处不重复要求。
        // 因此兜底锁定是否启用，取决于「对应的发码场景」是否受人机验证保护。
        $codeCaptchaActive = $this->captchaPolicyService->requiresCaptcha(
            $accountType === 'phone'
                ? CaptchaPolicyService::SCENE_PHONE_CODE
                : CaptchaPolicyService::SCENE_EMAIL_CODE
        );

        // 计数走验证码通道自己的作用域：与密码通道分开记账。
        // 共用的话，多 IP 刷错验证码会写进密码通道的账号计数、锁死他人的密码登录，
        // 而验证码登录成功又会清掉密码通道的失败计数、削弱密码爆破防护。
        if ($this->loginRiskControlService->isLoginLocked(
            $account,
            (string) $request->ip(),
            false,
            LoginRiskControlService::SCOPE_CLIENT_CODE,
            captchaActive: $codeCaptchaActive
        )) {
            return $this->error(42900, '登录尝试次数过多，请稍后再试');
        }

        // 先校验验证码再解析用户，未注册与验证码错误统一文案并保持时序一致
        $user = $this->authService->findClientByAccount($accountType, $account);

        $verified = $accountType === 'phone'
            ? $this->codeService->verifyPhoneCode('guest', $account, $code, 'login')
            : $this->codeService->verifyEmailCode('guest', $account, $code, 'login');

        if (! $verified && $user) {
            $verified = $accountType === 'phone'
                ? $this->codeService->verifyPhoneCode((int) $user->id, $account, $code, 'login')
                : $this->codeService->verifyEmailCode((int) $user->id, $account, $code, 'login');
        }

        if (! $verified || ! $user) {
            // 与 resetPassword 同理：上面的 isLoginLocked 需要有人记账才可能触发。
            // 此前本通道只查锁不记数，只能借密码登录路径写入的计数生效。
            $this->loginRiskControlService->recordFailedAttempt(
                $account,
                (string) $request->ip(),
                LoginRiskControlService::SCOPE_CLIENT_CODE
            );

            return $this->error(42200, '账号或验证码错误');
        }

        $result = $this->authService->clientLoginByCode(
            $account,
            $code,
            (string) $request->ip(),
            $request->userAgent(),
            (string) ($user->password ?? ''),
        );

        if (empty($result['requires_2fa'])) {
            $this->loginRiskControlService->clearSuccessfulLogin(
                $account,
                (string) $request->ip(),
                LoginRiskControlService::SCOPE_CLIENT_CODE
            );
        }

        return $this->success($result, '登录成功');
    }

    /**
     * 客户注册
     */
    public function register(RegisterRequest $request)
    {
        $data = $request->validated();

        $accountType = AccountIdentifier::detectType((string) $data['account']);
        $account = AccountIdentifier::normalizeAccount((string) $data['account']);

        // 在验证码核对前拦截黑名单与非白名单邮箱；仅接受经本次验证码校验的主联系方式，忽略附带未验证邮箱/手机号
        $candidateEmail = $accountType === 'email' ? $account : null;
        if ($candidateEmail !== null && $candidateEmail !== '') {
            $this->emailPolicyService->assertNewEmailAllowed($candidateEmail, (string) $request->ip());
        }

        // 人机验证必须早于验证码核对：核对会消耗该账号的验证码尝试次数，
        // 若放在后面，机器人用一个无效的人机验证就能把受害者的验证码次数耗光。
        // 注册是刷号的主入口，且攻击者每次换新账号——按失败次数计数的风控在这里天然失效，
        // 因此这一处的人机验证不可省，与「发码时已验过」并不重复。
        $registerCaptchaActive = $this->captchaPolicyService->requiresCaptcha(CaptchaPolicyService::SCENE_CLIENT_REGISTER);
        if ($response = $this->ensureCaptchaVerified($request, CaptchaPolicyService::SCENE_CLIENT_REGISTER)) {
            return $response;
        }

        // FFraud（https://ffraud.com/docs）IP + 邮箱信誉风控校验：
        // 位于人机验证之后、验证码核对与建号之前，阻断高危 IP 与临时/滥用邮箱批量刷号。
        $this->ffraudReputationService->assertRegistrationAllowed(
            (string) $request->ip(),
            $candidateEmail,
            'client_register'
        );

        $verified = $accountType === 'phone'
            ? $this->codeService->verifyPhoneCode('guest', $account, (string) $data['code'], 'register')
            : $this->codeService->verifyEmailCode('guest', $account, (string) $data['code'], 'register');

        if (! $verified) {
            return $this->error(42200, $accountType === 'phone' ? '短信验证码错误或已过期' : '邮箱验证码错误或已过期');
        }

        $result = $this->authService->clientRegister(
            array_merge($data, [
                'account' => $account,
                'email' => $accountType === 'email' ? $account : null,
                'phone' => $accountType === 'phone' ? $account : null,
            ]),
            $request->ip()
        );

        if ($registerCaptchaActive
            && $this->geeTestService->getProvider() === 'turnstile'
            && is_string($result['token'] ?? null)
            && is_numeric($result['user']['id'] ?? null)) {
            $this->turnstileGateService->markVerifiedForPlainToken(
                AuthPageTurnstileGateService::SCOPE_CLIENT,
                (int) $result['user']['id'],
                (string) $result['token']
            );
        }

        return $this->success($result, '注册成功');
    }

    /**
     * 下发前端初始化人机验证组件所需的公开信息。
     *
     * scenes 是各场景开关（场景标识 => 是否需要验证），前端据此决定该页面提交前
     * 是否要带上验证结果——例如注册开关关掉时，注册页就不必唤起验证组件。
     *
     * 这里不含任何密钥：captcha_id 本身就是要嵌进页面的公开参数，
     * 开关状态的暴露也不构成信息泄露（攻击者试一次即可得知）。
     */
    public function captchaConfig()
    {
        return $this->success([
            'enabled' => $this->geeTestService->isEnabled(),
            'captcha_id' => $this->geeTestService->getCaptchaId(),
            'provider' => $this->geeTestService->getProvider(),
            // popup（插件自行弹窗，如极验）/ inline（前端在按钮上方给容器，如 Turnstile）
            'render_mode' => $this->geeTestService->getRenderMode(),
            // 脚本缓存键：配置变更后指纹跟着变，前端不会继续用旧脚本
            'script_version' => $this->geeTestService->getScriptVersion(),
            'script_url' => $this->geeTestService->getScriptUrl(),
            // 插件自定义的前端初始化参数（如 Cap 自托管服务端地址）
            'api_endpoint' => $this->geeTestService->getApiEndpoint(),
            // 注册页是否强制交互式 Turnstile 以及可选专用交互式 Site Key
            'register_interactive' => $this->geeTestService->getRegisterInteractive(),
            'register_site_key' => $this->geeTestService->getRegisterSiteKey(),
            'scenes' => $this->captchaPolicyService->sceneMap(),
        ])->header('Cache-Control', 'public, max-age=30');
    }

    public function captchaScript()
    {
        $status = 200;
        try {
            $scriptContent = $this->geeTestService->getScriptContent();
        } catch (\Throwable $exception) {
            report($exception);

            $scriptContent = $this->geeTestService->getFallbackScriptContent();
            $status = 503;
        }

        return response($scriptContent, $status, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=43200',
        ]);
    }

    public function exchangeLoginAsCode(ExchangeLoginAsCodeRequest $request)
    {
        $data = $request->validated();

        return $this->success(
            $this->authService->exchangeAdminLoginAsCode(
                (string) $data['code'],
                (string) $request->ip(),
                (string) ($request->userAgent() ?? '')
            ),
            '代登录成功'
        );
    }

    /**
     * 获取当前用户信息
     */
    public function info(Request $request)
    {
        $user = $request->user();
        $user->loadMissing([
            'memberLevel',
            'account',
            'agentGroup',
        ]);
        $memberLevel = $user->memberLevel;
        $agentGroup = $user->agentGroup;

        return $this->success([
            'id' => $user->id,
            'email' => (string) ($user->email ?? ''),
            'nickname' => $user->nickname,
            'display_name' => (string) ($user->display_name ?? ''),
            'phone' => (string) ($user->phone ?? ''),
            'has_password' => $this->authService->userHasUsablePassword($user),
            'two_factor_enabled' => $this->twoFactorService->isEnabled(UserTwoFactor::TYPE_CLIENT, (int) $user->id),
            'cash_balance' => (string) $user->balance,
            'credit_limit' => (string) $user->credit_limit,
            'referral_frozen_balance' => (string) $user->referral_frozen_amount,
            'referral_available_balance' => (string) $user->referral_available_amount,
            'referral_pending_withdrawal_balance' => (string) $user->referral_withdrawing_amount,
            'referral_withdrawn_balance' => (string) $user->referral_withdrawn_amount,
            'referral_code' => $user->referral_code,
            'referrer_user_id' => $user->referrer_user_id,
            'member_level_id' => $user->member_level_id,
            'total_sales_amount' => $user->total_sales_amount,
            'member_level' => $memberLevel ? [
                'id' => $memberLevel->id,
                'name' => $memberLevel->name,
                'code' => $memberLevel->code,
                'reward_rate' => $memberLevel->reward_rate,
            ] : null,
            'agent_group_id' => $user->agent_group_id,
            'agent_group_name' => (string) ($agentGroup->name ?? ''),
            'agent_group' => $agentGroup ? [
                'id' => $agentGroup->id,
                'name' => $agentGroup->name,
                'code' => $agentGroup->code,
                'status' => $agentGroup->status,
            ] : null,
            'status' => $user->status,
            'is_verified' => $user->is_verified,
            'real_name' => $user->real_name,
            'id_card_masked' => $this->maskIdCard((string) $user->id_card),
            'verification_status' => $user->verification_status,
            'verification_message' => $user->verification_message,
            'verification_certify_id' => $user->verification_certify_id,
            'login_email_alert' => (int) $user->login_email_alert,
            'login_notify' => (int) (($user->login_notify ?? null) ?? $user->login_email_alert),
            'login_location_alert' => (int) ($user->login_location_alert ?? 1),
            'password_change_alert' => (int) ($user->password_change_alert ?? 1),
            'phone_change_alert' => (int) ($user->phone_change_alert ?? 1),
            'email_change_alert' => (int) ($user->email_change_alert ?? 1),
            'marketing_alert' => (int) ($user->marketing_alert ?? 0),
            'alipay_account' => [
                'real_name' => $user->alipay_real_name,
                'account' => $user->alipay_account,
                'is_bound' => $this->hasBoundAlipayAccount($user),
            ],
            // 可选功能可用性（插件提供能力、页面托管在核心）：控制台据此隐藏侧栏入口
            // 与路由（见 App\Support\OptionalFeature 与 site 侧 requiresFeature）。
            'features' => OptionalFeature::map(),
            // 账户策略随用户信息下发：老用户被收紧后第一次进控制台就能看到「还缺哪几项」，
            // 不必先点一次下单撞出 403。（只读接口一律不拦，见 AccountPolicyService 注释。）
            'account_policy' => $this->accountPolicy->payload($user),
            'turnstile_gate' => $this->turnstileGateService->statusFor($request, AuthPageTurnstileGateService::SCOPE_CLIENT),
            'last_login_at' => $user->last_login_at?->format('Y-m-d H:i:s'),
            'last_login_ip' => (string) ($user->last_login_ip ?? ''),
            'verified_at' => $user->verified_at?->format('Y-m-d H:i:s'),
            'created_at' => $user->created_at?->format('Y-m-d H:i:s'),
            'qq' => (string) ($user->qq ?? ''),
            'avatar' => $this->resolveQqAvatar((string) ($user->qq ?? '')),
        ]);
    }

    /**
     * 根据 QQ 号拼接 QQ 官方公开头像接口地址（无需鉴权，浏览器直接加载）。
     * 未填写 QQ 时返回空串，前端据此回退到首字母占位头像。
     * 接口文档参考：https://q1.qlogo.cn/g?b=qq&nk=<QQ>&s=100 （s 为尺寸档位 100/640 等）
     */
    private function resolveQqAvatar(string $qq): string
    {
        $qq = trim($qq);
        if ($qq === '' || ! ctype_digit($qq)) {
            return '';
        }

        return 'https://q1.qlogo.cn/g?b=qq&nk='.$qq.'&s=100';
    }

    /**
     * 登出
     */
    public function logout(Request $request)
    {
        $this->turnstileGateService->clearForRequest($request, AuthPageTurnstileGateService::SCOPE_CLIENT);
        $request->user()->currentAccessToken()->delete();

        return $this->success(null, '已退出登录');
    }

    public function turnstileGateStatus(Request $request)
    {
        return $this->success(
            $this->turnstileGateService->statusFor($request, AuthPageTurnstileGateService::SCOPE_CLIENT)
        );
    }

    public function verifyTurnstileGate(VerifyTurnstileGateRequest $request)
    {
        $status = $this->turnstileGateService->verifyToken(
            $request,
            AuthPageTurnstileGateService::SCOPE_CLIENT,
            (string) $request->validated('token')
        );

        return $this->success($status, '人机验证已通过');
    }

    public function updateProfile(UpdateProfileRequest $request)
    {
        $data = $request->validated();

        $freshUser = $this->authService->updateClientProfile(
            $request->user(),
            $data,
            $this->clientOperationContext($request)
        );

        return $this->success([
            'nickname' => $freshUser->nickname,
            'display_name' => $freshUser->display_name,
            'qq' => $freshUser->qq,
        ], '资料更新成功');
    }

    public function alipayAccount(Request $request)
    {
        $user = $request->user();

        return $this->success([
            'real_name' => $user->alipay_real_name,
            'account' => $user->alipay_account,
            'is_bound' => $this->hasBoundAlipayAccount($user),
        ]);
    }

    public function updateAlipayAccount(UpdateAlipayAccountRequest $request)
    {
        $data = $request->validated();

        $user = $request->user();
        $requestIp = (string) $request->ip();
        $account = AccountIdentifier::normalizeAccount((string) ($user->email ?? $user->phone ?? ''));

        // 密码二次确认失败会累积登录风险计数；先按锁定状态拒绝，防止该接口成为
        // 无速率限制的密码爆破预言机（拿到 token 即可高频尝试、凭响应差异还原密码）。
        if ($this->loginRiskControlService->isLoginLocked($account, $requestIp, captchaActive: false)) {
            return $this->error(42900, '登录尝试次数过多，请稍后再试');
        }

        // 提现账户改绑必须登录密码二次确认，防止登录态被滥用直接改绑提现账户；
        // 非 bcrypt 历史迁移密码直接拒绝，避免 Hash::check 抛 RuntimeException 造成 500。
        $storedPassword = (string) ($user->password ?? '');
        if (! $this->isBcryptHash($storedPassword) || ! Hash::check((string) $data['password'], $storedPassword)) {
            $this->loginRiskControlService->recordFailedAttempt($account, $requestIp);

            return $this->error(42200, '登录密码错误');
        }

        // 密码已确认：解除该账号密码通道的失败计数，避免后续验证码校验失败把已确认密码的用户连带锁定。
        $this->loginRiskControlService->clearSuccessfulLogin($account, $requestIp);

        $phone = trim((string) $data['account']);
        $verified = $this->codeService->verifyPhoneCode($user->id, $phone, (string) $data['code'], 'alipay_account');

        if (! $verified) {
            return $this->error(42200, '短信验证码错误或已过期');
        }

        $freshUser = $this->authService->updateClientAlipayAccount(
            $user,
            [
                'real_name' => (string) $data['real_name'],
                'account' => $phone,
            ],
            $this->clientOperationContext($request)
        );

        return $this->success([
            'real_name' => $freshUser->alipay_real_name,
            'account' => $freshUser->alipay_account,
            'is_bound' => $this->hasBoundAlipayAccount($freshUser),
        ], '支付宝资料保存成功');
    }

    public function notificationPreferences(Request $request)
    {
        $user = $request->user();

        return $this->success([
            'login_notify' => (int) (($user->login_notify ?? null) ?? $user->login_email_alert),
            'login_location_alert' => (int) ($user->login_location_alert ?? 1),
            'password_change_alert' => (int) ($user->password_change_alert ?? 1),
            'phone_change_alert' => (int) ($user->phone_change_alert ?? 1),
            'email_change_alert' => (int) ($user->email_change_alert ?? 1),
            'marketing_alert' => (int) ($user->marketing_alert ?? 0),
        ]);
    }

    public function updateNotificationPreferences(UpdateNotificationPreferencesRequest $request)
    {
        $data = $request->validated();

        $freshUser = $this->authService->updateClientNotificationPreferences(
            $request->user(),
            $data,
            $this->clientOperationContext($request)
        );

        return $this->success([
            'login_notify' => (int) (($freshUser->login_notify ?? null) ?? $freshUser->login_email_alert),
            'login_location_alert' => (int) ($freshUser->login_location_alert ?? 1),
            'password_change_alert' => (int) ($freshUser->password_change_alert ?? 1),
            'phone_change_alert' => (int) ($freshUser->phone_change_alert ?? 1),
            'email_change_alert' => (int) ($freshUser->email_change_alert ?? 1),
            'marketing_alert' => (int) ($freshUser->marketing_alert ?? 0),
        ], '通知设置更新成功');
    }

    public function updatePhone(UpdatePhoneRequest $request)
    {
        $data = $request->validated();

        $user = $request->user();
        $phone = (string) $data['phone'];
        $oldPhone = trim((string) ($user->phone ?? ''));

        $this->authService->verifyClientContactChange(
            user: $user,
            channel: 'phone',
            oldValue: $oldPhone,
            password: isset($data['password']) ? (string) $data['password'] : null,
            twoFactorCode: isset($data['two_factor_code']) ? (string) $data['two_factor_code'] : null,
            recoveryCode: isset($data['recovery_code']) ? (string) $data['recovery_code'] : null,
            oldCode: isset($data['old_code']) ? (string) $data['old_code'] : null,
            ip: (string) $request->ip(),
            twoFactorService: $this->twoFactorService,
        );

        $newPhonePurpose = $oldPhone !== '' ? 'change_phone' : 'bind_phone';
        $verified = $this->codeService->verifyPhoneCode($user->id, $phone, (string) $data['code'], $newPhonePurpose);
        if (! $verified) {
            return $this->error(42200, '短信验证码错误或已过期');
        }

        $freshUser = $this->authService->updateClientPhone(
            $user,
            $phone,
            $this->clientOperationContext($request)
        );

        return $this->success([
            'phone' => $freshUser->phone,
        ], '手机号修改成功');
    }

    public function sendPhoneCode(SendPhoneCodeRequest $request)
    {
        $data = $request->validated();
        $phone = (string) $data['phone'];
        $purpose = VerificationCodeService::normalizePurpose((string) ($data['purpose'] ?? ''));

        if ($response = $this->ensureCaptchaVerified($request, CaptchaPolicyService::SCENE_PHONE_CODE, $purpose)) {
            return $response;
        }

        if ($purpose === 'login' || $purpose === 'reset_password') {
            return $this->sendAnonymousLoginCode($request, 'sms', $phone, $purpose);
        }

        // 旧手机 / Passkey Step-Up 验证场景：目标必须是当前账号已绑定的手机，防止向任意号码发码
        if (in_array($purpose, ['verify_bound_phone', 'passkey_step_up'], true)) {
            $currentUser = $this->resolveAuthenticatedClient($request);
            $currentPhone = $currentUser instanceof User ? trim((string) ($currentUser->phone ?? '')) : '';
            if ($currentPhone === '' || $currentPhone !== $phone) {
                return $this->error(42200, '目标手机号与当前绑定不一致');
            }
        } elseif ($purpose === 'register') {
            $this->ffraudReputationService->assertRegistrationAllowed(
                (string) $request->ip(),
                null,
                'register_phone_code'
            );
        }

        $userId = $this->resolveCodeOwnerId($request);
        $code = (string) random_int(100000, 999999);
        $ip = $request->ip();

        if ($response = $this->ensureMessageRateLimitPassed('sms', $phone, $ip)) {
            return $response;
        }

        try {
            $this->smsService->sendVerifyCode($phone, $code, [
                'purpose' => (string) ($data['purpose'] ?? 'generic'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('短信验证码发送失败', ['exception' => $exception::class]);

            if ($exception instanceof BusinessException && trim($exception->getMessage()) !== '') {
                $message = MessageLog::redactVerificationText($exception->getMessage(), $code);

                return $this->error(42200, $message);
            }

            return $this->error(42200, '短信服务暂不可用，请稍后重试');
        }

        $this->messageRateLimitService->hit('sms', $phone, $ip);
        $this->codeService->storePhoneCode($userId, $phone, $code, purpose: $purpose);

        return $this->success(null, '短信验证码已发送');
    }

    public function updateEmail(UpdateEmailRequest $request)
    {
        $data = $request->validated();

        $user = $request->user();
        $email = (string) $data['email'];
        $oldEmail = trim((string) ($user->email ?? ''));

        $this->emailPolicyService->assertNewEmailAllowed($email, (string) $request->ip(), (int) $user->id);

        $this->authService->verifyClientContactChange(
            user: $user,
            channel: 'email',
            oldValue: $oldEmail,
            password: isset($data['password']) ? (string) $data['password'] : null,
            twoFactorCode: isset($data['two_factor_code']) ? (string) $data['two_factor_code'] : null,
            recoveryCode: isset($data['recovery_code']) ? (string) $data['recovery_code'] : null,
            oldCode: isset($data['old_code']) ? (string) $data['old_code'] : null,
            ip: (string) $request->ip(),
            twoFactorService: $this->twoFactorService,
        );

        $verified = $this->codeService->verifyEmailCode($user->id, $email, (string) $data['code'], 'change_email');
        if (! $verified) {
            return $this->error(42200, '邮箱验证码错误或已过期');
        }

        $freshUser = $this->authService->updateClientEmail(
            $user,
            $email,
            $this->clientOperationContext($request)
        );

        return $this->success([
            'email' => $freshUser->email,
        ], '邮箱修改成功');
    }

    public function sendEmailCode(SendEmailCodeRequest $request)
    {
        $data = $request->validated();
        $email = (string) $data['email'];
        $purpose = VerificationCodeService::normalizePurpose((string) ($data['purpose'] ?? ''));

        if ($response = $this->ensureCaptchaVerified($request, CaptchaPolicyService::SCENE_EMAIL_CODE, $purpose)) {
            return $response;
        }

        if ($purpose === 'login') {
            return $this->sendAnonymousLoginCode($request, 'email', $email, 'login');
        }

        // 找回密码场景：仅校验邮箱黑名单，不校验注册域名白名单/已注册去重，并走匿名统一响应防止 Gmail 状态枚举。
        if ($purpose === 'reset_password') {
            $this->emailPolicyService->assertNotBanned($email, (string) $request->ip());

            return $this->sendAnonymousLoginCode($request, 'email', $email, 'reset_password');
        }

        // 旧邮箱 / Passkey Step-Up 验证场景：只校验黑名单，不以新注册白名单拦截存量老邮箱，且必须与当前绑定邮箱一致
        if (in_array($purpose, ['verify_bound_email', 'passkey_step_up'], true)) {
            $this->emailPolicyService->assertNotBanned($email, (string) $request->ip());
            $currentUser = $this->resolveAuthenticatedClient($request);
            $currentEmail = $currentUser instanceof User ? trim((string) ($currentUser->email ?? '')) : '';
            if ($currentEmail === '' || $currentEmail !== $email) {
                return $this->error(42200, '目标邮箱与当前绑定不一致');
            }
        } else {
            $currentUser = $this->resolveAuthenticatedClient($request);
            $this->emailPolicyService->assertNewEmailAllowed(
                $email,
                (string) $request->ip(),
                $currentUser instanceof User ? (int) $currentUser->id : null
            );

            if ($purpose === 'register') {
                $this->ffraudReputationService->assertRegistrationAllowed(
                    (string) $request->ip(),
                    $email,
                    'register_email_code'
                );
            }
        }

        $userId = $this->resolveCodeOwnerId($request);
        $code = (string) random_int(100000, 999999);
        $ip = $request->ip();

        if ($response = $this->ensureMessageRateLimitPassed('email', $email, $ip)) {
            return $response;
        }

        try {
            $this->notificationService->sendEmailCode($email, $code);
        } catch (\Throwable $exception) {
            Log::warning('邮箱验证码发送失败', ['exception' => $exception::class]);

            return $this->error(42200, '邮件服务暂不可用，请稍后重试');
        }

        $this->messageRateLimitService->hit('email', $email, $ip);
        $this->codeService->storeEmailCode($userId, $email, $code, purpose: $purpose);

        return $this->success(null, '邮箱验证码已发送');
    }

    private function sendAnonymousLoginCode(Request $request, string $channel, string $target, string $purpose = 'login')
    {
        $ip = $request->ip();
        if ($response = $this->ensureMessageRateLimitPassed($channel, $target, $ip)) {
            return $response;
        }
        // 未注册和禁用账号也计入同一限流，避免通过响应或配额探测账号。
        $this->messageRateLimitService->hit($channel, $target, $ip);
        SendLoginVerificationCodeJob::dispatch(
            $channel,
            $target,
            $this->resolveCodeOwnerId($request),
            $purpose
        )->afterResponse();

        return $this->success(null, '如账号可用，验证码将发送至对应联系方式');
    }

    public function resetPassword(ResetPasswordRequest $request)
    {
        $data = $request->validated();

        $accountType = AccountIdentifier::detectType((string) $data['account']);
        $account = AccountIdentifier::normalizeAccount((string) $data['account']);

        if ($accountType === 'email') {
            $this->emailPolicyService->assertNotBanned($account, (string) $request->ip());
        }

        // 这里刻意不再做人机验证：重置密码必须先取得邮箱/短信验证码，而发码入口
        // （sendEmailCode / sendPhoneCode）已经过了人机验证。验证码本身即持有性证明，
        // 终态接口重复验一次只是叠加摩擦，不带来额外防护。
        //
        // 但「发码入口已受保护」这个前提依赖场景开关。scene_email_code / scene_phone_code
        // 被关掉时，这条链路会同时失去人机验证与失败计数，对 6 位验证码的爆破只剩
        // VerificationCodeService 的尝试次数在挡。因此与 login / loginByCode 同口径：
        // 对应发码场景未受保护时启用兜底锁定。
        $codeCaptchaActive = $this->captchaPolicyService->requiresCaptcha(
            $accountType === 'phone'
                ? CaptchaPolicyService::SCENE_PHONE_CODE
                : CaptchaPolicyService::SCENE_EMAIL_CODE
        );

        // 与 loginByCode 一致地走验证码通道的作用域，避免与密码通道互相误锁
        if ($this->loginRiskControlService->isLoginLocked(
            $account,
            (string) $request->ip(),
            false,
            LoginRiskControlService::SCOPE_CLIENT_CODE,
            captchaActive: $codeCaptchaActive
        )) {
            return $this->error(42900, '尝试次数过多，请稍后再试');
        }

        // 先校验验证码再解析用户，未注册与验证码错误统一文案并保持时序一致
        $verified = $accountType === 'phone'
            ? $this->codeService->verifyPhoneCode('guest', $account, (string) $data['code'], 'reset_password')
            : $this->codeService->verifyEmailCode('guest', $account, (string) $data['code'], 'reset_password');

        $user = $this->authService->findClientByAccount($accountType, $account);

        if (! $verified && $user) {
            $verified = $accountType === 'phone'
                ? $this->codeService->verifyPhoneCode((int) $user->id, $account, (string) $data['code'], 'reset_password')
                : $this->codeService->verifyEmailCode((int) $user->id, $account, (string) $data['code'], 'reset_password');
        }

        if (! $verified || ! $user) {
            // 必须记账，否则上面的 isLoginLocked 永远等不到计数、兜底锁形同虚设
            $this->loginRiskControlService->recordFailedAttempt(
                $account,
                (string) $request->ip(),
                LoginRiskControlService::SCOPE_CLIENT_CODE
            );

            return $this->error(42200, '账号或验证码错误');
        }

        if (trim((string) ($user->email ?? '')) !== '') {
            $this->emailPolicyService->assertNotBanned((string) $user->email, (string) $request->ip());
        }

        $this->loginRiskControlService->clearSuccessfulLogin(
            $account,
            (string) $request->ip(),
            LoginRiskControlService::SCOPE_CLIENT_CODE
        );

        $this->authService->resetClientPassword($user, (string) $data['password']);

        return $this->success(null, '密码重置成功');
    }

    public function updatePassword(UpdatePasswordRequest $request)
    {
        $data = $request->validated();

        $this->authService->updateClientPassword(
            $request->user(),
            (string) $data['oldPassword'],
            (string) $data['newPassword'],
            array_merge($this->clientOperationContext($request), [
                'revoke_passkeys' => $request->boolean('revoke_passkeys', false),
            ]),
        );

        return $this->success(null, '密码修改成功');
    }

    private function clientOperationContext(Request $request): array
    {
        return [
            'ip_address' => (string) $request->ip(),
            'user_agent' => (string) ($request->userAgent() ?? ''),
            'trace_id' => (string) $request->header('X-Request-Id', ''),
        ];
    }

    private function resolveAuthenticatedClient(Request $request): ?User
    {
        $user = $request->user('sanctum');
        if ($user instanceof User && ForbidAdminImpersonationMutation::isImpersonation($user->currentAccessToken())) {
            throw new BusinessException('代登录会话禁止发送账号验证码', 40300, 403);
        }
        if (! $user instanceof User) {
            return null;
        }

        if ((int) $user->status !== 1) {
            return null;
        }

        if ($user->trashed()) {
            return null;
        }

        return $user;
    }

    private function resolveCodeOwnerId(Request $request): int|string
    {
        $user = $this->resolveAuthenticatedClient($request);
        if ($user instanceof User) {
            return (int) $user->id;
        }

        return 'guest';
    }

    private function isBcryptHash(string $stored): bool
    {
        return str_starts_with($stored, '$2y$')
            || str_starts_with($stored, '$2a$')
            || str_starts_with($stored, '$2b$');
    }

    private function hasBoundAlipayAccount(User $user): bool
    {
        return trim((string) $user->alipay_real_name) !== ''
            && trim((string) $user->alipay_account) !== '';
    }

    /**
     * 按场景开关校验人机验证。
     *
     * 返回 null 表示放行（该场景开关未开、插件未启用，或验证已通过）；
     * 否则返回错误响应，调用方直接 return 即可。
     *
     * 响应固定带 captcha_required=true：能走到错误分支说明该场景确实要求了验证，
     * 前端可据此唤起验证组件后重试。
     */
    private function ensureCaptchaVerified(Request $request, string $scene, ?string $purpose = null)
    {
        if (! $this->captchaPolicyService->requiresCaptcha($scene)) {
            return null;
        }

        $result = $this->geeTestService->verify($request->input('captcha'), (string) $request->ip(), $scene, $purpose);

        if (! ($result['ok'] ?? false)) {
            return $this->error(
                CaptchaPolicyService::VERIFY_FAILED_ERROR_CODE,
                $result['message'] ?? '行为验证未通过，请重试',
                ['captcha_required' => true]
            );
        }

        return null;
    }

    private function ensureMessageRateLimitPassed(string $channel, string $target, ?string $ip)
    {
        $result = $this->messageRateLimitService->check($channel, $target, $ip);

        if (! ($result['ok'] ?? false)) {
            return $this->error(42200, $result['message'] ?? '发送过于频繁，请稍后重试');
        }

        return null;
    }

    private function maskIdCard(string $idCard): string
    {
        if ($idCard === '') {
            return '';
        }

        $length = mb_strlen($idCard);
        if ($length <= 8) {
            return $idCard;
        }

        return mb_substr($idCard, 0, 1).str_repeat('*', max($length - 2, 1)).mb_substr($idCard, -1);
    }
}
