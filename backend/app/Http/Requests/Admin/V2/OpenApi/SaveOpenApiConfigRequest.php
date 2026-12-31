<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OpenApi;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class SaveOpenApiConfigRequest extends AdminFormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['enabled', 'require_phone', 'require_verified', 'debug_enabled'] as $key) {
            $value = $this->input($key);
            if ($value === 'true' || $value === 'false') {
                $this->merge([$key => $value === 'true']);
            }
        }
    }

    public function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],
            'require_phone' => ['sometimes', 'boolean'],
            'require_verified' => ['sometimes', 'boolean'],
            'debug_enabled' => ['sometimes', 'boolean'],
            'max_keys_per_user' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'rate_limit' => ['sometimes', 'integer', 'min:1', 'max:3600'],
            'write_rate_limit' => ['sometimes', 'integer', 'min:1', 'max:3600'],
            'usage_log_retention_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
        ];
    }
}
