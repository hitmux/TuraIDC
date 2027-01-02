<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceService;
use App\Services\Site\SiteProductQuoteService;
use App\Support\ProductConfigOptionPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 上游升降级接口（被魔方财务对接）：/upgrade/*。
 *
 * 魔方财务 Host::upgrade 流程：
 *   - 配置升级：upgrade_config_post（configoption/hid）→ checkout_config_upgrade → 返回 data.invoiceid → apply_credit
 *   - 产品升级：upgrade_product_post（hid/pid/billingcycle）→ checkout_upgrade_product → 返回 data.invoiceid → apply_credit
 *
 * 说明：
 *   - 配置升级为当前唯一真实链路。魔方财务本地已按 percent 差价向用户收款，
 *     上游（TuraIDC）按自身定价算差价生成账单，再由魔方财务 apply_credit 用上游余额支付。
 *   - 产品升级：魔方财务后台对 zjmf_api 产品的「可升级产品」映射被禁用（ID 无法对应），
 *     该功能在魔方财务侧不可用，TuraIDC 侧仅作预留占位，暂不实现。
 */
class UpgradeService
{
    /**
     * 服务主账单 config_snapshot 中由系统履约/账务维护的控制键，
     * 配置升降级增量合并时严禁被覆盖或清空。
     *
     * @var list<string>
     */
    public const PROTECTED_SNAPSHOT_KEYS = [
        'stock_reserved',
        'stock_unlimited_at_reserve',
        'stock_restored',
        'fulfillment_pending',
        'fulfillment_cleared_at',
        'fulfillment_type',
        'fulfillment_retry_exhausted_at',
        'admin_manual',
        'requires_refund',
        'requires_manual_review',
        'direct_renew_checkpoint',
        'renew_inflight',
        'legacy',
        'auto_renew',
        'auto_renew_trace_id',
        'local_renew_amount',
        'original_renew_amount',
        'legacy_renew_promo_base',
    ];

    public function __construct(
        private readonly SiteProductQuoteService $quoteService,
        private readonly ServiceDetailService $detailService,
        private readonly InvoiceService $invoiceService,
        private readonly CheckoutService $checkout,
    ) {}

