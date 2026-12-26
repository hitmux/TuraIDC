<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TwoFactor;

use App\Http\Requests\Client\V2\Common\ClientFormRequest;

/**
 * 开启两步验证（开始绑定）第一步：要求确认当前登录密码（step-up）。
 *
 * password 规则保持 nullable，让纯 OAuth 无可用密码客户先命中
 * TwoFactorService::setup() 中的「请先设置登录密码后再开启两步验证」提示，
 * 普通账号缺省密码则在服务层统一返回 42200。绝不 trim 密码以免破坏合法字符。
 */
class SetupRequest extends ClientFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function password(): string
    {
        $value = $this->validated()['password'] ?? '';

        return is_string($value) ? $value : '';
    }
}
