<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\Product;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Support\ProductGroupHierarchyFields;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 优惠券商品树商品精简投影：仅输出节点选品所需的最小字段集。
 *
 * @mixin Product
 */
final class CouponProductGroupTreeProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $displayName = app(ProductDisplayNameResolver::class)->resolveForProduct($this->resource);
        $label = '';
        foreach ([
            $displayName['custom_display_name'],
            $displayName['product_spec_display'],
            $displayName['cpu_memory_display'],
            $displayName['product_display_name'],
            $displayName['combined_display_name'],
            '未配置规格 #'.(int) $this->id,
        ] as $candidate) {
            $trimmed = trim((string) $candidate);
            if ($trimmed !== '') {
                $label = $trimmed;
                break;
            }
        }

        $hierarchyFields = ProductGroupHierarchyFields::fromProduct($this->resource);
        $groupPath = collect([
            (string) ($hierarchyFields['first_product_group_name'] ?? ''),
            (string) ($hierarchyFields['second_product_group_name'] ?? ''),
            (string) ($hierarchyFields['third_product_group_name'] ?? ''),
        ])->filter()->implode(' / ');

        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->id,
            'node_type' => 'product',
            'label' => $label,
            'group_path' => $groupPath,
            'sort_order' => (int) ($this->sort_order ?? 0),
        ];
    }
}
