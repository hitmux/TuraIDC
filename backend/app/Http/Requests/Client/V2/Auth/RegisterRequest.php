<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\Auth;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use App\Support\AccountIdentifier;
use Closure;

class RegisterRequest extends ClientFormRequest
{
    protected function prepareForValidation(): void
    {
        $rawAccount = $this->input('account');
        if (! is_string($rawAccount) || trim($rawAccount) === '') {
            $rawAccount = $this->input('email') ?? $this->input('phone');
        }

        $account = trim((string) $rawAccount);
        $accountType = AccountIdentifier::detectType($account);

        // 仅保留通过本次验证码核验的主联系方式，丢弃未核验的附带邮箱或手机号，防止未验证联系方式被直接绑定入库
        $email = $accountType === 'email'
            ? AccountIdentifier::normalizeOptionalEmail($account)
            : null;
        $phone = $accountType === 'phone'
            ? AccountIdentifier::normalizeOptionalPhone($account)
            : null;

        $this->merge([
            'account' => $account,
            'email' => $email,
            'phone' => $phone,
        ]);
    }

    public function rules(): array
    {
        return [
            'account' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail) {
                if (AccountIdentifier::detectType((string) $value) === null) {
                    $fail('请输入正确的邮箱或手机号');
                }
            }],
            'code' => 'required|string|size:6',
            'password' => 'required|string|min:8|confirmed',
            'nickname' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:100',
            'phone' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail) {
                if ($value !== null && $value !== '' && AccountIdentifier::detectType((string) $value) !== 'phone') {
                    $fail('请输入正确的手机号');
                }
            }],
            'referral_code' => 'nullable|string|max:24',
            'social_register_intent' => ['sometimes', 'required', 'string', 'size:48', 'alpha_num:ascii'],
            'social_channel' => 'prohibited',
            'social_code' => 'prohibited',
            'social_state' => 'prohibited',
        ];
    }
}
