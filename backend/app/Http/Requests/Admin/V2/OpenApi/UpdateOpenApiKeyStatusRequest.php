<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OpenApi;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class UpdateOpenApiKeyStatusRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(['enabled', 'disabled'])],
        ];
    }
}
