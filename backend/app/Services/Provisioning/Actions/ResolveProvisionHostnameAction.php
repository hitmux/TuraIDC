<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Actions;

use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\UpstreamBindingWriter;
use App\Services\System\SettingService;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\ProviderResolver;
use App\Support\ProductAutoSetup;
use App\Support\ProductProvisionHostname;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 开通主机名解析动作。
 *
 * 职责边界：
 * - 统一收口系统级主机名规则、商品级字符集/固定名/前缀规则以及上游主机名规则；
 * - 对上游主机名规则按 `provision:upstream_hostname_rule:{supplierId}:{upstreamProductId}` 做 30 分钟缓存；
 * - 上游规则读取失败时只记告警并回退本地规则，不阻断开通主链路（上游失败边界）；
 * - 主机名随机后缀基于 `order_no|order_id|user_id` 确定性派生，保证同订单幂等重试得到稳定主机名。
 */
final class ResolveProvisionHostnameAction
{
    public function __construct(
        private readonly ProviderResolver $providerResolver,
        private readonly SettingService $settingService,
        private ?PluginBindingResolver $bindingResolver = null,
    ) {}

    /**
     * 为开通订单解析并持久化最终主机名（写回 order.config_snapshot.hostname）。
     */
    public function execute(Order $order): string
    {
        $rawSnapshot = $order->getAttribute('config_snapshot');
        /** @var array<string, mixed> $configSnapshot */
        $configSnapshot = is_array($rawSnapshot) ? $rawSnapshot : [];
        $hostnameConfig = $this->settingService->getProvisionHostnameConfig();

        // 商品级字符集约束（对齐魔方 host_rule_upper/lower/num）：主机名随机部分
        // 只能由允许的字符构成，系统池与上游池统一在此收口。
        $product = $order->product;
        $rawProductRequires = $product instanceof Product ? $product->getAttribute('purchase_requires') : null;
        /** @var array<string, mixed> $productRequires */
        $productRequires = is_array($rawProductRequires) ? $rawProductRequires : [];
        /** @var array<string, mixed> $hostnameCharset */
        $hostnameCharset = is_array($productRequires['provision_hostname_charset'] ?? null)
            ? $productRequires['provision_hostname_charset']
            : [];
        if ($hostnameCharset !== []) {
            $filteredSystemPool = ProductProvisionHostname::filterPoolByCharset(
                (string) ($hostnameConfig['pool'] ?? ProductProvisionHostname::DEFAULT_POOL),
                $hostnameCharset
            );
            $hostnameConfig['pool'] = $filteredSystemPool;
        }

        $productHostnameRule = ProductProvisionHostname::fromPurchaseRequires($productRequires);
        $unifyPrefix = (bool) ($hostnameConfig['unify_prefix'] ?? false);
        $upstreamHostnameRule = $unifyPrefix ? [] : $this->resolveUpstreamHostnameRule($order);
        if ($hostnameCharset !== [] && isset($upstreamHostnameRule['pool'])) {
            $upstreamHostnameRule['pool'] = ProductProvisionHostname::filterPoolByCharset(
                (string) $upstreamHostnameRule['pool'],
                $hostnameCharset
            );
        }

        $snapshotHostname = $this->settingService->normalizeHostname((string) ($configSnapshot['hostname'] ?? ''));
        $hostnameMode = (string) ($productHostnameRule['mode'] ?? ProductProvisionHostname::MODE_SYSTEM);
        $enforceSystemRule = $unifyPrefix || (bool) ($hostnameConfig['enforce'] ?? false);

        $hostname = $enforceSystemRule
            ? $this->generateHostname(
                $order,
                ProductProvisionHostname::buildGenerationRule($hostnameConfig, [], $upstreamHostnameRule)
            )
            : match ($hostnameMode) {
                ProductProvisionHostname::MODE_FIXED => $this->settingService->normalizeHostname(
                    (string) ($productHostnameRule['value'] ?? ''),
                    true
                ),
                ProductProvisionHostname::MODE_PREFIX => $this->generateHostname(
                    $order,
                    ProductProvisionHostname::buildGenerationRule($hostnameConfig, $productHostnameRule, $upstreamHostnameRule)
                ),
                default => $upstreamHostnameRule !== []
                    ? $this->generateHostname(
                        $order,
                        ProductProvisionHostname::buildGenerationRule($hostnameConfig, [], $upstreamHostnameRule)
                    )
                    : $snapshotHostname,
            };

        if ($hostname === '' && $upstreamHostnameRule !== []) {
            $hostname = $this->generateHostname(
                $order,
                ProductProvisionHostname::buildGenerationRule($hostnameConfig, [], $upstreamHostnameRule)
            );
        }

        if ($hostname === '') {
            $hostname = $this->generateHostname(
                $order,
                ProductProvisionHostname::buildGenerationRule($hostnameConfig)
            );
        }

        // 最后一道收口：无论上面走的是系统规则、商品固定名还是上游规则，
        // 都不能把超过上限的主机名发给上游。上游会把它当 MySQL 用户名下发，
        // 超长直接导致虚拟主机的数据库管理登录失败（MySQL 5.6/5.7 用户名上限 16）。
        $hostname = ProductProvisionHostname::clamp(
            $hostname,
            (int) ($hostnameConfig['max_length'] ?? ProductProvisionHostname::DEFAULT_MAX_LENGTH)
        );

        if (($configSnapshot['hostname'] ?? '') !== $hostname) {
            $configSnapshot['hostname'] = $hostname;
            $order->forceFill([
                'config_snapshot' => $configSnapshot,
            ])->save();
        }

        return $hostname;
    }

