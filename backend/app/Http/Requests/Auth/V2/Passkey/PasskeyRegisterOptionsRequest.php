<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2\Passkey;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 添加 Passkey 第一步：下发注册挑战（要求 step-up 凭据：当前密码，若开启 2FA 则附带验证码或恢复码）。
 */
class PasskeyRegisterOptionsRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'password' => (string) $this->input('password', ''),
            'code' => trim((string) $this->input('code', '')),
            'recovery_code' => trim((string) $this->input('recovery_code', '')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'max:128'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function password(): string
    {
        return (string) ($this->validated()['password'] ?? '');
    }

    public function code(): ?string
    {
        $value = (string) ($this->validated()['code'] ?? '');

        return $value !== '' ? $value : null;
    }

    public function recoveryCode(): ?string
    {
        $value = (string) ($this->validated()['recovery_code'] ?? '');

        return $value !== '' ? $value : null;
    }
}
