<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\User;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class RechargeUserRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'decimal:0,2', 'not_in:0', 'min:-999999', 'max:999999'],
            'remark' => ['required', 'string', 'max:200'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            ...$this->allPaginationRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'amount.decimal' => '调整金额最多保留两位小数',
            'amount.not_in' => '调整金额不能为 0',
            'remark.required' => '请填写操作备注',
            'idempotency_key.required' => '缺少幂等标识，请刷新页面后重试',
        ];
    }

    public function payload(): array
    {
        return $this->safe()->only([
            'amount',
            'remark',
            'idempotency_key',
        ]);
    }
}
