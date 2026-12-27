<?php

declare(strict_types=1);

namespace App\Services\ProductCatalog\Actions;

use App\Constants\ProductType;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ProductCatalog\ProductDescriptionService;
use App\Support\ProductGroupHierarchyFields;
use App\Support\TextSanitizer;
use App\Support\UpstreamStockValue;

/**
 * 上游商品目录载荷标准化与配置项合并动作。
 *
 * 职责边界：
 * - 上游目录数据归一：按严格三层分组规范（一级分组 / 二级分组 / 三级分组）整理批量对接分组与导入载荷；
 * - 配置项与本地运营策略合并：同步远端结构时保护商家本地 `pricing`、`default_value`、`markup` 及单向 `hidden=1` 状态；
 * - 试用资格载荷标准化：防止上游超大 `ontrial_max_per_user` 溢出数据库整数列，并保留未知资格条件以维持 fail-closed 拦截；
 * - 幂等与失败边界：纯数据转换无外部写副作用；上游商品名称缺失时抛出 `BusinessException` 交由上层记为跳过项。
 */
final class NormalizeSyncedProductPayloadAction
{
    /** 每人试用台数的业务上限，与管理端 StoreProductRequest 的 max:1000 对齐 */
    public const int TRIAL_MAX_PER_USER_CAP = 1000;

    public function __construct(
        private readonly SyncSupplierProductPricingAction $pricingAction = new SyncSupplierProductPricingAction,
    ) {}

    /**
     * 归一前端传来的上游分组载荷，仅保留名称非空且包含至少一个有效上游商品 ID 的分组。
     *
     * @return list<array{group_name: string, product_ids: list<int>}>
     */
    public function normalizeBulkConnectGroups(mixed $groups): array
    {
        if (! is_array($groups)) {
            return [];
        }

        $normalized = [];
        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $name = trim((string) ($group['group_name'] ?? ''));
            $ids = [];
            $rawIds = is_array($group['product_ids'] ?? null) ? $group['product_ids'] : [];
            foreach ($rawIds as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }

            $productIds = array_values($ids);
            if ($name === '' || $productIds === []) {
                continue;
            }

            $normalized[] = ['group_name' => $name, 'product_ids' => $productIds];
        }

