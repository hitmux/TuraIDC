<?php

declare(strict_types=1);

namespace App\Services\Provisioning\Actions;

use App\Constants\BillingCycle;
use App\Constants\ServiceStatus;
use App\Enums\OrderStatusEnum;
use App\Enums\ServiceStatusEnum;
use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Upstream\ProviderKey;
use App\Support\ManualServiceStatusOverride;
use App\Support\SensitiveDataSanitizer;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 上游服务实例绑定、状态映射与检查点治理动作。
 *
 * 职责边界：
 * - 状态映射：将上游实例状态转换为强类型 `ServiceStatusEnum` 及对应订单状态 `OrderStatusEnum`；
 * - 幂等键治理：以 `upstream_host_id`、`upstream_invoice_id`、`upstream_provision_submit` 作为上游采购幂等边界，
 *   严禁在结果未确认或已生账单未拿实例 ID 时重下上游订单；
 * - 并发锁与事务边界：通过服务行锁 `lockForUpdate()` 落库结算检查点，清除未确认标记前通过订单开通锁
 *   `lock:order-provision:{orderId}` 核对快照未被并发修改；
 * - 上游失败边界：区分「上游已确认但本地落库异常」与「上游下单失败」，保留既有检查点防止队列重试重复扣款。
 */
final class BindUpstreamServiceAction
{
    private ?ServiceUpstreamBindingWriter $serviceBindingWriter = null;

    public function __construct(
        private ?PluginBindingResolver $bindingResolver = null,
        ?ServiceUpstreamBindingWriter $serviceBindingWriter = null,
    ) {
        $this->serviceBindingWriter = $serviceBindingWriter;
    }

    /**
     * 将上游实例状态字段映射为强类型服务状态枚举。
     *
     * @param  array<string, mixed>  $hostDetail
     */
    public function resolveServiceStatusFromUpstream(array $hostDetail): ServiceStatusEnum
    {
        return match (strtolower(trim((string) ($hostDetail['domainstatus'] ?? '')))) {
            'active', 'on', 'off', 'task', 'wait_reboot', 'paused' => ServiceStatusEnum::Active,
            'suspended', 'suspend' => ServiceStatusEnum::Suspended,
            'expired' => ServiceStatusEnum::Expired,
            'cancelled', 'deleted' => ServiceStatusEnum::Cancelled,
            default => ServiceStatusEnum::Pending,
        };
    }

    /**
     * 根据服务开通结果状态推导订单应流转到的目标状态。
     */
    public function resolveOrderStatusForServiceStatus(ServiceStatusEnum $serviceStatus): OrderStatusEnum
    {
        return $serviceStatus === ServiceStatusEnum::Active
            ? OrderStatusEnum::Completed
            : OrderStatusEnum::Processing;
    }

    /**
     * 解析上游交付实例的到期时间；上游未提供 `nextduedate` 时按本地计费周期或试用配置推算。
     *
     * @param  array<string, mixed>  $hostDetail
     */
    public function resolveServiceExpiry(array $hostDetail, Order $order): ?Carbon
    {
        $nextDueDate = $hostDetail['nextduedate'] ?? null;
        if (is_numeric($nextDueDate) && (int) $nextDueDate > 0) {
            return Carbon::createFromTimestamp((int) $nextDueDate, (string) config('app.timezone', 'UTC'));
        }

        // 试用：上游没给 nextduedate 时按本地配置的天数算，上游给了就以上游为准
        // （上游试用时长可能与本地展示不同，实例真实到期时间以上游为准）。
        if ((string) $order->billing_cycle === BillingCycle::ON_TRIAL) {
            $trialExpiry = $order->product instanceof Product
                ? $order->product->trialExpiry()
                : null;

            return $trialExpiry instanceof Carbon ? $trialExpiry : now()->addDay();
        }

        return BillingCycle::advance(now(), (string) $order->billing_cycle);
    }