    /**
     * 读取并缓存上游商品主机名生成规则；上游异常或未启用自动开通时回退空数组。
     *
     * 缓存键（幂等读缓存）：`provision:upstream_hostname_rule:{supplierId}:{upstreamProductId}`。
     *
     * @return array{prefix?: string, length?: int, pool?: string}
     */
    public function resolveUpstreamHostnameRule(Order $order): array
    {
        $product = $order->product;
        if (! $product instanceof Product) {
            return [];
        }

        $supplier = $this->resolveProductSupplier($product);
        if (! $supplier instanceof Supplier) {
            return [];
        }

        if (! $this->shouldAutoProvision($product)) {
            return [];
        }

        $supplierProductId = $this->resolveUpstreamProductId($product);
        if ($supplierProductId <= 0) {
            return [];
        }

        $cacheKey = sprintf('provision:upstream_hostname_rule:%d:%d', (int) $supplier->id, $supplierProductId);
        $cachedRule = Cache::get($cacheKey);
        if (is_array($cachedRule) && $cachedRule !== []) {
            /** @var array{prefix?: string, length?: int, pool?: string} $cachedRule */
            return $cachedRule;
        }

        $rule = $this->fetchUpstreamHostnameRule($product, $supplier, $supplierProductId);

        if ($rule === []) {
            Cache::forget($cacheKey);

            return [];
        }

        Cache::put($cacheKey, $rule, now()->addMinutes(30));

        return $rule;
    }

    /**
     * 从上游商品配置响应中提取并标准化目标商品的主机名规则。
     *
     * @param  array<string, mixed>  $response
     * @return array{prefix?: string, length?: int, pool?: string}
     */
    public function extractUpstreamHostnameRule(array $response, int $productId): array
    {
        $product = $this->extractUpstreamProductConfigData($response, $productId);
        if (! is_array($product)) {
            return [];
        }

        return $this->normalizeUpstreamHostnameRule($product);
    }

