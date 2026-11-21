<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;
use App\Services\Upstream\Support\UpstreamRequestDeadline;

interface ProvidesBoundedCustomModulePage
{
    public function login(Supplier $supplier): string;

    /**
     * 沿用调用方已取得的会话，DNS 与 HTTP 全程共享截止时间。
     * 驱动没有备用内容端点时，收到 fallback 请求应直接返回空串。
     */
    public function fetchCustomModulePageWithin(
        Supplier $supplier,
        int $hostId,
        string $moduleKey,
        string $jwt,
        UpstreamRequestDeadline $deadline,
        bool $fallback = false,
    ): string;
}
