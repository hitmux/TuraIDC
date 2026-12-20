<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OpenApi;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\ApiKey;
use Illuminate\Validation\Rule;

class ListOpenApiKeysRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return array_merge($this->paginationRules(100), [
            'per_page' => ['prohibited'],
            'keyword' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in([ApiKey::STATUS_ENABLED, ApiKey::STATUS_DISABLED])],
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