        return $normalized;
    }

    /**
     * 标准化上游导入的配置项列表（含子项与多周期定价）。
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeImportedConfigOptions(mixed $configOptions): array
    {
        if (! is_array($configOptions)) {
            return [];
        }

        $result = [];
        $index = 0;

        foreach ($configOptions as $item) {
            if (! is_array($item)) {
                continue;
            }

            $normalized = $item;
            $normalized['sort_order'] = (int) ($item['sort_order'] ?? $item['order'] ?? ($index + 1));
            $normalized['required'] = (int) ($item['required'] ?? 0);
            $normalized['hidden'] = (int) ($item['hidden'] ?? 0);
            $normalized['allow_upgrade'] = (int) ($item['allow_upgrade'] ?? 0);
            $normalized['allow_promo_code'] = array_key_exists('allow_promo_code', $item)
                ? (int) $item['allow_promo_code']
                : 1;
            $normalized['parameter'] = trim((string) ($item['parameter'] ?? $this->buildImportedConfigParameter($item)));
            $normalized['sub'] = $this->normalizeImportedConfigSubOptions($item['sub'] ?? []);

            $result[] = $normalized;
            $index++;
        }

        return $result;
    }

    /**
     * 标准化上游配置项的子选项列表。
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeImportedConfigSubOptions(mixed $subOptions): array
    {
        if (! is_array($subOptions)) {
            return [];
        }

        $result = [];
        $index = 0;

        foreach ($subOptions as $sub) {
            if (! is_array($sub)) {
                continue;
            }

            $pricing = $this->pricingAction->normalizeImportedSubPricing($sub['pricing'] ?? $sub['pricings'] ?? []);
            $optionName = trim((string) ($sub['option_name'] ?? $sub['version'] ?? ''));
            $optionNameFirst = trim((string) ($sub['option_name_first'] ?? ''));

            if ($optionNameFirst === '') {
                $optionNameFirst = $optionName !== '' ? $optionName : (string) ($sub['id'] ?? '');
            }

            $result[] = array_merge($sub, [
                'option_name' => $optionName,
                'option_name_first' => $optionNameFirst,
                'hidden' => (int) ($sub['hidden'] ?? 0),
                'sort_order' => (int) ($sub['sort_order'] ?? $sub['order'] ?? $index),
                'qty_minimum' => (int) ($sub['qty_minimum'] ?? 0),
                'qty_maximum' => (int) ($sub['qty_maximum'] ?? 0),
                'pricing' => $pricing,
            ]);
            $index++;
        }

        return $result;
    }

    /**
     * 「同步上游定价」路径下搬运本地 markup，避免远端结构覆盖清空商家加价策略。
     *
     * @param  array<int|string, mixed>  $localConfigOptions
     * @param  array<int|string, mixed>  $remoteConfigOptions
     * @return list<array<string, mixed>>
     */
    public function carryOverLocalMarkup(array $localConfigOptions, array $remoteConfigOptions): array
    {
        $localMap = [];
        $localIndex = 0;
        foreach ($localConfigOptions as $item) {
            if (! is_array($item)) {
                continue;
            }
            $localMap[$this->resolveConfigOptionKey($item, $localIndex)] = $item;
            $localIndex++;
        }

        $result = [];
        $remoteIndex = 0;
        foreach ($remoteConfigOptions as $remoteOption) {
            if (! is_array($remoteOption)) {
                continue;
            }
            $localOption = $localMap[$this->resolveConfigOptionKey($remoteOption, $remoteIndex)] ?? null;
            if (is_array($localOption) && array_key_exists('markup', $localOption)) {
                $remoteOption['markup'] = $localOption['markup'];
            }
            /** @var array<string, mixed> $remoteOption */
            $result[] = $remoteOption;
            $remoteIndex++;
        }

        return $result;
    }

    /**
     * 合并远端配置结构与本地定价/默认值/加价策略/单向下架状态。
     *
     * 同步边界：仅同步远端结构，保留本地 `pricing`、`default_value`、`markup` 及本地已下架 `hidden=1`。
     *
     * @param  array<int|string, mixed>  $localConfigOptions
     * @param  array<int|string, mixed>  $remoteConfigOptions
     * @return list<array<string, mixed>>
     */
    public function mergeConfigOptionsPreservingPricing(array $localConfigOptions, array $remoteConfigOptions): array
    {
        $localMap = [];
        $localIndex = 0;
        foreach ($localConfigOptions as $item) {
            if (! is_array($item)) {
                continue;
            }
            $localMap[$this->resolveConfigOptionKey($item, $localIndex)] = $item;
            $localIndex++;
        }

        $result = [];
        $remoteIndex = 0;
        foreach ($remoteConfigOptions as $remoteOption) {
            if (! is_array($remoteOption)) {
                continue;
            }

            $key = $this->resolveConfigOptionKey($remoteOption, $remoteIndex);
            $remoteIndex++;
            $localOption = $localMap[$key] ?? null;

            if (! is_array($localOption)) {
                /** @var array<string, mixed> $remoteOption */
                $result[] = $remoteOption;

                continue;
            }

            /** @var array<string, mixed> $mergedOption */
            $mergedOption = $remoteOption;

            if (array_key_exists('pricing', $localOption)) {
                $mergedOption['pricing'] = $localOption['pricing'];
            }

            if (array_key_exists('default_value', $localOption)) {
                $mergedOption['default_value'] = $localOption['default_value'];
            }

            // markup 是商家在本地后台配置的加价策略，上游目录不提供，必须保留。
            if (array_key_exists('markup', $localOption)) {
                $mergedOption['markup'] = $localOption['markup'];
            }

            // 单向合并本地已下架决定（hidden=1），防止每日配置同步重新放出已下架项。
            if ((int) ($localOption['hidden'] ?? 0) === 1) {
                $mergedOption['hidden'] = 1;
            }

            $localSubMap = [];
            $localSubs = is_array($localOption['sub'] ?? null) ? $localOption['sub'] : [];
            $localSubIndex = 0;
            foreach ($localSubs as $sub) {
                if (is_array($sub)) {
                    $localSubMap[$this->resolveConfigSubOptionKey($sub, $localSubIndex)] = $sub;
                    $localSubIndex++;
                }
            }

            $remoteSubs = is_array($remoteOption['sub'] ?? null) ? $remoteOption['sub'] : [];
            $mergedSubs = [];
            $remoteSubIndex = 0;
            foreach ($remoteSubs as $remoteSub) {
                if (! is_array($remoteSub)) {
                    continue;
                }

                $localSub = $localSubMap[$this->resolveConfigSubOptionKey($remoteSub, $remoteSubIndex)] ?? null;
                $remoteSubIndex++;
                if (is_array($localSub) && array_key_exists('pricing', $localSub)) {
                    $remoteSub['pricing'] = $localSub['pricing'];
                }
                $mergedSubs[] = $remoteSub;
            }
            $mergedOption['sub'] = $mergedSubs;

            $result[] = $mergedOption;
        }

        return $result;
    }

    /**
     * 上游「每人试用台数」归一（对齐魔方 pay_ontrial_num）。
     *
     * 语义：-1 = 不限、0 = 不允许试用、1..1000 = 每人上限；
     * 超出业务上限的极大值一律归一为 -1，小于 -1 的非法负数回退默认 1 台/人。
     */
    public function normalizeImportedTrialMaxPerUser(mixed $raw): int
    {
        if (! is_numeric($raw)) {
            return 1;
        }

        $value = (int) $raw;

        if ($value > self::TRIAL_MAX_PER_USER_CAP) {
            return -1;
        }

        return $value < -1 ? 1 : $value;
    }

    /**
     * 将上游试用字段（ontrial_*）标准化为本地 `products.trial_*` 落库载荷。
     *
     * @param  array<string, mixed>  $supplierProduct
     * @return array{
     *     trial_enabled: int,
     *     trial_days: int,
     *     trial_price: string,
     *     trial_once_per_user: int,
     *     trial_cycle_type: string,
     *     trial_max_per_user: int,
     *     trial_num_rule: int,
     *     trial_conditions: list<string>
     * }
     */
    public function buildImportedTrialPayload(array $supplierProduct): array
    {
        $rawPrice = $this->pricingAction->normalizeImportedAmount($supplierProduct['ontrial_price'] ?? null);
        $price = $rawPrice ?? '0.00';
        // 上游未填正试用价（如 -1 或 0）时不导入 0 元假试用；仅当试用价 > 0 才开启试用。
        $hasPrice = $rawPrice !== null && (float) $rawPrice > 0;
        $enabled = (int) ($supplierProduct['ontrial'] ?? 0) === 1 && $hasPrice;
        $duration = max((int) ($supplierProduct['ontrial_cycle'] ?? 0), 0);
        $cycleType = strtolower(trim((string) ($supplierProduct['ontrial_cycle_type'] ?? 'day')));
        $cycleType = $cycleType === 'hour' ? 'hour' : 'day';
        $maxPerUser = $this->normalizeImportedTrialMaxPerUser($supplierProduct['ontrial_max_per_user'] ?? null);
        $countAll = (int) ($supplierProduct['ontrial_num_rule'] ?? 0) === 0;

        // 保留上游下发的全部非空小写条件名（已知项保持规范顺序），避免落库前静默剔除未知条件绕过 CheckoutService fail-closed 拦截
        $rawConditions = is_array($supplierProduct['ontrial_conditions'] ?? null)
            ? $supplierProduct['ontrial_conditions']
            : [];
        $normalizedConditions = array_values(array_unique(array_filter(
            array_map(
                static fn (mixed $item): string => mb_substr(strtolower(trim((string) $item)), 0, 64),
                $rawConditions
            ),
            static fn (string $item): bool => $item !== ''
        )));
        $knownConditions = ['email', 'phone', 'wechat', 'realname'];
        /** @var list<string> $conditions */
        $conditions = array_merge(
            array_intersect($knownConditions, $normalizedConditions),
            array_diff($normalizedConditions, $knownConditions)
        );

        $activeTrial = $enabled && $duration > 0;

        return [
            'trial_enabled' => $activeTrial ? 1 : 0,
            'trial_days' => $activeTrial ? min($duration, $cycleType === 'hour' ? 8760 : 365) : 0,
            'trial_price' => $activeTrial ? $price : '0.00',
            'trial_once_per_user' => $activeTrial && $maxPerUser === 1 ? 1 : 0,
            'trial_cycle_type' => $cycleType,
            'trial_max_per_user' => $activeTrial ? $maxPerUser : 0,
            'trial_num_rule' => $countAll ? 0 : 1,
            'trial_conditions' => $conditions,
        ];
    }

    /**
     * 从上游商品名称提取默认 CPU/内存配置，组装 `purchase_requires.upstream_default_config`。
     *
     * @return array<string, mixed>
     */
    public function buildImportedPurchaseRequires(string $name): array
    {
        [$cpu, $memory] = $this->extractCpuMemoryDefaultsFromName($name);
        if ($cpu === null && $memory === null) {
            return [];
        }

        $defaultConfig = [];
        if ($cpu !== null) {
            $defaultConfig['cpu'] = $cpu;
        }
        if ($memory !== null) {
            $defaultConfig['memory'] = $memory;
        }

        return [
            'upstream_default_config' => $defaultConfig,
        ];
    }

    /**
     * 从商品名称解析默认 CPU 核数与内存规格。
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function extractCpuMemoryDefaultsFromName(string $name): array
    {
        $normalizedName = trim($name);
        if ($normalizedName === '') {
            return [null, null];
        }

        $patterns = [
            '/(\d+(?:\.\d+)?)\s*(?:v?cpu|核|c|h)\s*[-_\/ ]*(\d+(?:\.\d+)?)\s*(g|gb|m|mb)\b/iu',
            '/(\d+(?:\.\d+)?)\s*(?:c|h|核)\s*(\d+(?:\.\d+)?)\s*(g|gb|m|mb)\b/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalizedName, $matches) !== 1) {
                continue;
            }

            $cpu = $this->normalizeImportedConfigNumeric($matches[1]);
            $memory = $this->normalizeImportedMemoryConfigValue($matches[2], $matches[3]);

            return [$cpu, $memory];
        }

        return [null, null];
    }

    /**
     * 组装批量对接上游商品的本地落库载荷（含严格三层分组的目标三级分组 ID、多周期定价、试用载荷与上游绑定）。
     *
     * @param  array{product_type: string, service_type_code: string, product_group_id: int}  $targetHierarchy
     * @param  array<string, mixed>  $supplierProduct
     * @param  array<string, string>  $pricing
     * @param  array<int, array<string, mixed>>  $configOptions
     * @return array<string, mixed>
     */
    public function buildBulkConnectProductPayload(
        Supplier $supplier,
        array $targetHierarchy,
        array $supplierProduct,
        string $productType,
        array $pricing,
        int $defaultStatus,
        int $defaultAutoSetup,
        array $configOptions,
        ?string $providerKey,
    ): array {
        $name = TextSanitizer::nullable((string) ($supplierProduct['name'] ?? ''));
        throw_if($name === null, new BusinessException('上游商品名称不能为空'));

        $purchaseRequires = $this->buildImportedPurchaseRequires($name);
        $normalizedProviderKey = $providerKey !== null && trim($providerKey) !== '' ? trim($providerKey) : null;

        /** @var array<string, mixed> $payload */
        $payload = [
            'name' => $name,
            // products 表没有 name 列，同步到 custom_display_name 避免退化为「未配置规格 #ID」。
            'custom_display_name' => $name,
            'product_type' => ProductType::normalizeBusinessValue($productType),
            'service_type_code' => $targetHierarchy['service_type_code'],
            'product_group_id' => $targetHierarchy['product_group_id'],
            'pricing' => $pricing,
            'setup_fee' => $this->pricingAction->normalizeImportedAmount($supplierProduct['setup_fee'] ?? null) ?? '0.00',
            'config_options' => $configOptions,
            'purchase_requires' => $purchaseRequires,
            'description' => app(ProductDescriptionService::class)->normalizeUpstreamHtml($supplierProduct['description'] ?? null) ?: null,
            'status' => $defaultStatus,
            'sort_order' => 0,
            'auto_setup' => $defaultAutoSetup,
            ...$this->buildImportedTrialPayload($supplierProduct),
            'upstream_binding' => [
                'provider_key' => $normalizedProviderKey,
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => (int) ($supplierProduct['id'] ?? 0),
            ],
        ];

        $stock = UpstreamStockValue::fromProduct($supplierProduct);
        if ($stock !== null) {
            $payload['stock'] = $stock;
        }

        return $payload;
    }

    /**
     * 组装单个已导入商品的批量对接回执项（含严格三层分组信息：一级/二级/三级分组）。
     *
     * @param  array<string, mixed>  $supplierProduct
     * @return array<string, mixed>
     */
    public function buildBulkConnectImportedItem(
        Product $product,
        int $supplierProductId,
        array $supplierProduct,
        string $action,
        string $localDisplayName,
    ): array {
        $hierarchyFields = ProductGroupHierarchyFields::fromProduct($product);
        $groupNameSegments = array_values(array_filter([
            trim((string) ($hierarchyFields['first_product_group_name'] ?? '')),
            trim((string) ($hierarchyFields['second_product_group_name'] ?? '')),
            trim((string) ($hierarchyFields['third_product_group_name'] ?? '')),
        ], static fn (string $name): bool => $name !== ''));

        return [
            'action' => $action,
            'product_id' => (int) $product->id,
            'upstream_product_id' => $supplierProductId,
            'supplier_display_name' => (string) ($supplierProduct['name'] ?? ''),
            'local_display_name' => $localDisplayName,
            'first_product_group_id' => $hierarchyFields['first_product_group_id'],
            'first_product_group_name' => $hierarchyFields['first_product_group_name'],
            'second_product_group_id' => $hierarchyFields['second_product_group_id'],
            'second_product_group_name' => $hierarchyFields['second_product_group_name'],
            'third_product_group_id' => $hierarchyFields['third_product_group_id'],
            'third_product_group_name' => $hierarchyFields['third_product_group_name'],
            'effective_product_group_id' => $hierarchyFields['effective_product_group_id'],
            'effective_product_group_level' => $hierarchyFields['effective_product_group_level'],
            'effective_product_group_full_name' => implode(' / ', $groupNameSegments),
        ];
    }

    /**
     * 提取上游商品建议的二级分组名称。
     *
     * @param  array<string, mixed>  $supplierProduct
     */
    public function resolveImportedChildGroupName(array $supplierProduct): string
    {
        foreach (['group_label', 'group_name', 'first_group_name'] as $key) {
            $value = trim((string) ($supplierProduct[$key] ?? ''));
            if ($value !== '') {
                return mb_substr($value, 0, 100);
            }
        }

        return '默认子菜单';
    }

    /**
     * @param  array<int|string, mixed>  $option
     */
    private function resolveConfigOptionKey(array $option, int $index): string
    {
        $field = trim((string) ($option['field'] ?? ''));
        if ($field !== '') {
            return 'field:'.$field;
        }

        $name = trim((string) ($option['name'] ?? ''));
        if ($name !== '') {
            return 'name:'.$name;
        }

        return 'index:'.$index;
    }

    /**
     * @param  array<int|string, mixed>  $subOption
     */
    private function resolveConfigSubOptionKey(array $subOption, int $index): string
    {
        $id = (int) ($subOption['id'] ?? 0);
        if ($id > 0) {
            return 'id:'.$id;
        }

        $value = trim((string) ($subOption['option_name_first'] ?? $subOption['option_name'] ?? ''));
        if ($value !== '') {
            return 'value:'.$value;
        }

        return 'index:'.$index;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function buildImportedConfigParameter(array $item): string
    {
        if (! is_array($item['sub'] ?? null)) {
            return '';
        }

        $parts = [];
        foreach ($item['sub'] as $sub) {
            if (! is_array($sub) || (int) ($sub['hidden'] ?? 0) === 1) {
                continue;
            }

            $value = trim((string) ($sub['option_name_first'] ?? $sub['option_name'] ?? $sub['id'] ?? ''));
            if ($value === '') {
                continue;
            }

            $label = trim((string) ($sub['version'] ?? $sub['option_name'] ?? $sub['option_name_first'] ?? $sub['id'] ?? ''));
            $parts[] = "{$value}|{$label}";
        }

        return implode(',', $parts);
    }

    private function normalizeImportedConfigNumeric(string $value): ?string
    {
        $number = (float) $value;
        if ($number <= 0.0) {
            return null;
        }

        if (floor($number) === $number) {
            return (string) ((int) $number);
        }

        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    private function normalizeImportedMemoryConfigValue(string $number, string $unit): ?string
    {
        $numeric = (float) $number;
        if ($numeric <= 0.0) {
            return null;
        }

        $normalizedUnit = strtolower(trim($unit));
        if (in_array($normalizedUnit, ['g', 'gb'], true)) {
            return $this->normalizeImportedConfigNumeric($number);
        }

        if (in_array($normalizedUnit, ['m', 'mb'], true)) {
            return (string) ((int) round($numeric));
        }

        return $this->normalizeImportedConfigNumeric($number);
    }
}
