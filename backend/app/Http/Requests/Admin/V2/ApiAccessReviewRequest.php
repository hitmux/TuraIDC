<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2;

use Illuminate\Foundation\Http\FormRequest;

final class ApiAccessReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approved,rejected,revoked'],
            'version' => ['required', 'integer:strict', 'min:0', 'max:4294967295'],
        ];
    }
}
