<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 客户端 Passkey 安全操作（下发注册挑战 / 删除凭证）Step-Up 请求校验。
 *
 * 与管理端强制密码不同，客户端支持多种强因子以防纯 OAuth / 无密码用户死锁：
 * - 当前登录密码（开启 2FA 时叠加 TOTP / 恢复码）；
 * - TOTP 验证码或恢复码（已开启 2FA 时）；
 * - 已绑定邮箱 / 手机验证码（开启 2FA 时叠加 TOTP / 恢复码）；
 * - 已有 Passkey 的 WebAuthn assertion 或一次性 step_up_token。
 */
class ClientPasskeyStepUpRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [
            'password' => (string) $this->input('password', ''),
            'code' => trim((string) $this->input('code', '')),
            'recovery_code' => trim((string) $this->input('recovery_code', '')),
            'email_code' => trim((string) $this->input('email_code', '')),
            'phone_code' => trim((string) $this->input('phone_code', '')),
            'step_up_token' => trim((string) $this->input('step_up_token', '')),
        ];

        $assertion = $this->input('passkey_assertion');
        if (is_array($assertion)) {
            $merge['passkey_assertion'] = [
                'challenge_token' => trim((string) ($assertion['challenge_token'] ?? '')),
                'credential_id' => trim((string) ($assertion['credential_id'] ?? '')),
                'client_data_json' => trim((string) ($assertion['client_data_json'] ?? '')),
                'authenticator_data' => trim((string) ($assertion['authenticator_data'] ?? '')),
                'signature' => trim((string) ($assertion['signature'] ?? '')),
            ];
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['nullable', 'string', 'max:128'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
            'email_code' => ['nullable', 'string', 'max:16'],
            'phone_code' => ['nullable', 'string', 'max:16'],
            'step_up_token' => ['nullable', 'string', 'max:128'],
            'passkey_assertion' => ['nullable', 'array'],
            'passkey_assertion.challenge_token' => ['required_with:passkey_assertion', 'string', 'max:128'],
            'passkey_assertion.credential_id' => ['required_with:passkey_assertion', 'string', 'max:512'],
            'passkey_assertion.client_data_json' => ['required_with:passkey_assertion', 'string', 'max:4096'],
            'passkey_assertion.authenticator_data' => ['required_with:passkey_assertion', 'string', 'max:4096'],
            'passkey_assertion.signature' => ['required_with:passkey_assertion', 'string', 'max:2048'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stepUpPayload(): array
    {
        $validated = $this->validated();

        return [
            'password' => (string) ($validated['password'] ?? ''),
            'code' => ($validated['code'] ?? '') !== '' ? (string) $validated['code'] : null,
            'recovery_code' => ($validated['recovery_code'] ?? '') !== '' ? (string) $validated['recovery_code'] : null,
            'email_code' => ($validated['email_code'] ?? '') !== '' ? (string) $validated['email_code'] : null,
            'phone_code' => ($validated['phone_code'] ?? '') !== '' ? (string) $validated['phone_code'] : null,
            'step_up_token' => ($validated['step_up_token'] ?? '') !== '' ? (string) $validated['step_up_token'] : null,
            'passkey_assertion' => is_array($validated['passkey_assertion'] ?? null) ? $validated['passkey_assertion'] : null,
        ];
    }
}
