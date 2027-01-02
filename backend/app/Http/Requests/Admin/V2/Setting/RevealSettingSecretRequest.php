<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Setting;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\AdminUser;
use App\Services\System\SettingService;

class RevealSettingSecretRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        $operator = $this->user();
        app(SettingService::class)->assertGenericGroupAuthorized(
            $this->groupKey(),
            SettingService::GENERIC_OPERATION_SECRET,
            $operator instanceof AdminUser ? $operator : null,
        );

        return true;
    }

    public function rules(): array
    {
        return [
            'per_page' => ['prohibited'],
            'pageSize' => ['prohibited'],
        ];
    }

    public function groupKey(): string
    {
        return trim((string) $this->route('group', ''));
    }

    public function secretKey(): string
    {
        return trim((string) $this->route('key', ''));
    }
}
