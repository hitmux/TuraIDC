<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;

/** 上游支持区别于商品目录的结算库存接口。 */
interface ProvidesCheckoutStock
{
    /**
     * @param  list<int>  $productIds
     * @return array<int, int|null> 商品当前可售量，-1 不限量，0 不可售，null 无法确认
     */
    public function fetchCheckoutStocks(Supplier $supplier, array $productIds): array;
}
