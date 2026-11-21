<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;
use Closure;

interface ProvidesCheckpointedInvoiceRenewal extends ProvidesInvoiceRenewal
{
    /**
     * 取得原上游账单后、从供应商扣款前，必须成功保存恢复检查点。
     *
     * @param  Closure(int, array): void  $checkpoint
     */
    public function renewServiceInvoiceWithCheckpoint(
        Supplier $supplier,
        int $hostId,
        string $billingCycle,
        Closure $checkpoint,
    ): array;
}
