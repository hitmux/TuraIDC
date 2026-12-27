<?php

declare(strict_types=1);

namespace App\Services\Auth\Contracts;

interface LegacyPasswordVerifier
{
    public function verify(#[\SensitiveParameter] string $plaintext, #[\SensitiveParameter] string $stored, bool &$needsPasswordRehash = false): ?bool;
}