    /**
     * 基于订单幂等种子与生效规则确定性生成主机名。
     *
     * @param  array<string, mixed>  $config
     */
    public function generateHostname(Order $order, array $config): string
    {
        $prefix = (string) ($config['prefix'] ?? 'srv');
        $maxLength = (int) ($config['max_length'] ?? ProductProvisionHostname::DEFAULT_MAX_LENGTH);
        $length = max((int) ($config['length'] ?? 12), mb_strlen($prefix));
        $pool = (string) ($config['pool'] ?? '0123456789');
        // 前缀 + 随机位的总长度必须收在上限内，否则前缀越长越多，最终越界。
        $length = min($length, max($maxLength, mb_strlen($prefix)));
        $randomLength = max($length - mb_strlen($prefix), 0);

        if ($randomLength === 0) {
            return $prefix;
        }

        $orderNo = (string) ($order->order_no ?? '');
        $orderId = (int) ($order->id ?? 0);
        $userId = (int) ($order->user_id ?? 0);

        return $prefix.$this->buildSuffix(
            "{$orderNo}|{$orderId}|{$userId}",
            $pool,
            $randomLength
        );
    }

    /**
     * 基于 SHA-256 哈希链确定性生成指定字符集与长度的主机名后缀。
     */
    public function buildSuffix(string $seed, string $pool, int $length): string
    {
        $poolLength = strlen($pool);
        if ($poolLength <= 0 || $length <= 0) {
            return '';
        }

        $result = '';
        $cursor = 0;

        while (strlen($result) < $length) {
            $hash = hash('sha256', $seed.'|'.$cursor);
            $hashLength = strlen($hash);

            for ($index = 0; $index < $hashLength && strlen($result) < $length; $index += 2) {
                $segment = substr($hash, $index, 2);
                $offset = (int) hexdec($segment) % $poolLength;
                $result .= $pool[$offset];
            }

            $cursor++;
        }

        return substr($result, 0, $length);
    }

