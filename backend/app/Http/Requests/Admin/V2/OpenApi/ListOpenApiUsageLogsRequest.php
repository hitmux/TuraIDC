<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OpenApi;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class ListOpenApiUsageLogsRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return array_merge($this->paginationRules(100), [
            'per_page' => ['prohibited'],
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
