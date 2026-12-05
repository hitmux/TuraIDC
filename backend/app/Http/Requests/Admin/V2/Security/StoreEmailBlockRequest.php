<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Security;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\SecurityEmailBlock;
use App\Support\TextSanitizer;
use Illuminate\Validation\Rule;

class StoreEmailBlockRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'target' => ['required_without:targets', 'string', 'max:191'],
            'targets' => ['required_without:target', 'array', 'min:1', 'max:200'],
            'targets.*' => ['string', 'max:191'],
            'match_type' => [
                'sometimes',
                'string',
                Rule::in([
                    SecurityEmailBlock::TYPE_EXACT,
                    SecurityEmailBlock::TYPE_CANONICAL,
                    SecurityEmailBlock::TYPE_DOMAIN,
                ]),
            ],
            'reason' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'enforce_existing_users' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<string>
     */
    public function resolvedTargets(): array
    {
        $targets = [];
        if ($this->filled('target')) {
            $targets[] = trim((string) $this->validated('target'));
        }
        foreach ((array) $this->validated('targets', []) as $item) {
            $cleaned = trim((string) $item);
            if ($cleaned !== '') {
                $targets[] = $cleaned;
            }
        }

        return array_values(array_unique($targets));
    }

    public function cleanReason(): string
    {
        return TextSanitizer::clean((string) ($this->validated('reason') ?? ''));
    }
}