    /**
     * 加密连接凭据缓存（禁止明文写入 provision_data 或日志）。
     *
     * @param  array<string, mixed>  $connection
     */
    public function encryptConnectionCache(array $connection): string
    {
        return Crypt::encryptString((string) json_encode([
            'hostname' => trim((string) ($connection['hostname'] ?? '')),
            'username' => trim((string) ($connection['username'] ?? '')),
            'password' => (string) ($connection['password'] ?? ''),
            'port' => (int) (($connection['port'] ?? 0) ?: 0),
            'internal_ip' => trim((string) ($connection['internal_ip'] ?? '')),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * 将上游开通成功结果原子提交到本地服务、上游绑定表与订单快照。
     *
     * @param  array<string, mixed>  $result
     * @param  callable(Service): void  $reconcileActiveOrder
     */
    public function commitProvisionSuccess(
        Order $order,
        Service $service,
        array $result,
        string $providerKey,
        int $supplierId,
        int $upstreamProductId,
        callable $reconcileActiveOrder,
    ): Service {
        /** @var array<string, mixed> $hostDetail */
        $hostDetail = is_array($result['host_detail'] ?? null) ? $result['host_detail'] : [];
        $requestedHost = (string) ($result['requested_host'] ?? '');
        $serviceStatus = $this->resolveServiceStatusFromUpstream($hostDetail);
        $markerService = $this->refreshProvisionServiceModel($service) ?? $service;
        $override = ManualServiceStatusOverride::forService($markerService);
        $resolvedUpstreamProductId = isset($result['upstream_product_id']) && is_numeric($result['upstream_product_id'])
            ? (int) $result['upstream_product_id']
            : $upstreamProductId;

        $provisionData = array_merge($this->latestServiceProvisionData($service), [
            'provider_key' => $providerKey,
            'supplier_id' => $supplierId,
            'requested_host' => $requestedHost !== '' ? $requestedHost : null,
            'upstream_invoice_id' => $result['upstream_invoice_id'] ?? null,
            'upstream_host_id' => $result['upstream_host_id'] ?? null,
            'upstream_host_ids' => $result['upstream_host_ids'] ?? null,
            'downstream_id' => $result['downstream_id'] ?? null,
            'upstream_product_id' => $resolvedUpstreamProductId,
            ...(isset($result['product_upstream_binding_id']) ? ['product_upstream_binding_id' => (int) $result['product_upstream_binding_id']] : []),
            'upstream_product_name' => trim((string) ($hostDetail['product_name'] ?? '')),
            'upstream_status' => (string) ($hostDetail['domainstatus'] ?? ''),
            'dedicated_ip' => (string) ($hostDetail['dedicatedip'] ?? ''),
            'assigned_ips' => is_array($hostDetail['assignedips'] ?? null) ? $hostDetail['assignedips'] : [],
            'host_config_option' => is_array($hostDetail['config_option'] ?? null) ? $hostDetail['config_option'] : [],
            'os' => (string) ($hostDetail['os'] ?? ''),
            'connection_secret' => $this->encryptConnectionCache([
                'hostname' => (string) ($hostDetail['domain'] ?? $requestedHost),
                'username' => (string) ($hostDetail['username'] ?? ''),
                'password' => (string) ($hostDetail['password'] ?? ''),
                'port' => (int) (($hostDetail['port'] ?? 0) ?: 0),
                'internal_ip' => (string) ($hostDetail['internalip'] ?? $hostDetail['privateip'] ?? ''),
            ]),
            'connection_cached_at' => now()->format('Y-m-d H:i:s'),
            'last_provisioned_at' => now()->format('Y-m-d H:i:s'),
        ]);
        unset(
            $provisionData['provision_error'],
            $provisionData['upstream_provision_local_attempt'],
            $provisionData['upstream_provision_landing_pending_at'],
        );
        $provisionData = ManualServiceStatusOverride::keepLegacyMarker($provisionData, $markerService);
        $persistedProvisionData = $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
        $resolvedServiceStatus = ManualServiceStatusOverride::resolveStatus($override, $serviceStatus->value);
        $resolvedSuspendedReason = ManualServiceStatusOverride::resolveSuspendedReason($override, null);
        $orderStatus = $resolvedServiceStatus === ServiceStatus::ACTIVE
            ? OrderStatusEnum::Completed
            : OrderStatusEnum::Processing;

        DB::transaction(function () use (
            $service,
            $order,
            $serviceStatus,
            $resolvedServiceStatus,
            $resolvedSuspendedReason,
            $orderStatus,
            $hostDetail,
            $requestedHost,
            $persistedProvisionData,
            $provisionData,
            $result,
            $supplierId,
            $resolvedUpstreamProductId,
            $reconcileActiveOrder,
        ): void {
            $product = $order->product instanceof Product ? $order->product : null;
            $serviceName = (string) ($service->name ?: $order->display_product_name ?: ($product !== null ? $product->name : '') ?: '未命名服务');

            $service->forceFill([
                'status' => $resolvedServiceStatus,
                'name' => $serviceName,
                'domain' => (string) ($hostDetail['domain'] ?? $requestedHost),
                'expires_at' => $serviceStatus === ServiceStatusEnum::Pending && empty($hostDetail['nextduedate'])
                    && is_string($result['upstream_host_id'] ?? null) && ! ctype_digit($result['upstream_host_id'])
                    ? $service->expires_at
                    : $this->resolveServiceExpiry($hostDetail, $order),
                'suspended_reason' => $resolvedSuspendedReason,
                'provision_data' => $persistedProvisionData,
            ])->save();

            $this->serviceBindingWriter()->recordProvisionAttempt(
                $service,
                $product,
                $provisionData,
                'success',
                null,
                [
                    'order_id' => (int) $order->id,
                    'order_no' => (string) $order->order_no,
                    'supplier_id' => $supplierId,
                    'upstream_product_id' => $resolvedUpstreamProductId,
                    'requested_host' => $result['requested_host'] ?? null,
                ],
                [
                    'upstream_invoice_id' => $result['upstream_invoice_id'] ?? null,
                    'upstream_host_id' => $result['upstream_host_id'] ?? null,
                    'upstream_host_ids' => $result['upstream_host_ids'] ?? null,
                ]
            );

            $order->forceFill([
                'service_id' => $service->id,
                'status' => $orderStatus->value,
                'service_snapshot' => $this->buildServiceSnapshot($service),
            ])->save();

            if ($resolvedServiceStatus === ServiceStatus::ACTIVE) {
                $reconcileActiveOrder($service);
            }
        });

        return $service;
    }

    /**
     * 处理「上游已确认交付但本地落库事务异常」的兜底收口：保留既有检查点并抛出不可自动重试异常。
     *
     * @param  array<string, mixed>  $result
     */
    public function handleConfirmedUpstreamLandingFailure(
        Order $order,
        Service $service,
        ?Service $freshService,
        array $result,
        \Throwable $exception,
    ): never {
        Log::error('[自动开通] 上游开通已确认但本地落库事务异常，保留现有检查点待人工/对账收口', [
            'order_id' => (int) $order->id,
            'service_id' => (int) $service->id,
            'message' => SensitiveDataSanitizer::sanitizeText($exception->getMessage()),
            'exception' => $exception::class,
        ]);

        $rawHostIds = array_merge(
            is_array($result['upstream_host_ids'] ?? null) ? $result['upstream_host_ids'] : [],
            [$result['upstream_host_id'] ?? null],
        );
        $hostIds = array_values(array_filter(
            array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $rawHostIds),
            static fn (int $id): bool => $id > 0,
        ));
        $this->persistPartialIdentifiers($freshService ?? $service, (int) ($result['upstream_invoice_id'] ?? 0), $hostIds, (int) $order->id);

        $current = $this->refreshProvisionServiceModel($service) ?? $service;
        $data = $this->latestServiceProvisionData($current);
        if ($this->resolveReusableServiceUpstreamServiceId($current) === null) {
            $data['upstream_provision_uncertain_at'] ??= now()->toDateTimeString();
        } else {
            $data['upstream_provision_landing_pending_at'] = now()->toDateTimeString();
        }
        $data['provision_error'] = '上游已确认交付，本地记录待核对';
        $current->forceFill([
            'provision_data' => $this->pluginBindingResolver()->sanitizeServiceProvisionData($data),
        ])->save();

        throw new ProvisionRetryNotAllowedException($data['provision_error']);
    }

    /**
     * 回写上游开通失败状态与错误审计记录，严格保留库内已有检查点，避免冲掉重试幂等标记。
     */
    public function recordProvisionFailure(
        Order $order,
        Service $service,
        \Throwable $exception,
        string $providerKey,
        int $supplierId,
        int $upstreamProductId,
    ): string {
        $message = $exception instanceof BusinessException
            ? $exception->getMessage()
            : '上游开通失败，请检查供应商配置或日志';

        // 失败回写取数据库最新值：驱动在失败前可能已经落过检查点
        // （upstream_invoice_id / upstream_host_id / downstream_token），
        // 用调用方手里的旧快照整段覆盖会把它们抹掉，重试就只能重开一单。
        $provisionData = array_merge($this->latestServiceProvisionData($service), [
            'provider_key' => $providerKey,
            'supplier_id' => $supplierId,
            'upstream_product_id' => $upstreamProductId,
            'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            'provision_error' => $message,
        ]);

        if (! $exception instanceof ProvisionRetryNotAllowedException
            && empty($provisionData['upstream_provision_submit'])
            && empty($provisionData['upstream_provision_uncertain_at'])
            && empty($provisionData['upstream_provision_landing_pending_at'])) {
            unset($provisionData['upstream_provision_local_attempt']);
        }

        $markerService = $this->refreshProvisionServiceModel($service) ?? $service;
        $override = ManualServiceStatusOverride::forService($markerService);
        $provisionData = ManualServiceStatusOverride::keepLegacyMarker($provisionData, $markerService);
        $persistedProvisionData = $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
        $resolvedServiceStatus = ManualServiceStatusOverride::resolveStatus($override, ServiceStatusEnum::Pending->value);
        $resolvedSuspendedReason = ManualServiceStatusOverride::resolveSuspendedReason($override, mb_substr($message, 0, 200));
        $service->forceFill([
            'status' => $resolvedServiceStatus,
            'suspended_reason' => $resolvedSuspendedReason,
            'provision_data' => $persistedProvisionData,
        ])->save();

        $this->serviceBindingWriter()->recordProvisionAttempt(
            $service,
            $order->product instanceof Product ? $order->product : null,
            $provisionData,
            'failed',
            $message,
            [
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'supplier_id' => $supplierId,
                'upstream_product_id' => $upstreamProductId,
            ]
        );

        $order->forceFill([
            'service_id' => $service->id,
            'status' => OrderStatusEnum::Processing->value,
            'service_snapshot' => $this->buildServiceSnapshot($service),
        ])->save();

        Log::error('[自动开通] 支付后上游开通失败', [
            'order_id' => $order->id,
            'order_no' => $order->order_no,
            'service_id' => $service->id,
            'supplier_id' => $supplierId,
            'upstream_product_id' => $upstreamProductId,
            'message' => $message,
            'raw_message' => SensitiveDataSanitizer::sanitizeText($exception->getMessage()),
            'exception' => $exception::class,
        ]);

        return $message;
    }

    /**
     * 通用上游购物车结算前在服务行锁内写入提交幂等标记与未确认时间戳。
     *
     * 锁边界：`services` 主键 `lockForUpdate()` 事务内校验无残留提交记录后再写入 `upstream_provision_submit`。
     */
    public function beginGenericSettlement(
        ?Service $service,
        Order $order,
        string $hostname,
        string $providerKey,
        int $supplierId,
        int $upstreamProductId,
    ): void {
        if (! $service instanceof Service || ! $service->exists) {
            return;
        }

        DB::transaction(function () use ($service, $order, $hostname, $providerKey, $supplierId, $upstreamProductId): void {
            /** @var Service $locked */
            $locked = Service::query()->lockForUpdate()->findOrFail($service->id);
            $this->assertNoUnresolvedUpstreamInvoice($locked);
            $data = $this->serviceProvisionData($locked, includeSecrets: true);
            throw_if(
                ! empty($data['upstream_provision_submit']) || $this->resolveReusableServiceUpstreamServiceId($locked) !== null,
                new ProvisionRetryNotAllowedException('已有上游开通尝试，请先核实原订单')
            );
            $data['provider_key'] = $providerKey;
            $data['upstream_provision_submit'] = [
                'id' => (string) Str::uuid(),
                'supplier_id' => $supplierId,
                'upstream_product_id' => $upstreamProductId,
                'order_id' => (int) $order->id,
                'hostname' => $hostname,
            ];
            $data['upstream_provision_uncertain_at'] = now()->toDateTimeString();
            $data['upstream_provision_uncertain_reason'] = '等待确认购物车结算及付款结果';
            $locked->forceFill([
                'provision_data' => $this->pluginBindingResolver()->sanitizeServiceProvisionData($data),
            ])->save();
        });
    }

    /**
     * 上游 checkout 成功后立即落库 `upstream_invoice_id` 检查点，防止后续步骤失败触发队列重复下单。
     */
    public function checkpointUpstreamInvoice(
        ?Service $service,
        int $upstreamInvoiceId,
        string $providerKey,
        int $supplierId,
        int $upstreamProductId,
    ): void {
        if ($upstreamInvoiceId <= 0 || ! $service instanceof Service || ! $service->exists) {
            return;
        }

        $freshService = $service->fresh() ?? $service;

        $freshService->forceFill([
            'provision_data' => array_merge($this->serviceProvisionData($freshService), [
                'provider_key' => $providerKey,
                'supplier_id' => $supplierId,
                'upstream_product_id' => $upstreamProductId,
                'upstream_invoice_id' => $upstreamInvoiceId,
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            ]),
        ])->save();

        // 让调用方手里的实例与库内保持一致，避免后续基于旧内存值判断
        $service->setAttribute('provision_data', $freshService->provision_data);
    }

    /**
     * 内置驱动开通「部分成功」时立即持久化已获得的上游账单 ID / 实例 ID 标识。
     *
     * @param  list<int>  $hostIds
     */
    public function persistPartialIdentifiers(?Service $service, int $invoiceId, array $hostIds, int $orderId): void
    {
        if (! $service instanceof Service || ($invoiceId <= 0 && $hostIds === [])) {
            return;
        }

        try {
            $latest = $service->fresh() ?? $service;
            $provisionData = $this->serviceProvisionData($latest);
            /** @var array<string, mixed> $payload */
            $payload = [
                'last_provision_attempt_at' => now()->format('Y-m-d H:i:s'),
            ];

            if ($invoiceId > 0 && (int) ($provisionData['upstream_invoice_id'] ?? 0) <= 0) {
                $payload['upstream_invoice_id'] = $invoiceId;
            }

            if ($hostIds !== []) {
                $existingHostIds = is_array($provisionData['upstream_host_ids'] ?? null)
                    ? array_map(intval(...), $provisionData['upstream_host_ids'])
                    : [];
                $payload['upstream_host_ids'] = array_values(array_unique(array_merge($existingHostIds, $hostIds)));

                if ((int) ($provisionData['upstream_host_id'] ?? 0) <= 0) {
                    $payload['upstream_host_id'] = $hostIds[0];
                }
            }

            $service->forceFill([
                'provision_data' => array_merge($provisionData, $payload),
            ])->save();

            Log::warning('[自动开通] 上游开通部分成功，已落库上游账单/实例标识，重试需先按标识回查幂等', [
                'order_id' => $orderId,
                'service_id' => (int) $service->id,
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_ids' => $hostIds,
            ]);
        } catch (\Throwable $persistException) {
            Log::error('[自动开通] 上游开通部分成功的标识落库失败，存在重复下单风险，请人工核实上游账单', [
                'order_id' => $orderId,
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_ids' => $hostIds,
                'message' => $persistException->getMessage(),
                'exception' => $persistException::class,
            ]);
        }
    }

    /**
     * 上游采购前两道幂等闸门：存在未确认尝试或有账单无实例 ID 时拒绝再次下单。
     */
    public function assertNoUnresolvedUpstreamInvoice(Service $service): void
    {
        $provisionData = $this->serviceProvisionData($service);
        $upstreamInvoiceId = (int) ($provisionData['upstream_invoice_id'] ?? 0);
        $upstreamHostId = $this->resolveServiceUpstreamServiceId($service)
            ?? $this->nonBlank($provisionData['upstream_host_id'] ?? null);
        $uncertainAt = trim((string) ($provisionData['upstream_provision_uncertain_at'] ?? ''));

        // 魔方财务驱动在供应商购物车锁内核查原账单和实例，自行阻止重复结算。
        if ($this->canReconcileUpstreamProvision($service)) {
            return;
        }

        throw_if(
            $uncertainAt !== '',
            new ProvisionRetryNotAllowedException(sprintf(
                '上次上游开通（%s）结果未确认，已停止自动下单：请先到上游核实是否已生成订单，确认没有后由管理员发起开通',
                $uncertainAt
            ))
        );

        throw_if(
            $upstreamInvoiceId > 0 && $upstreamHostId === null,
            new ProvisionRetryNotAllowedException('已创建上游账单但未取得实例标识，请先核实上游账单状态后再处理，禁止直接重新下单')
        );
    }

    /**
     * 判断当前服务是否允许走魔方财务驱动的上游开通对账（而非阻断）。
     */
    public function canReconcileUpstreamProvision(Service $service): bool
    {
        $data = $this->serviceProvisionData($service);

        return ($data['provider_key'] ?? '') === ProviderKey::ZJMF_FINANCE_API
            && (! empty($data['upstream_provision_uncertain_at'])
                || $this->resolveReusableServiceUpstreamServiceId($service) === null)
            && ((int) ($data['upstream_invoice_id'] ?? 0) > 0 || ! empty($data['upstream_provision_submit']));
    }

    /**
     * 管理员核实上游未建单后清除未确认标记；并发修改或订单开通锁被占用时拒绝清除。
     *
     * @param  callable(int): Lock  $orderLockFactory
     */
    public function clearUpstreamProvisionUncertainty(Service $service, callable $orderLockFactory, string $reason = ''): Service
    {
        $orderId = (int) $service->order_id;
        if ($orderId <= 0) {
            return $this->clearConfirmedProvisionAttempt($service->fresh() ?? $service, $reason);
        }

        $cleared = $orderLockFactory($orderId)->get(function () use ($service, $reason): Service {
            $current = $service->fresh() ?? $service;
            foreach (['upstream_provision_local_attempt', 'upstream_provision_submit', 'upstream_provision_uncertain_at', 'upstream_invoice_id'] as $key) {
                throw_if(
                    data_get($current->provision_data, $key) !== data_get($service->provision_data, $key),
                    new ProvisionRetryNotAllowedException('上次开通记录已变化，请重新核实上游结果')
                );
            }

            return $this->clearConfirmedProvisionAttempt($current, $reason);
        });

        throw_if(! $cleared instanceof Service, new ProvisionRetryNotAllowedException('开通正在处理，请稍后重新核实上游结果'));

        return $cleared;
    }

    public function resolveServiceUpstreamServiceId(Service $service): ?string
    {
        return $this->nonBlank($this->pluginBindingResolver()->upstreamServiceIdForService($service));
    }

    public function resolveReusableServiceUpstreamServiceId(Service $service): ?string
    {
        // 与 assertNoUnresolvedUpstreamInvoice 保持同一口径——
        // 绑定缺失时回退 provision_data['upstream_host_id']（部分成功时已持久化的上游标识），
        // 保证这类服务在重试时先按标识回查上游幂等，而不是跳过回查直接重走购物车造成重复开通。
        $bound = $this->nonBlank($this->pluginBindingResolver()->upstreamServiceIdForService($service));
        if ($bound !== null) {
            return $bound;
        }

        return $this->nonBlank($this->serviceProvisionData($service)['upstream_host_id'] ?? null);
    }

    /**
     * 读取服务当前绑定的 provision_data（合并绑定投影并按需脱敏）。
     *
     * @return array<string, mixed>
     */
    public function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $rawProvisionData = $service->getAttribute('provision_data');
        /** @var array<string, mixed> $legacy */
        $legacy = is_array($rawProvisionData) ? $rawProvisionData : [];
        $projection = $this->pluginBindingResolver()->serviceProvisionProjection($service, $includeSecrets);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return $includeSecrets
            ? $provisionData
            : $this->pluginBindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    /**
     * 以数据库最新记录为基线读取 provision_data，防止冲掉驱动中途写入的检查点。
     *
     * @return array<string, mixed>
     */
    public function latestServiceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        if (! $service->exists || (int) $service->getKey() <= 0) {
            return $this->serviceProvisionData($service, $includeSecrets);
        }

        $latest = Service::query()->find((int) $service->getKey());

        return $this->serviceProvisionData(
            $latest instanceof Service ? $latest : $service,
            $includeSecrets
        );
    }

    /**
     * 安全刷新真实落库的 Service 模型（兼容测试中的匿名子类）。
     */
    public function refreshProvisionServiceModel(?Service $service): ?Service
    {
        if (! $service instanceof Service) {
            return null;
        }

        if ($service::class !== Service::class || ! $service->exists || (int) $service->getKey() <= 0) {
            return $service;
        }

        $latest = Service::query()->find((int) $service->getKey());

        return $latest instanceof Service ? $latest : $service;
    }

    /**
     * @return array{instance_id: int, hostname: string}
     */
    public function buildServiceSnapshot(Service $service): array
    {
        return [
            'instance_id' => (int) $service->id,
            'hostname' => (string) ($service->domain ?? ''),
        ];
    }

    private function clearConfirmedProvisionAttempt(Service $service, string $reason): Service
    {
        $provisionData = $this->serviceProvisionData($service, includeSecrets: true);
        throw_if(
            $this->resolveReusableServiceUpstreamServiceId($service) !== null,
            new ProvisionRetryNotAllowedException('已有明确的上游实例 ID，请先核对或绑定原实例，禁止直接清除重试开通')
        );
        $previousUncertainAt = trim((string) ($provisionData['upstream_provision_uncertain_at'] ?? ''));
        $previousInvoiceId = (int) ($provisionData['upstream_invoice_id'] ?? 0);
        $previousSubmit = $provisionData['upstream_provision_submit'] ?? null;

        if (! empty($previousSubmit)) {
            $history = is_array($provisionData['upstream_provision_submit_history'] ?? null)
                ? $provisionData['upstream_provision_submit_history']
                : [];
            $history[] = [
                'submit' => $previousSubmit,
                'cleared_at' => now()->format('Y-m-d H:i:s'),
                'reason' => $reason,
            ];
            $provisionData['upstream_provision_submit_history'] = array_slice($history, -20);
            unset($provisionData['upstream_provision_submit']);
        }

        foreach ([
            'upstream_provision_uncertain_at',
            'upstream_provision_uncertain_reason',
            'provision_error',
        ] as $key) {
            unset($provisionData[$key]);
        }

        // 没有实例标识时，残留的上游账单号本身就在拦路；管理员核实过上游无单，一并清掉。
        unset($provisionData['upstream_invoice_id'], $provisionData['upstream_host_ids'], $provisionData['upstream_provision_local_attempt']);

        $service->forceFill([
            'provision_data' => $this->pluginBindingResolver()->sanitizeServiceProvisionData(
                ManualServiceStatusOverride::keepLegacyMarker($provisionData, $service)
            ),
            'suspended_reason' => ManualServiceStatusOverride::resolveSuspendedReason(
                ManualServiceStatusOverride::forService($service),
                null
            ),
        ])->save();

        Log::warning('[自动开通] 管理员确认上游未生成订单，已清除未确认标记', [
            'service_id' => (int) $service->id,
            'previous_uncertain_at' => $previousUncertainAt,
            'previous_upstream_invoice_id' => $previousInvoiceId,
            'had_submit_marker' => ! empty($previousSubmit),
            'reason' => $reason,
        ]);

        return $service;
    }

    private function nonBlank(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized !== '' ? $normalized : null;
    }

    private function pluginBindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= new PluginBindingResolver;
    }

    private function serviceBindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->serviceBindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }
}
