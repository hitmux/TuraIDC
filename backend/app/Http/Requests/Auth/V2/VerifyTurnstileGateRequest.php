<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth\V2;

use Illuminate\Foundation\Http\FormRequest;

class VerifyTurnstileGateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $token = $this->input('token')
            ?? $this->input('response')
            ?? $this->input('cf-turnstile-response')
            ?? $this->input('turnstile_token');

        $this->merge([
            'token' => is_string($token) ? trim($token) : '',
        ]);
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:4096'],
        ];
    }

    public function messages(): array
    {
        return [
            'token.required' => '请先完成 Cloudflare Turnstile 人机验证',
            'token.max' => '人机验证凭据格式无效，请重新验证',
        ];
    }
}