    /**
     * 产品升降级预览（/upgrade/upgrade_product_post）。
     *
     * 预留占位：魔方财务后台对 zjmf_api 产品的「可升级产品」映射被禁用，
     * 且产品升级要求目标产品 api_type=zjmf_api && upstream_pid>0（Upgrade.php L1060-1062），
     * ID 无法对应，该链路在魔方财务侧不可用，暂不实现。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function productUpgrade(User $user, array $data): array
    {
        return ['status' => 400, 'msg' => '产品升降级暂未开放'];
    }

    /**
     * 产品升降级结算（/upgrade/checkout_upgrade_product），返回 data.invoiceid。
     *
     * 预留占位：同 productUpgrade，魔方财务侧不可用，暂不实现。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function checkoutProductUpgrade(User $user, array $data): array
    {
        return ['status' => 400, 'msg' => '产品升降级暂未开放'];
    }

    /**
     * 配置项升降级预览（/upgrade/upgrade_config_post）。
     * 校验服务与 configoption，返回差价概览；不落库。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function configUpgrade(User $user, array $data): array
    {
        $context = $this->resolveConfigUpgradeContext($user, $data);
        if (is_string($context)) {
            return ['status' => 400, 'msg' => $context];
        }

        [$service, $product, $config, $oldConfig] = $context;
        $diff = $this->configDiff($product, (string) $service->billing_cycle, $config, $oldConfig);

        return [
            'status' => 200,
            'msg' => '操作成功',
            'data' => [
                'configoption' => $config,
                'old_amount' => number_format($diff['old_amount'], 2, '.', ''),
                'new_amount' => number_format($diff['new_amount'], 2, '.', ''),
                'config_amount' => number_format($diff['diff'], 2, '.', ''),
                'currency' => 'CNY',
            ],
        ];
    }

    /**
     * 配置项升降级结算（/upgrade/checkout_config_upgrade）。
     * 差价 > 0 时创建升级账单返回 invoiceid；差价 <= 0（降级/平级）返回 invoiceid=0，
     * 魔方财务随后 apply_credit 时 TuraIDC 侧按「无需支付」幂等放行。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function checkoutConfigUpgrade(User $user, array $data): array
    {
        $context = $this->resolveConfigUpgradeContext($user, $data);
        if (is_string($context)) {
            return ['status' => 400, 'msg' => $context];
        }

        [$service, $product, $config, $oldConfig] = $context;
        $diff = $this->configDiff($product, (string) $service->billing_cycle, $config, $oldConfig);
        $serviceId = (int) $service->id;
        $configOption = is_array($data['configoption'] ?? null) ? $data['configoption'] : [];
        $configHash = hash('sha256', (string) json_encode($configOption, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($diff['diff'] <= 0) {
            // 降级/平级无账单：魔方财务支付后 doUpgrade 即生效，上游同步落库，
            // 使下次 upgrade_config_post 的差价基于降级后的配置。
            $this->persistConfigSnapshot($service, $config);

            return [
                'status' => 200,
                'msg' => '无需支付',
                'data' => [
                    'invoiceid' => 0,
                    'config_amount' => number_format($diff['diff'], 2, '.', ''),
                ],
            ];
        }

        try {
            $invoice = $this->createConfigUpgradeInvoice($user, $service, $product, $config, $oldConfig, $diff['diff'], $configHash, $configOption);

            return [
                'status' => 200,
                'msg' => '操作成功',
                'data' => [
                    'invoiceid' => (int) $invoice->id,
                    'config_amount' => number_format($diff['diff'], 2, '.', ''),
                ],
            ];
        } catch (\Throwable $exception) {
            return $this->failure($user, $serviceId, 'checkout_config_upgrade', $exception);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{Service, Product, array<string, mixed>, array<string, mixed>}|string 错误时返回 string 消息
     */
    private function resolveConfigUpgradeContext(User $user, array $data): array|string
    {
        $serviceId = (int) ($data['hid'] ?? 0);
        $configOption = is_array($data['configoption'] ?? null) ? $data['configoption'] : [];

        if ($serviceId <= 0 || $configOption === []) {
            return '参数错误：需要 hid、configoption';
        }

        try {
            $service = $this->detailService->findUserService($user, $serviceId, ['product']);
        } catch (\Throwable $exception) {
            return '服务不存在';
        }
        if (! $service->product instanceof Product) {
            return '服务未关联商品';
        }
        if ((int) $service->status !== ServiceStatus::ACTIVE) {
            return '仅已开通状态的服务支持配置升降级';
        }
        if (BillingCycle::normalize((string) ($service->billing_cycle ?? '')) === BillingCycle::ON_TRIAL) {
            return '试用服务不支持配置升降级，请先完成转正续费';
        }

        $config = $this->buildConfigFromConfigOption($service->product, $configOption);
        if ($config === null) {
            return '配置项参数无效';
        }

        return [$service, $service->product, $config, $this->extractOldConfig($service)];
    }

    /**
     * 差价计算：新配置周期总价 - 旧配置周期总价（TuraIDC 自身定价，无代理折扣）。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $oldConfig
     * @return array{old_amount:float, new_amount:float, diff:float}
     */
    private function configDiff(Product $product, string $billingCycle, array $config, array $oldConfig): array
    {
        $visibleOldConfig = $this->stripHiddenConfigFields($product, $oldConfig);
        $visibleConfig = $this->stripHiddenConfigFields($product, $config);

        $oldAmount = (float) ($this->quoteService->quote($product, [
            'billing_cycle' => $billingCycle,
            'quantity' => 1,
            'config' => $visibleOldConfig,
        ], [])['total_amount'] ?? 0);

        $newAmount = (float) ($this->quoteService->quote($product, [
            'billing_cycle' => $billingCycle,
            'quantity' => 1,
            'config' => $visibleConfig,
        ], [])['total_amount'] ?? 0);

        return [
            'old_amount' => round($oldAmount, 2),
            'new_amount' => round($newAmount, 2),
            'diff' => round($newAmount - $oldAmount, 2),
        ];
    }

    /**
     * configoption（{TuraIDC 配置项 id => qty 或子项 id}）→ TuraIDC config（{field => value}）。
     * 键/值与魔方财务同步配置项时的 upstream_id 一一对应；无法识别或隐藏（hidden=1）的配置项返回 null。
     *
     * @param  array<string, mixed>  $configOption
     * @return array<string, mixed>|null
     */
    private function buildConfigFromConfigOption(Product $product, array $configOption): ?array
    {
        $config = [];
        // present() 补出商品内唯一的 form_key：本方法产出的 config 会被
        // HandlesOrderCalculation 按 form_key 匹配，两边必须同一口径。
        $items = ProductConfigOptionPresenter::present($product->config_options);

        foreach ($configOption as $configId => $value) {
            $configId = (int) $configId;
            $matched = null;
            foreach ($items as $item) {
                $item = (array) $item;
                if ((int) ($item['id'] ?? 0) === $configId) {
                    $matched = $item;
                    break;
                }
            }

            if ($matched === null || $this->isHiddenConfigOption($matched)) {
                return null;
            }

            $field = $this->parseField($matched);
            if ($field === '' || $value === null || $value === '') {
                return null;
            }

            if ($this->matchesHiddenSubOption($matched, (string) $value)) {
                return null;
            }

            $config[$field] = (string) $value;
        }

        return $config;
    }

