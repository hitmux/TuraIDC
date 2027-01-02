<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\V2\Passkey\ClientPasskeyStepUpRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginOptionsRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyLoginRequest;
use App\Http\Requests\Auth\V2\Passkey\PasskeyRegisterRequest;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Models\WebAuthnCredential;
use App\Services\Auth\AuthService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Services\Auth\WebAuthn\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 客户端 Passkey（WebAuthn）。
 *
 * 与 Admin\V2\PasskeyController 同构：请求校验、challenge 一次性、step-up 核验与断言校验
 * 全在 WebAuthnService / AuthService / FormRequest 里，这里只做「取当前身份 → 调服务 → 包响应」。
 *
 * 登录入口免鉴权（此时还没有 token），自助管理挂在登录态下且不限权限——
 * 管自己的账号安全属于个人设置，和改密码同级；添加与删除强制经过 Step-Up 核验。
 */
final class PasskeyController extends Controller
{
    public function __construct(
        private readonly WebAuthnService $webAuthn,
        private readonly AuthService $authService,
        private readonly BrowserSessionService $browserSessions,
        private readonly TwoFactorService $twoFactorService,
    ) {}

    /** 当前客户的 Passkey 列表 */
    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        return $this->success([
            'items' => $this->webAuthn->listCredentials(UserTwoFactor::TYPE_CLIENT, (int) $user->id),
        ]);
    }

    /** Step-Up 二次验证第一步：下发当前客户已有 Passkey 的断言挑战（用于无密码/纯 OAuth 账号增删备用 Passkey） */
    public function stepUpOptions(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        return $this->success(
            $this->webAuthn->createStepUpOptions(
                UserTwoFactor::TYPE_CLIENT,
                (int) $user->id,
                $request->userAgent(),
            )
        );
    }

    /** 添加 Passkey 第一步：完成 step-up 核验后下发注册挑战 */
    public function registerOptions(ClientPasskeyStepUpRequest $request): JsonResponse
    {
        $user = $this->currentUser($request);

        $this->authService->verifyClientPasskeyStepUp(
            user: $user,
            payload: $request->stepUpPayload(),
            ip: (string) $request->ip(),
            userAgent: $request->userAgent(),
            twoFactorService: $this->twoFactorService,
            webAuthnService: $this->webAuthn,
        );

        return $this->success(
            $this->webAuthn->createRegistrationOptions(
                UserTwoFactor::TYPE_CLIENT,
                (int) $user->id,
                (string) ($user->email ?? $user->phone ?? ('user-'.$user->id)),
                (string) ($user->nickname ?? $user->display_name ?? ''),
                $request->userAgent(),
                stepUpVerified: true,
            )
        );
    }

    /** 添加 Passkey 第二步：校验 step-up 标记与 attestation 并落库 */
    public function register(PasskeyRegisterRequest $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $validated = $request->validated();

        $credential = $this->webAuthn->register(
            UserTwoFactor::TYPE_CLIENT,
            (int) $user->id,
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

    /** 删除自己的某个 Passkey（先核验归属存在，再执行 step-up 核验，避免无效 ID 白白消耗一次性凭据） */
    public function destroy(ClientPasskeyStepUpRequest $request, int $credential): JsonResponse
    {
        $user = $this->currentUser($request);

        $exists = WebAuthnCredential::query()
            ->forIdentity(UserTwoFactor::TYPE_CLIENT, (int) $user->id)
            ->whereKey($credential)
            ->exists();
        if (! $exists) {
            throw new BusinessException('Passkey 不存在', 40400, 404);
        }

        $this->authService->verifyClientPasskeyStepUp(
            user: $user,
            payload: $request->stepUpPayload(),
            ip: (string) $request->ip(),
            userAgent: $request->userAgent(),
            twoFactorService: $this->twoFactorService,
            webAuthnService: $this->webAuthn,
        );

        $this->webAuthn->deleteCredential(UserTwoFactor::TYPE_CLIENT, (int) $user->id, $credential);

        return $this->success(null, 'Passkey 已删除');
    }

    /** 无密码登录第一步：按账号（邮箱/手机号）下发 allowCredentials 挑战（免鉴权） */
    public function loginOptions(PasskeyLoginOptionsRequest $request): JsonResponse
    {
        return $this->success(
            $this->webAuthn->createLoginOptions(
                UserTwoFactor::TYPE_CLIENT,
                (string) $request->validated()['username'],
                $request->userAgent(),
            )
        );
    }

    /** 无密码登录第二步：校验断言并签发正式会话（免鉴权） */
    public function login(PasskeyLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $credential = $this->webAuthn->verifyLogin(UserTwoFactor::TYPE_CLIENT, [
            'challenge_token' => (string) $validated['challenge_token'],
            'credential_id' => (string) $validated['credential_id'],
            'client_data_json' => (string) $validated['client_data_json'],
            'authenticator_data' => (string) $validated['authenticator_data'],
            'signature' => (string) $validated['signature'],
        ], $request->userAgent());

        $response = $this->success(
            $this->authService->clientLoginWithPasskey(
                (int) $credential->user_id,
                (string) $request->ip(),
                $request->userAgent(),
            ),
            '登录成功',
        );

        return $this->browserSessions->attachLoginResponse($request, $response, 'client');
    }

    private function currentUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
