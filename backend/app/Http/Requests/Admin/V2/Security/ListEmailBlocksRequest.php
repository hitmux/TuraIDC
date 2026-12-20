<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Security;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\SecurityEmailBlock;
use Illuminate\Validation\Rule;

class ListEmailBlocksRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return array_merge($this->paginationRules(100), [
            'per_page' => ['prohibited'],
            'keyword' => ['nullable', 'string', 'max:191'],
            'match_type' => [
                'nullable',
                'string',
                Rule::in([
                    SecurityEmailBlock::TYPE_EXACT,
                    SecurityEmailBlock::TYPE_CANONICAL,
                    SecurityEmailBlock::TYPE_DOMAIN,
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
