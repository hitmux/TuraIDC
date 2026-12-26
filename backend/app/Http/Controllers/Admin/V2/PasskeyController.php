<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\V2\Passkey\PasskeyDestroyRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginOptionsRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyRegisterOptionsRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyRegisterRequest;
use App\Http\Resources\Admin\V2\AdminAuthSessionResource;
use App\Models\AdminUser;
use App\Models\UserTwoFactor;
use App\Services\Admin\Rbac\AdminStaffService;
use App\Services\Auth\AuthService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use App\Support\OptionalFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端 Passkey（WebAuthn）。
 *
 * 与 TwoFactorController 同层同口径：
 * - 自助管理（列表 / 添加 / 删除）挂在登录态下，不挂权限——任何管理员都
 *   能管自己的账号安全，与「改密码」一样属于个人设置。
 * - 登录入口免鉴权（此时还没有 token），challenge 一次性 + 限流。
 *
 * 登录语义：Passkey 断言通过即为完整认证（私钥 + 用户验证本身就是强因子），
 * 直接签发会话（浏览器请求自动下发 HttpOnly Cookie）；已开 TOTP 的管理员仍可用「密码 + 验证码」登录，两条路并存。
 */
final class PasskeyController extends Controller
{
    public function __construct(
        private readonly WebAuthnService $webAuthn,
        private readonly AuthService $authService,
        private readonly BrowserSessionService $browserSessions,
        private readonly TwoFactorService $twoFactorService,
        private readonly AdminStaffService $adminStaffService,
    ) {}

    /** 当前管理员的 Passkey 列表 */
    public function index(Request $request): JsonResponse
    {
        $admin = $this->currentAdmin($request);

        return $this->success([
            'items' => $this->webAuthn->listCredentials(UserTwoFactor::TYPE_ADMIN, (int) $admin->id),
        ]);
    }

    /** 添加 Passkey 第一步：完成 step-up 后下发注册挑战 */
    public function registerOptions(PasskeyRegisterOptionsRequest $request): JsonResponse
    {
        $admin = $this->currentAdmin($request);

        $this->twoFactorService->verifyStepUp(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $admin->id,
            password: $request->password(),
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
            requireSecondFactorOnlyWhenEnabled: true,
        );

        return $this->success(
            $this->webAuthn->createRegistrationOptions(
                UserTwoFactor::TYPE_ADMIN,
                (int) $admin->id,
                (string) $admin->username,
                (string) ($admin->nickname ?? ''),
                $request->userAgent(),
                stepUpVerified: true,
            )
        );
    }

    /** 添加 Passkey 第二步：校验 step-up 标记与 attestation 并落库 */
    public function register(PasskeyRegisterRequest $request): JsonResponse
    {
        $admin = $this->currentAdmin($request);
        $validated = $request->validated();

        $credential = $this->webAuthn->register(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            [
                'challenge_token' => (string) $validated['challenge_token'],
                'client_data_json' => (string) $validated['client_data_json'],
                'attestation_object' => (string) $validated['attestation_object'],
                'label' => $validated['label'] ?? null,
                'transports' => (array) ($validated['transports'] ?? []),
            ],
            $request->userAgent(),
            requireStepUp: true,
        );

        return $this->success([
            'credential' => [
                'id' => (int) $credential->id,
                'label' => (string) $credential->label,
                'created_at' => $credential->created_at?->toIso8601String(),
            ],
        ], 'Passkey 已添加');
    }

    /** 删除自己的某个 Passkey（需完成 step-up 校验） */
    public function destroy(PasskeyDestroyRequest $request, int $credential): JsonResponse
    {
        $admin = $this->currentAdmin($request);

        $this->twoFactorService->verifyStepUp(
            userType: UserTwoFactor::TYPE_ADMIN,
            userId: (int) $admin->id,
            password: $request->password(),
            code: $request->code(),
            recoveryCode: $request->recoveryCode(),
            ip: (string) $request->ip(),
            requireSecondFactorOnlyWhenEnabled: true,
        );

        $this->webAuthn->deleteCredential(UserTwoFactor::TYPE_ADMIN, (int) $admin->id, $credential);

        return $this->success(null, 'Passkey 已删除');
    }

    /** 无密码登录第一步：按账号名下发 allowCredentials 挑战（免鉴权） */
    public function loginOptions(PasskeyLoginOptionsRequest $request): JsonResponse
    {
        return $this->success(
            $this->webAuthn->createLoginOptions(
                UserTwoFactor::TYPE_ADMIN,
                (string) $request->validated()['username'],
                $request->userAgent(),
            )
        );
    }

    /** 无密码登录第二步：校验断言并签发正式会话（免鉴权） */
    public function login(PasskeyLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $credential = $this->webAuthn->verifyLogin(UserTwoFactor::TYPE_ADMIN, [
            'challenge_token' => (string) $validated['challenge_token'],
            'credential_id' => (string) $validated['credential_id'],
            'client_data_json' => (string) $validated['client_data_json'],
            'authenticator_data' => (string) $validated['authenticator_data'],
            'signature' => (string) $validated['signature'],
        ], $request->userAgent());

        $result = $this->authService->adminLoginWithPasskey((int) $credential->user_id, (string) $request->ip());

        // 与 /login 成功时同构：管理端前端只认 token + admin（+ features），浏览器会话自动转为 HttpOnly Cookie
        $response = $this->success([
            ...AdminAuthSessionResource::make($result)->resolve(),
            'features' => OptionalFeature::map(),
        ], '登录成功');

        return $this->browserSessions->attachLoginResponse($request, $response, 'admin');
    }

    /** 管理员撤销指定员工的全部 Passkey（权限 staff.manage） */
    public function revokeStaff(Request $request, AdminUser $staff): JsonResponse
    {
        $revokedCount = $this->adminStaffService->revokeStaffPasskeys(
            $staff,
            $this->currentAdmin($request),
            (string) $request->ip(),
        );

        return $this->success([
            'passkeys_revoked' => $revokedCount,
        ], '已撤销该管理员的全部 Passkey，其登录状态已全部失效');
    }

    private function currentAdmin(Request $request): AdminUser
    {
        /** @var AdminUser $admin */
        $admin = $request->user();

        return $admin;
    }
}
