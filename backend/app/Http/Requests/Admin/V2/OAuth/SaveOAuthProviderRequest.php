<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OAuth;

use App\Exceptions\BusinessException;
use App\Models\OAuthProvider;
use App\Support\OutboundEndpointPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveOAuthProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = $this->route('provider');
        $id = is_object($id) ? (int) $id->id : (int) $id;

        return [
            'code' => [
                'required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9_-]*$/',
                // code 会写进 user_social_bindings.provider（varchar(32)），改了会让已绑定的账号变孤儿
                Rule::unique('oauth_providers', 'code')->ignore($id),
            ],
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', 'string', Rule::in(OAuthProvider::DRIVERS)],
            'enabled' => ['nullable', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:255'],
            // 留空表示「不修改既有密钥」；填写时按新值覆盖
            'client_secret' => ['nullable', 'string', 'max:255'],
            'auth_url' => ['nullable', 'string', 'max:500', 'url'],
            'token_url' => ['nullable', 'string', 'max:500', 'url'],
            'userinfo_url' => ['nullable', 'string', 'max:500', 'url'],
            'scopes' => ['nullable', 'string', 'max:255'],
            'issuer' => ['nullable', 'string', 'max:500', 'url'],
            'auto_register' => ['nullable', 'boolean'],
            'email_claim_enabled' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'icon' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * 写入端即校验所有 OAuth/OIDC 端点必须符合 OutboundEndpointPolicy（强制 HTTPS、阻断私网/回环/元数据地址），
     * 运行时发起出站请求前仍会再次校验与连接层 IP Pinning，形成双层 SSRF 防护。
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (['auth_url', 'token_url', 'userinfo_url', 'issuer'] as $field) {
                    if ($validator->errors()->has($field)) {
                        continue;
                    }

                    $value = trim((string) $this->input($field, ''));
                    if ($value === '') {
                        continue;
                    }

                    try {
                        OutboundEndpointPolicy::validate($value, httpsOnly: true);
                    } catch (BusinessException $exception) {
                        $validator->errors()->add($field, $exception->getMessage());
                    }
                }
            },
        ];
    }
}
