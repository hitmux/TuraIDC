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
            'ffraud_enabled' => ['sometimes', 'boolean'],
            'ffraud_api_key' => ['sometimes', 'nullable', 'string', 'max:256'],
            'ffraud_clear_api_key' => ['sometimes', 'boolean'],
            'ffraud_check_ip' => ['sometimes', 'boolean'],
            'ffraud_check_email' => ['sometimes', 'boolean'],
            'ffraud_fail_mode' => ['sometimes', 'string', 'in:open,closed'],
            'ffraud_timeout_seconds' => ['sometimes', 'integer', 'min:2', 'max:15'],
            'ffraud_ip_max_fraud_score' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'ffraud_ip_block_tor' => ['sometimes', 'boolean'],
            'ffraud_ip_block_proxy' => ['sometimes', 'boolean'],
            'ffraud_ip_block_vpn' => ['sometimes', 'boolean'],
            'ffraud_ip_block_hosting' => ['sometimes', 'boolean'],
            'ffraud_ip_block_abuser' => ['sometimes', 'boolean'],
            'ffraud_email_block_disposable' => ['sometimes', 'boolean'],
            'ffraud_email_block_alias' => ['sometimes', 'boolean'],
            'ffraud_email_block_spammer' => ['sometimes', 'boolean'],
            'ffraud_email_block_role' => ['sometimes', 'boolean'],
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
