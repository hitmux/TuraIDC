<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;

/**
 * 上游认可的续费周期过滤：驱动查询上游实际允许的周期集合，
 * 空列表表示当前无可确认的续费周期，null 表示查询失败或响应不完整。
 */
interface ProvidesRenewableCycleFiltering extends ProvidesRenewal
{
    /**
     * @return list<string>|null
     */
    public function renewableCycles(Supplier $supplier, int $hostId): ?array;
}
