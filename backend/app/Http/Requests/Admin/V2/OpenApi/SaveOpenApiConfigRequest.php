<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OpenApi;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class SaveOpenApiConfigRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'in:0,1,true,false'],
            'require_phone' => ['sometimes', 'in:0,1,true,false'],
            'require_verified' => ['sometimes', 'in:0,1,true,false'],
            'max_keys_per_user' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'rate_limit' => ['sometimes', 'integer', 'min:1', 'max:3600'],
            'write_rate_limit' => ['sometimes', 'integer', 'min:1', 'max:3600'],
            'usage_log_retention_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
        ];
    }
}
