<?php

declare(strict_types=1);

namespace App\Services\Upstream\Support;

final class UpstreamRequestDeadline
{
    private readonly int $expiresAt;

    public function __construct(int $budgetMilliseconds)
    {
        $this->expiresAt = hrtime(true) + $budgetMilliseconds * 1_000_000;
    }

    /** @phpstan-impure */
    public function remainingMilliseconds(): int
    {
        return max(0, intdiv($this->expiresAt - hrtime(true), 1_000_000));
    }
}