    /**
     * @return array{prefix?: string, length?: int, pool?: string}
     */
    private function fetchUpstreamHostnameRule(Product $product, Supplier $supplier, int $supplierProductId): array
    {
        try {
            $provisioning = $this->resolveProvisioningCapability($product);
            if (method_exists($provisioning, 'getProductProvisionConfig')) {
                $response = $provisioning->getProductProvisionConfig($supplier, $supplierProductId);

                return is_array($response) ? $this->extractUpstreamHostnameRule($response, $supplierProductId) : [];
            }

            if (method_exists($provisioning, 'login') && method_exists($provisioning, 'get')) {
                $jwt = $provisioning->login($supplier);
                $response = $provisioning->get($supplier, '/v1/productsconfig', $jwt, [
                    'product_id' => $supplierProductId,
                ]);

                return is_array($response) ? $this->extractUpstreamHostnameRule($response, $supplierProductId) : [];
            }

            return [];
        } catch (\Throwable $exception) {
            Log::warning('[自动开通] 读取上游商品主机名规则失败，将回退本地主机名规则', [
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => $supplierProductId,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return [];
        }
    }

    private function resolveProvisioningCapability(Product $product): object
    {
        return $this->providerResolver
            ->resolveForProduct($product)
            ->require(ProvidesProvisioning::class, '当前商品未接入可自动开通的供应商接口');
    }

    private function shouldAutoProvision(Product $product): bool
    {
        $this->ensureProductBinding($product);

        return ProductAutoSetup::autoProvisionsAfterPayment((int) $product->auto_setup)
            && $this->resolveProductSupplierId($product) > 0
            && $this->resolveUpstreamProductId($product) > 0
            && $this->providerResolver->resolveForProduct($product)->supports(ProvidesProvisioning::class);
    }

    private function resolveProductSupplierId(Product $product): int
    {
        $this->ensureProductBinding($product);

        $supplierId = (int) (($this->pluginBindingResolver()->supplierIdForProduct($product) ?? 0) ?: 0);

        return $supplierId > 0 ? $supplierId : 0;
    }

    private function resolveProductSupplier(Product $product): ?Supplier
    {
        $this->ensureProductBinding($product);

        $supplier = $this->pluginBindingResolver()->supplierForProduct($product);
        if ($supplier instanceof Supplier) {
            return $this->pluginBindingResolver()->supplierWithRuntimeCredentials($supplier);
        }

        return null;
    }

    private function resolveUpstreamProductId(Product $product): int
    {
        $this->ensureProductBinding($product);

        $upstreamProductId = $this->pluginBindingResolver()->upstreamProductIdForProduct($product);

        return $upstreamProductId !== null ? (int) $upstreamProductId : 0;
    }

    private function ensureProductBinding(Product $product): void
    {
        app(UpstreamBindingWriter::class)->syncProductBinding($product);
    }

    private function pluginBindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= new PluginBindingResolver;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|null
     */
    private function extractUpstreamProductConfigData(array $response, int $productId): ?array
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($response['data'] ?? null) ? $response['data'] : $response;

        foreach ([
            $payload['products'] ?? null,
            $payload['product'] ?? null,
            $payload['items'] ?? null,
        ] as $candidate) {
            $matchedProduct = $this->matchUpstreamProductCandidate($candidate, $productId);
            if ($matchedProduct !== null) {
                return $matchedProduct;
            }
        }

        if ((int) ($payload['id'] ?? 0) === $productId) {
            return $payload;
        }

        $firstGroups = is_array($payload['first_group'] ?? null) ? $payload['first_group'] : [];
        foreach ($firstGroups as $firstGroup) {
            if (! is_array($firstGroup)) {
                continue;
            }

            $secondGroups = is_array($firstGroup['group'] ?? null) ? $firstGroup['group'] : [];
            foreach ($secondGroups as $group) {
                if (! is_array($group)) {
                    continue;
                }

                $matchedProduct = $this->matchUpstreamProductCandidate(
                    $group['products'] ?? $group['product'] ?? null,
                    $productId
                );

                if ($matchedProduct !== null) {
                    return $matchedProduct;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function matchUpstreamProductCandidate(mixed $candidate, int $productId): ?array
    {
        if (! is_array($candidate)) {
            return null;
        }

        if ((int) ($candidate['id'] ?? 0) === $productId) {
            return $candidate;
        }

        foreach ($candidate as $item) {
            if (is_array($item) && (int) ($item['id'] ?? 0) === $productId) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array{prefix?: string, length?: int, pool?: string}
     */
    private function normalizeUpstreamHostnameRule(array $product): array
    {
        $hostRule = $this->normalizeUpstreamHostRule($product['host'] ?? null);
        /** @var array<string, mixed> $hostRuleRule */
        $hostRuleRule = is_array($hostRule['rule'] ?? null) ? $hostRule['rule'] : [];
        /** @var array<string, mixed> $productRule */
        $productRule = is_array($product['rule'] ?? null) ? $product['rule'] : [];
        $effectiveRule = $hostRuleRule !== [] ? $hostRuleRule : $productRule;
        $show = (int) ($hostRule['show'] ?? $product['show'] ?? 1);

        $sampleHostname = $this->settingService->normalizeHostname((string) (
            $hostRule['host']
            ?? $hostRule['hostname']
            ?? $hostRuleRule['host']
            ?? $hostRuleRule['hostname']
            ?? ($hostRule === [] && is_string($product['host'] ?? null) ? $product['host'] : '')
        ), true);

        $prefix = $this->settingService->sanitizeHostnamePrefix((string) (
            $hostRule['prefix']
            ?? $hostRuleRule['prefix']
            ?? $product['prefix']
            ?? ''
        ));

        $length = $this->resolveUpstreamHostnameLength($hostRule, $effectiveRule, $product, $sampleHostname, $prefix);

        if ($prefix === '' && preg_match('/^[a-zA-Z]+/', $sampleHostname, $matches) === 1) {
            $prefix = $this->settingService->sanitizeHostnamePrefix($matches[0]);
        }

        $pool = '';
        if ($this->resolveUpstreamHostnameFlag(
            $hostRule['num'] ?? null,
            $hostRuleRule['num'] ?? null,
            $productRule['num'] ?? null,
            $product['num'] ?? null
        ) === 1) {
            $pool .= '0123456789';
        }
        if ($this->resolveUpstreamHostnameFlag(
            $hostRule['upper'] ?? null,
            $hostRuleRule['upper'] ?? null,
            $productRule['upper'] ?? null,
            $product['upper'] ?? null
        ) === 1) {
            $pool .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        }
        if ($this->resolveUpstreamHostnameFlag(
            $hostRule['lower'] ?? null,
            $hostRuleRule['lower'] ?? null,
            $productRule['lower'] ?? null,
            $product['lower'] ?? null
        ) === 1) {
            $pool .= 'abcdefghijklmnopqrstuvwxyz';
        }

        if ($pool === '' && $sampleHostname !== '') {
            if (preg_match('/[0-9]/', $sampleHostname) === 1) {
                $pool .= '0123456789';
            }
            if (preg_match('/[A-Z]/', $sampleHostname) === 1) {
                $pool .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            }
            if (preg_match('/[a-z]/', $sampleHostname) === 1) {
                $pool .= 'abcdefghijklmnopqrstuvwxyz';
            }
        }

        if ($show !== 1 && $prefix === '' && $sampleHostname === '') {
            return [];
        }

        $length = max($length, mb_strlen($prefix));
        if ($length <= 0) {
            $length = max(mb_strlen($sampleHostname), 12);
        }

        return [
            'prefix' => $prefix,
            'length' => max(ProductProvisionHostname::MIN_LENGTH, min(ProductProvisionHostname::MAX_LENGTH_CEILING, $length)),
            'pool' => $pool !== '' ? $pool : '0123456789',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeUpstreamHostRule(mixed $host): array
    {
        if (is_array($host)) {
            return $host;
        }

        if (! is_string($host)) {
            return [];
        }

        $decoded = json_decode(trim($host), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 解析上游商品的主机名长度。
     *
     * 魔方财务产品设置里的 `len_num` 是「主机前缀 + 主机名长度」的总位数，
     * 不是前缀之后的随机位数；最终上限由调用方 clamp，这里不再重复钳制。
     *
     * @param  array<string, mixed>  $hostRule
     * @param  array<string, mixed>  $hostRuleRule
     * @param  array<string, mixed>  $product
     */
    private function resolveUpstreamHostnameLength(
        array $hostRule,
        array $hostRuleRule,
        array $product,
        string $sampleHostname,
        string $prefix
    ): int {
        $length = $this->resolveUpstreamHostnameNumericValue([
            $hostRule['len_num'] ?? null,
            $hostRule['length'] ?? null,
            $product['len_num'] ?? null,
            $product['length'] ?? null,
        ]);

        $ruleLength = $this->resolveUpstreamHostnameNumericValue([
            $hostRuleRule['len_num'] ?? null,
            $hostRuleRule['length'] ?? null,
        ]);

        if ($ruleLength > 0) {
            $length = max($length, $ruleLength);
        }

        if ($sampleHostname !== '') {
            $length = max($length, mb_strlen($sampleHostname));
        }

        if ($length <= 0) {
            $length = max(mb_strlen($prefix), 12);
        }

        return $length;
    }

    private function resolveUpstreamHostnameFlag(mixed ...$candidates): int
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }

            return (int) $candidate;
        }

        return 0;
    }

    /**
     * @param  list<mixed>  $candidates
     */
    private function resolveUpstreamHostnameNumericValue(array $candidates): int
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '' || ! is_numeric($candidate)) {
                continue;
            }

            return (int) $candidate;
        }

        return 0;
    }
}
