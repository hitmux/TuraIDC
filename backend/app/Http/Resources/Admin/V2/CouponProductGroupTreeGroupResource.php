<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use App\Models\FirstProductGroup;
use App\Models\SecondProductGroup;
use App\Models\ThirdProductGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 优惠券商品树分组精简投影：仅输出前端建树所需的轻量节点字段，控制整树体积避免响应膨胀。
 */
final class CouponProductGroupTreeGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if ($this->resource instanceof FirstProductGroup) {
            return [
                'id' => (int) $this->resource->id,
                'node_key' => 'first:'.(int) $this->resource->id,
                'node_type' => 'first_product_group',
                'name' => (string) $this->resource->name,
                'label' => (string) $this->resource->name,
                'parent_id' => null,
                'level' => 1,
                'group_path' => (string) $this->resource->name,
                'sort_order' => (int) $this->resource->sort_order,
            ];
        }

        if ($this->resource instanceof SecondProductGroup) {
            $firstGroup = $this->resource->getRelationValue('firstProductGroup');
            $firstGroupName = $firstGroup instanceof FirstProductGroup ? (string) $firstGroup->name : '';
            $groupPath = $firstGroupName !== '' ? $firstGroupName.' / '.(string) $this->resource->name : (string) $this->resource->name;

            return [
                'id' => (int) $this->resource->id,
                'node_key' => 'second:'.(int) $this->resource->id,
                'node_type' => 'second_product_group',
                'name' => (string) $this->resource->name,
                'label' => (string) $this->resource->name,
                'parent_id' => (int) $this->resource->first_product_group_id,
                'level' => 2,
                'group_path' => $groupPath,
                'sort_order' => (int) $this->resource->sort_order,
            ];
        }

        if ($this->resource instanceof ThirdProductGroup) {
            $secondGroup = $this->resource->getRelationValue('secondProductGroup');
            $firstGroup = $secondGroup instanceof SecondProductGroup
                ? $secondGroup->getRelationValue('firstProductGroup')
                : null;
            $groupPath = collect([
                $firstGroup instanceof FirstProductGroup ? (string) $firstGroup->name : '',
                $secondGroup instanceof SecondProductGroup ? (string) $secondGroup->name : '',
                (string) $this->resource->name,
            ])->filter()->implode(' / ');

            return [
                'id' => (int) $this->resource->id,
                'node_key' => 'third:'.(int) $this->resource->id,
                'node_type' => 'third_product_group',
                'name' => (string) $this->resource->name,
                'label' => (string) $this->resource->name,
                'parent_id' => (int) $this->resource->second_product_group_id,
                'level' => 3,
                'group_path' => $groupPath,
                'sort_order' => (int) $this->resource->sort_order,
            ];
        }

        return [];
    }
}
