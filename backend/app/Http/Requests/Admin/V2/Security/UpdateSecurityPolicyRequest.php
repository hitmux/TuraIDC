<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Security;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Support\EmailCanonicalizer;

class UpdateSecurityPolicyRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email_domain_whitelist_enabled' => ['sometimes', 'boolean'],
            'email_domain_whitelist' => ['sometimes', 'array', 'max:200'],
            'email_domain_whitelist.*' => ['string', 'max:191'],
            'email_block_plus_alias' => ['sometimes', 'boolean'],
            'email_block_gmail_dots' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<string>|null
     */
    public function normalizedWhitelistDomains(): ?array
    {
        if (! $this->exists('email_domain_whitelist')) {
            return null;
        }

        $domains = [];
        foreach ((array) $this->validated('email_domain_whitelist', []) as $item) {
            $normalized = EmailCanonicalizer::normalizeDomain(is_scalar($item) ? (string) $item : null);
            if ($normalized !== null) {
                $domains[$normalized] = true;
            }
        }

        return array_keys($domains);
    }
}
