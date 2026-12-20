<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Security;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\SecurityIpBlock;
use Illuminate\Validation\Rule;

class ListIpBlocksRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return array_merge($this->paginationRules(100), [
            'per_page' => ['prohibited'],
            'keyword' => ['nullable', 'string', 'max:64'],
            'match_type' => [
                'nullable',
                'string',
                Rule::in([
                    SecurityIpBlock::TYPE_IP,
                    SecurityIpBlock::TYPE_CIDR,
                ]),
            ],
        ]);
    }

    public function pageNumber(): int
    {
        return max((int) ($this->validated('page') ?? 1), 1);
    }

    public function pageSize(): int
    {
        return $this->perPage(20, 100);
    }
}
