<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\CouponProductGroup;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class BatchCouponProductGroupProductsRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'groups' => ['nullable', 'array', 'max:200'],
            'groups.*.id' => ['required', 'integer', 'min:1'],
            'groups.*.level' => ['required', 'integer', Rule::in([1, 2, 3])],
            'per_page' => ['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return [
            'groups' => '分组列表',
            'groups.*.id' => '分组 ID',
            'groups.*.level' => '分组层级',
            'per_page' => '旧分页参数',
        ];
    }

    /**
     * @return list<array{id: int, level: int}>
     */
    public function resolvedGroups(): array
    {
        return array_values(array_map(static fn (array $group): array => [
            'id' => (int) ($group['id'] ?? 0),
            'level' => (int) ($group['level'] ?? 0),
        ], (array) ($this->validated('groups') ?? [])));
    }
}
