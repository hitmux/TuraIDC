<?php

declare(strict_types=1);

namespace App\Contracts\Addons;

interface AutoRefundSettlementRecovery
{
    public function recoverSettlements(?int $applicationId, bool $apply): array;
}