    /**
     * @param  array<string, mixed>  $option
     */
    private function isHiddenConfigOption(array $option): bool
    {
        $hidden = $option['hidden'] ?? 0;

        return $hidden === true || $hidden === 1 || $hidden === '1';
    }

    /**
     * @param  array<string, mixed>  $option
     */
    private function matchesHiddenSubOption(array $option, string $value): bool
    {
        $optionType = (int) ($option['option_type'] ?? -1);
        if (in_array($optionType, ProductConfigOptionPresenter::RANGE_OPTION_TYPES, true)) {
            return false;
        }

        $subs = is_array($option['sub'] ?? null) ? $option['sub'] : [];
        foreach ($subs as $sub) {
            if (! is_array($sub)) {
                continue;
            }
            $candidates = array_filter([
                isset($sub['id']) ? (string) $sub['id'] : null,
                isset($sub['option_name_first']) ? (string) $sub['option_name_first'] : null,
                isset($sub['value']) ? (string) $sub['value'] : null,
            ], static fn (?string $item): bool => $item !== null && $item !== '');

            if (in_array($value, $candidates, true) && $this->isHiddenConfigOption($sub)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 过滤掉商品配置中标记为 hidden=1 的字段，防止隐藏配置项参与差价计算或被篡改。
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function stripHiddenConfigFields(Product $product, array $config): array
    {
        if ($config === []) {
            return [];
        }

        $hiddenFields = [];
        foreach (ProductConfigOptionPresenter::present($product->config_options) as $item) {
            if (! $this->isHiddenConfigOption($item)) {
                continue;
            }

            foreach ([$this->parseField($item), trim((string) ($item['field'] ?? '')), trim((string) ($item['form_key'] ?? ''))] as $key) {
                if ($key !== '') {
                    $hiddenFields[$key] = true;
                }
            }
        }

        if ($hiddenFields === []) {
            return $config;
        }

        return array_diff_key($config, $hiddenFields);
    }

    /**
     * 旧配置：优先取下单账单 config_snapshot（normalizedConfig 形式）。
     *
     * @return array<string, mixed>
     */
    private function extractOldConfig(Service $service): array
    {
        $invoice = $service->invoice;
        if (! $invoice instanceof Invoice) {
            return [];
        }

        $snapshot = $invoice->config_snapshot;

        return is_array($snapshot) ? $snapshot : [];
    }

    /**
     * 增量合并配置快照：完整保留现有系统控制键（stock_reserved / fulfillment_pending / admin_manual 等），
     * 仅更新本次升级的业务配置项。
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function mergeConfigSnapshot(array $current, array $config): array
    {
        $safeConfig = array_diff_key($config, array_flip(self::PROTECTED_SNAPSHOT_KEYS));

        return array_merge($current, $safeConfig);
    }

    /**
     * 把新配置增量写回服务主账单 config_snapshot（完整保留所有系统控制键与历史展示键）。
     *
     * @param  array<string, mixed>  $config
     */
    private function persistConfigSnapshot(Service $service, array $config): void
    {
        DB::transaction(function () use ($service, $config): void {
            $invoice = (int) ($service->invoice_id ?? 0) > 0
                ? Invoice::query()->lockForUpdate()->find((int) $service->invoice_id)
                : $service->invoice()->lockForUpdate()->first();
            if (! $invoice instanceof Invoice) {
                return;
            }

            $current = is_array($invoice->config_snapshot ?? null) ? $invoice->config_snapshot : [];
            $invoice->forceFill([
                'config_snapshot' => self::mergeConfigSnapshot($current, $config),
            ])->save();
        });
    }

    /**
     * 已支付配置升级账单履约入口（供 PaymentService 支付回调/履约分发与余额支付共用）。
     */
    public function fulfillPaidConfigUpgradeInvoice(Invoice $invoice): bool
    {
        $invoice = $invoice->fresh(['order']) ?? $invoice;
        if ((int) $invoice->status !== InvoiceStatus::PAID
            || InvoiceType::normalize((string) $invoice->type) !== InvoiceType::UPGRADE) {
            return false;
        }

        $pricingSnapshot = is_array($invoice->config_pricing_snapshot ?? null) ? $invoice->config_pricing_snapshot : [];
        $meta = is_array($pricingSnapshot['meta'] ?? null) ? $pricingSnapshot['meta'] : [];
        if ((string) ($meta['kind'] ?? '') !== 'config_upgrade') {
            return false;
        }

        $config = $meta['config'] ?? data_get($invoice->config_snapshot ?? [], 'config');
        $serviceId = (int) ($invoice->service_id ?? 0);
        if (! is_array($config) || $serviceId <= 0) {
            return false;
        }

        return DB::transaction(function () use ($invoice, $serviceId, $config): bool {
            $lockedService = Service::query()->lockForUpdate()->find($serviceId);
            if (! $lockedService instanceof Service) {
                return false;
            }

            $mainInvoice = (int) ($lockedService->invoice_id ?? 0) > 0
                ? Invoice::query()->lockForUpdate()->find((int) $lockedService->invoice_id)
                : $lockedService->invoice()->lockForUpdate()->first();
            if ($mainInvoice instanceof Invoice) {
                $current = is_array($mainInvoice->config_snapshot ?? null) ? $mainInvoice->config_snapshot : [];
                $mainInvoice->forceFill([
                    'config_snapshot' => self::mergeConfigSnapshot($current, $config),
                ])->save();
            }

            if ((int) ($invoice->order_id ?? 0) > 0) {
                $lockedOrder = Order::query()->lockForUpdate()->find((int) $invoice->order_id);
                if ($lockedOrder instanceof Order
                    && in_array((int) $lockedOrder->status, [OrderStatus::PAID, OrderStatus::PROCESSING], true)) {
                    $lockedOrder->forceFill(['status' => OrderStatus::COMPLETED])->save();
                }
            }

            return true;
        });
    }

    /**
     * 创建配置升级账单（幂等：服务行锁串行化，同服务同配置的未付升级账单直接复用）。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $oldConfig
     * @param  array<string, mixed>  $configOption
     */
    private function createConfigUpgradeInvoice(
        User $user,
        Service $service,
        Product $product,
        array $config,
        array $oldConfig,
        float $amount,
        string $configHash,
        array $configOption,
    ): Invoice {
        $traceId = 'zjmf:'.(int) $user->id.':'.(int) $service->id.':config_upgrade';
        $amountFormatted = number_format($amount, 2, '.', '');
        $invoice = null;
        $createdNew = false;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $result = DB::transaction(function () use (
                $service,
                $product,
                $config,
                $oldConfig,
                $amountFormatted,
                $configHash,
                $configOption,
                $traceId,
            ): array {
                $lockedService = Service::query()->lockForUpdate()->find((int) $service->id);
                if (! $lockedService instanceof Service) {
                    throw new BusinessException('服务不存在');
                }
                if ((int) $lockedService->status !== ServiceStatus::ACTIVE) {
                    throw new BusinessException('仅已开通状态的服务支持配置升降级');
                }
                if (BillingCycle::normalize((string) ($lockedService->billing_cycle ?? '')) === BillingCycle::ON_TRIAL) {
                    throw new BusinessException('试用服务不支持配置升降级，请先完成转正续费');
                }

                $existing = Invoice::query()
                    ->where('user_id', (int) $lockedService->user_id)
                    ->where('service_id', (int) $lockedService->id)
                    ->where('type', InvoiceType::UPGRADE)
                    ->where('status', InvoiceStatus::UNPAID)
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();

                if ($existing instanceof Invoice) {
                    $meta = is_array($existing->config_pricing_snapshot ?? null)
                        ? ($existing->config_pricing_snapshot['meta'] ?? [])
                        : [];
                    if (($meta['kind'] ?? '') === 'config_upgrade'
                        && ($meta['configoption_hash'] ?? '') === $configHash
                        && number_format((float) ($existing->amount ?? 0), 2, '.', '') === $amountFormatted) {
                        return ['action' => 'reused', 'invoice' => $existing];
                    }

                    return ['action' => 'cancel', 'invoice_id' => (int) $existing->id];
                }

                $created = Invoice::query()->create([
                    'invoice_no' => Invoice::generateInvoiceNo(),
                    'user_id' => (int) $lockedService->user_id,
                    'product_id' => (int) $product->id,
                    'product_spec_snapshot' => $this->productDisplayName($product),
                    'product_type_snapshot' => (string) $product->product_type,
                    'service_id' => (int) $lockedService->id,
                    'type' => InvoiceType::UPGRADE,
                    'amount' => $amountFormatted,
                    'discount' => '0.00',
                    'paid_amount' => '0.00',
                    'billing_cycle' => (string) $lockedService->billing_cycle,
                    'quantity' => 1,
                    'config_snapshot' => [
                        'config' => $config,
                        'old_config' => $oldConfig,
                    ],
                    'config_pricing_snapshot' => [
                        'base_amount' => '0.00',
                        'config_amount' => $amountFormatted,
                        'setup_fee' => '0.00',
                        'items' => [[
                            'field' => 'config_upgrade',
                            'label' => '配置升降级',
                            'value_label' => $this->configDisplayLabel($config),
                            'amount' => $amountFormatted,
                        ]],
                        'meta' => [
                            'kind' => 'config_upgrade',
                            'mode' => 'host_config_upgrade',
                            'configoption_hash' => $configHash,
                            'config' => $config,
                            'old_config' => $oldConfig,
                            'configoption' => $configOption,
                        ],
                    ],
                    'status' => InvoiceStatus::UNPAID,
                    'due_date' => now()->addDays(7),
                    'trace_id' => $traceId,
                ]);

                $this->invoiceService->syncProjection($created);

                return ['action' => 'created', 'invoice' => $created];
            });

            if (in_array($result['action'], ['reused', 'created'], true)) {
                $invoice = $result['invoice'];
                $createdNew = $result['action'] === 'created';
                break;
            }

            $cancelInvoiceId = $result['invoice_id'];
            if ($cancelInvoiceId > 0) {
                $toCancel = Invoice::query()->find($cancelInvoiceId);
                if ($toCancel instanceof Invoice && (int) $toCancel->status === InvoiceStatus::UNPAID) {
                    $this->checkout->cancel($toCancel, [
                        'actor_type' => 'system',
                        'actor_user_id' => (int) $user->id,
                        'actor_name' => (string) ($user->email ?? 'system'),
                        'reason' => 'config_upgrade_invoice_replaced',
                    ]);
                }
            }
        }

        if (! $invoice instanceof Invoice) {
            throw new BusinessException('配置升级账单状态正在变更，请稍后重试', 40900);
        }

        if ($createdNew) {
            Log::info('[zjmf-upstream] 配置升级账单已创建', [
                'user_id' => (int) $user->id,
                'service_id' => (int) $service->id,
                'invoice_id' => (int) $invoice->id,
                'amount' => $amountFormatted,
            ]);
        }

        return $invoice;
    }

    /**
     * 解析配置项字段名（对齐 HandlesOrderCalculation::parseField）。
     *
     * @param  array<string, mixed>  $item
     */
    private function parseField(array $item): string
    {
        // 商品内唯一的 form_key 优先。上游 field 会被复用到规格无关的项上
        // （虚拟主机与 CDN 的全部配置项都是 cpu），用 field 会与官网提交的口径不一致。
        $formKey = trim((string) ($item['form_key'] ?? ''));
        if ($formKey !== '') {
            return $formKey;
        }

        $field = trim((string) ($item['field'] ?? ''));
        if ($field !== '') {
            return $field;
        }

        $type = (int) ($item['option_type'] ?? -1);
        $map = [
            4 => 'ip_num',
            5 => 'os',
            6 => 'cpu',
            7 => 'cpu',
            8 => 'memory',
            9 => 'memory',
            10 => 'bw',
            11 => 'bw',
            12 => 'area',
            13 => 'system_disk_size',
            14 => 'system_disk_size',
            16 => 'cpu',
            17 => 'memory',
            18 => 'bw',
            19 => 'system_disk_size',
        ];
        if (isset($map[$type])) {
            return $map[$type];
        }

        $source = (string) ($item['option_name'] ?? $item['spec_key'] ?? '');
        $parts = explode('|', $source);

        return trim((string) $parts[0]);
    }

    /**
     * 配置显示名（对齐 SiteProductQuoteService 的 product_spec_display 语义，简化取商品名）。
     */
    private function productDisplayName(Product $product): string
    {
        $custom = trim((string) ($product->custom_display_name ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return '商品 #'.$product->id;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function configDisplayLabel(array $config): string
    {
        if ($config === []) {
            return '配置变更';
        }

        return implode(' / ', array_map(
            static fn (string $key, mixed $value): string => $key.'='.(string) $value,
            array_keys($config),
            array_values($config)
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function failure(User $user, int $serviceId, string $action, \Throwable $exception): array
    {
        Log::warning('[zjmf-upstream] 升降级失败', [
            'user_id' => (int) $user->id,
            'service_id' => $serviceId,
            'action' => $action,
            'error' => $exception->getMessage(),
        ]);

        return ['status' => 400, 'msg' => (string) $exception->getMessage()];
    }
}
