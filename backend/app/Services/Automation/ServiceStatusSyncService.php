<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Constants\OrderStatus;
use App\Constants\ProductType;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Supplier;
use App\Services\Finance\ServiceDeletionEvidenceService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\Provisioning\ProvisionService;
use App\Services\Upstream\Contracts\ProvidesBatchStatusSync;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Drivers\HostingPanelApi\HostingPanelApiTransport;
use App\Services\Upstream\ProviderResolver;
use App\Support\LocalRenewalBillingPolicy;
use App\Support\ManualServiceStatusOverride;
use App\Support\SensitiveDataSanitizer;
use App\Support\ServiceHostname;
use App\Support\UpstreamInstanceId;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ServiceStatusSyncService
{
    private const DEFAULT_SERVICE_CHUNK_SIZE = 100;

    public const SYNC_FAST_PROVISIONING = 'fast_provisioning';

    public const SYNC_ACTIVE_INVENTORY = 'active_inventory';

    private const DEFAULT_SUPPLIER_REQUEST_CHUNK_SIZE = 10;

    private const RUNTIME_UNAVAILABLE_UPSTREAM_STATUSES = ['suspended', 'cancelled', 'deleted'];

    private const RUNTIME_OPERATION_NOT_ALLOWED_KEYWORDS = [
        '不能执行该操作',
        '无法执行该操作',
        '该操作无法执行',
        '当前状态不允许执行该操作',
    ];

    private const RUNTIME_HOST_MISSING_KEYWORDS = [
        '主机不存在',
        'host not found',
    ];

    public function __construct(
        private ProviderResolver $providerResolver,
        private ?PluginBindingResolver $bindingResolver = null,
        private ?ServiceUpstreamBindingWriter $bindingWriter = null,
    ) {}

    public function handle(
        int $serviceChunkSize = self::DEFAULT_SERVICE_CHUNK_SIZE,
        int $supplierRequestChunkSize = self::DEFAULT_SUPPLIER_REQUEST_CHUNK_SIZE,
        array $excludedProviderKeys = [],
        ?array $onlyServiceIds = null,
    ): array {
        $summary = [
            'scanned' => 0,
            'synced' => 0,
            'failed' => 0,
            'skipped' => 0,
            'failures' => [],
        ];

        Service::query()
            ->select(['services.id', 'services.name', 'services.domain', 'services.status', 'services.provision_data', 'services.expires_at', 'services.product_id'])
            ->join('products', 'services.product_id', '=', 'products.id')
            ->whereIn('services.status', [
                ServiceStatus::PENDING,
                ServiceStatus::ACTIVE,
                ServiceStatus::SUSPENDED,
                ServiceStatus::EXPIRED,
            ])
            ->when($onlyServiceIds !== null, fn ($query) => $query->whereKey($onlyServiceIds))
            ->tap(fn ($query) => $this->applySyncableUpstreamBindingScope($query, null, $excludedProviderKeys))
            ->chunkById(max(1, $serviceChunkSize), function (EloquentCollection $services) use (&$summary, $supplierRequestChunkSize) {
                $summary['scanned'] += $services->count();
                $this->syncChunk($services, max(1, $supplierRequestChunkSize), $summary);
            }, 'services.id', 'id');

        return $summary;
    }

    public function handleProvider(
        string $providerKey,
        int $serviceChunkSize = self::DEFAULT_SERVICE_CHUNK_SIZE,
        int $supplierRequestChunkSize = self::DEFAULT_SUPPLIER_REQUEST_CHUNK_SIZE,
        ?array $onlyServiceIds = null,
        ?string $scope = null,
    ): array {
        $summary = [
            'scanned' => 0,
            'synced' => 0,
            'failed' => 0,
            'skipped' => 0,
            'failures' => [],
        ];

        $normalizedProviderKey = trim($providerKey);
        if ($normalizedProviderKey === '') {
            return $summary;
        }

        $query = Service::query()
            ->select(['services.id', 'services.name', 'services.domain', 'services.status', 'services.provision_data', 'services.expires_at', 'services.product_id'])
            ->join('products', 'services.product_id', '=', 'products.id')
            ->whereIn('services.status', [
                ServiceStatus::PENDING,
                ServiceStatus::ACTIVE,
                ServiceStatus::SUSPENDED,
                ServiceStatus::EXPIRED,
            ])
            ->when($onlyServiceIds !== null, fn ($query) => $query->whereKey($onlyServiceIds))
            ->tap(fn ($query) => $this->applySyncableUpstreamBindingScope($query, $normalizedProviderKey));

        if ($scope !== null) {
            $this->applyStatusPollingScope($query, $scope);
        }

        if ($scope === self::SYNC_ACTIVE_INVENTORY && $onlyServiceIds === null) {
            // 活动实例每次只扫描 20 台；轮询位置独立于快速补 IP 和失败重试。
            $cursorKey = 'scheduled-service-active-cursor:'.$normalizedProviderKey;
            $cursor = (int) Cache::get($cursorKey, 0);
            $batch = (clone $query)->where('services.id', '>', $cursor)->orderBy('services.id')->limit(20)->get();
            if ($batch->isEmpty() && $cursor > 0) {
                $batch = $query->orderBy('services.id')->limit(20)->get();
            }

            if ($batch->isNotEmpty()) {
                $summary['scanned'] = $batch->count();
                $this->syncChunk($batch, max(1, $supplierRequestChunkSize), $summary);
                Cache::forever($cursorKey, (int) $batch->last()->id);
            }

            return $summary;
        }

        $query->chunkById(max(1, $serviceChunkSize), function (EloquentCollection $services) use (&$summary, $supplierRequestChunkSize) {
            $summary['scanned'] += $services->count();
            $this->syncChunk($services, max(1, $supplierRequestChunkSize), $summary);
        }, 'services.id', 'id');

        return $summary;
    }

    private function applyStatusPollingScope($query, string $scope): void
    {
        $query->leftJoin('third_product_groups as service_group', 'service_group.id', '=', 'products.product_group_id')
            ->leftJoin('second_product_groups as service_parent', 'service_parent.id', '=', 'service_group.second_product_group_id')
            ->leftJoin('first_product_groups as service_root', 'service_root.id', '=', 'service_parent.first_product_group_id');

        $hasDedicatedIp = static function ($ipQuery): void {
            $ipQuery->selectRaw('1')->from('service_connection_snapshots')
                ->whereColumn('service_connection_snapshots.service_id', 'services.id')
                ->where('connection_type', 'default')
                ->whereNotNull('ip_address')
                ->whereRaw("TRIM(ip_address) <> ''");
        };
        $eligibleActive = static function ($active) use ($hasDedicatedIp, $scope): void {
            $active->where('services.status', ServiceStatus::ACTIVE)
                ->whereRaw(
                    "COALESCE(NULLIF(TRIM(service_root.product_type), ''),"
                    .' CASE WHEN service_root.code = ? THEN ? END,'
                    ." NULLIF(TRIM(products.product_type), ''), products.service_type_code, '') <> ?",
                    [ProductType::DOMAIN, ProductType::CLOUD_DESKTOP, ProductType::CLOUD_DESKTOP],
                );
            if ($scope === self::SYNC_FAST_PROVISIONING) {
                $active->whereNotExists($hasDedicatedIp);
            } else {
                $active->whereExists($hasDedicatedIp);
            }
        };

        if ($scope === self::SYNC_FAST_PROVISIONING) {
            $query->where(fn ($fast) => $fast->where('services.status', ServiceStatus::PENDING)->orWhere($eligibleActive));

            return;
        }

        $query->where($eligibleActive);
    }

    /**
     * @param  EloquentCollection<int, Service>  $services
     */
    public function syncServices(
        EloquentCollection $services,
        int $supplierRequestChunkSize = self::DEFAULT_SUPPLIER_REQUEST_CHUNK_SIZE,
    ): array {
        $summary = [
            'scanned' => $services->count(),
            'synced' => 0,
            'failed' => 0,
            'skipped' => 0,
            'failures' => [],
        ];

        $syncableServices = $services
            ->filter(fn (Service $service) => $this->isSyncableService($service))
            ->values();

        $summary['skipped'] += $services->count() - $syncableServices->count();

        if ($syncableServices->isEmpty()) {
            return $summary;
        }

        $this->syncChunk(new EloquentCollection($syncableServices->all()), max(1, $supplierRequestChunkSize), $summary);

        return $summary;
    }

    /**
     * @param  EloquentCollection<int, Service>  $services
     */
    private function syncChunk(EloquentCollection $services, int $supplierRequestChunkSize, array &$summary): void
    {
        $serviceIds = $services->pluck('id')->all();
        $serviceProductMap = Service::query()
            ->whereIn('id', $serviceIds)
            ->with([
                'product',
                'order:id,config_snapshot',
            ])
            ->get()
            ->keyBy('id');

        $supplierIds = collect($services)
            ->map(function (Service $service) use ($serviceProductMap): int {
                $serviceWithProduct = $serviceProductMap->get($service->id);

                return $this->resolveSupplierId($service, $serviceWithProduct?->product);
            })
            ->filter(fn (int $supplierId): bool => $supplierId > 0)
            ->unique()
            ->values()
            ->all();

        $suppliers = Supplier::query()
            ->enabled()
            ->whereIn('id', $supplierIds)
            ->get()
            ->map(fn (Supplier $supplier): Supplier => $this->bindingResolver()->supplierWithRuntimeCredentials($supplier))
            ->keyBy('id');

        collect($services)
            ->groupBy(function (Service $service) use ($serviceProductMap): int {
                $serviceWithProduct = $serviceProductMap->get($service->id);

                return $this->resolveSupplierId($service, $serviceWithProduct?->product);
            })
            ->each(function (Collection $group, int|string $supplierId) use ($suppliers, $supplierRequestChunkSize, $serviceProductMap, &$summary): void {
                $supplier = $suppliers->get((int) $supplierId);

                if (! $supplier instanceof Supplier) {
                    foreach ($group as $service) {
                        $this->recordSyncFailure($summary, $service, (int) $supplierId, '供应商不可用或已停用');
                    }

                    Log::warning('[定时任务] 用户产品状态同步跳过：供应商不可用', [
                        'supplier_id' => (int) $supplierId,
                        'service_ids' => $group->pluck('id')->values()->all(),
                    ]);

                    return;
                }

                $this->syncSupplierServices($supplier, $group->values(), $supplierRequestChunkSize, $summary, $serviceProductMap);
            });
    }

    private function isSyncableService(Service $service): bool
    {
        $hostId = $this->resolveHostId($service);

        return $this->providerResolver->resolveForService($service)->supports(ProvidesStatusSync::class)
            && $hostId !== null
            && in_array((int) $service->status, [
                ServiceStatus::PENDING,
                ServiceStatus::ACTIVE,
                ServiceStatus::SUSPENDED,
                ServiceStatus::EXPIRED,
            ], true);
    }

    private function syncSupplierServices(
        Supplier $supplier,
        Collection $services,
        int $supplierRequestChunkSize,
        array &$summary,
        Collection $serviceProductMap,
    ): void {
        $provider = $this->providerResolver->resolveForSupplier($supplier);
        if (! $provider->supports(ProvidesStatusSync::class)) {
            $summary['skipped'] += $services->count();

            return;
        }
        $providerKey = trim((string) ($provider->key() ?? $provider->rawKey() ?? ''));

        $statusSync = $provider->require(ProvidesStatusSync::class, '当前供应商不支持状态同步');

        if ($statusSync instanceof ProvidesBatchStatusSync) {
            $this->syncSupplierServicesThroughPlugin($statusSync, $supplier, $services, $supplierRequestChunkSize, $summary, $serviceProductMap);

            return;
        }

        try {
            $jwt = $statusSync->login($supplier);
        } catch (\Throwable $exception) {
            foreach ($services as $service) {
                $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());
            }

            Log::error('[定时任务] 用户产品状态同步失败：供应商登录失败', [
                'supplier_id' => $supplier->id,
                'service_ids' => $services->pluck('id')->values()->all(),
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return;
        }

        $rateLimited = false;

        $services
            ->chunk($supplierRequestChunkSize)
            ->each(function (Collection $batch) use ($statusSync, $supplier, $serviceProductMap, $providerKey, &$jwt, &$summary, &$rateLimited): void {
                if ($rateLimited) {
                    // 已判定限流：剩余分片不再发请求，等冷却后下一轮再同步
                    $summary['skipped'] += $batch->count();

                    return;
                }

                try {
                    $requestResult = $this->executeBatchRequests($statusSync, $supplier, $batch, $jwt);
                    $jwt = $requestResult['jwt'];
                    $responses = $requestResult['responses'];
                } catch (\Throwable $exception) {
                    if ($this->isEdgeRateLimited($exception)) {
                        $rateLimited = true;

                        foreach ($batch as $service) {
                            if ($service instanceof Service) {
                                $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());
                            }
                        }

                        Log::error('[定时任务] 用户产品状态同步熔断：上游边缘网关限流，本轮剩余主机不再请求', [
                            'supplier_id' => $supplier->id,
                            'service_ids' => $batch->pluck('id')->values()->all(),
                            'message' => $exception->getMessage(),
                        ]);

                        return;
                    }

                    foreach ($batch as $service) {
                        if ($service instanceof Service) {
                            $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());
                        }
                    }

                    Log::error('[定时任务] 用户产品状态同步失败：批量请求异常', [
                        'supplier_id' => $supplier->id,
                        'service_ids' => $batch->pluck('id')->values()->all(),
                        'message' => $exception->getMessage(),
                        'exception' => $exception::class,
                    ]);

                    return;
                }

                foreach ($batch as $service) {
                    if (! $service instanceof Service) {
                        continue;
                    }

                    try {
                        $hydratedService = $serviceProductMap->get($service->id);
                        if ($hydratedService instanceof Service) {
                            $service->setRelation('product', $hydratedService->product);
                            $service->setRelation('order', $hydratedService->order);
                        }

                        $host = $this->extractHostPayload($responses['detail_'.$service->id] ?? [], $providerKey);
                        $runtime = $this->extractRuntimePayload($responses['runtime_'.$service->id] ?? [], $service, $host, $providerKey);
                        if ($runtime['error'] !== null) {
                            $this->logRuntimeDegraded($service, $supplier, $runtime['error']);
                        }

                        $this->syncServiceSnapshot($service, (int) $supplier->id, $host, $runtime['payload'], $runtime['error']);
                        $summary['synced']++;
                    } catch (\Throwable $exception) {
                        $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());

                        Log::warning('[定时任务] 用户产品状态同步失败', [
                            'service_id' => $service->id,
                            'supplier_id' => $supplier->id,
                            'host_id' => $this->resolveHostId($service),
                            'message' => $exception->getMessage(),
                            'exception' => $exception::class,
                        ]);
                    }
                }
            });
    }

    private function syncSupplierServicesThroughPlugin(
        object $statusSync,
        Supplier $supplier,
        Collection $services,
        int $supplierRequestChunkSize,
        array &$summary,
        Collection $serviceProductMap,
    ): void {
        $rateLimited = false;

        $services
            ->chunk($supplierRequestChunkSize)
            ->each(function (Collection $batch) use ($statusSync, $supplier, $serviceProductMap, $supplierRequestChunkSize, &$summary, &$rateLimited): void {
                if ($rateLimited) {
                    // 已判定限流：剩余分片不再发请求，等冷却后下一轮再同步
                    $summary['skipped'] += $batch->count();

                    return;
                }

                try {
                    $requestResult = $statusSync->syncServiceStatuses(
                        $supplier,
                        $this->buildPluginStatusSyncItems($batch),
                        $supplierRequestChunkSize
                    );
                    $responses = is_array($requestResult['services'] ?? null) ? $requestResult['services'] : [];
                } catch (\Throwable $exception) {
                    if ($this->isEdgeRateLimited($exception)) {
                        $rateLimited = true;

                        foreach ($batch as $service) {
                            if ($service instanceof Service) {
                                $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());
                            }
                        }

                        Log::error('[定时任务] 用户产品状态同步熔断：上游边缘网关限流，本轮剩余主机不再请求', [
                            'supplier_id' => $supplier->id,
                            'service_ids' => $batch->pluck('id')->values()->all(),
                            'message' => $exception->getMessage(),
                        ]);

                        return;
                    }

                    foreach ($batch as $service) {
                        if ($service instanceof Service) {
                            $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());
                        }
                    }

                    Log::error('[定时任务] 用户产品状态同步失败：插件批量请求异常', [
                        'supplier_id' => $supplier->id,
                        'service_ids' => $batch->pluck('id')->values()->all(),
                        'message' => $exception->getMessage(),
                        'exception' => $exception::class,
                    ]);

                    return;
                }

                foreach ($batch as $service) {
                    if (! $service instanceof Service) {
                        continue;
                    }

                    try {
                        $hydratedService = $serviceProductMap->get($service->id);
                        if ($hydratedService instanceof Service) {
                            $service->setRelation('product', $hydratedService->product);
                            $service->setRelation('order', $hydratedService->order);
                        }

                        $response = $responses[$service->id] ?? $responses[(string) $service->id] ?? [];
                        if (! is_array($response) || $response === []) {
                            throw new BusinessException('状态同步失败：插件未返回服务结果', 42200);
                        }

                        $error = trim((string) ($response['error'] ?? ''));
                        if ($error !== '') {
                            throw new BusinessException($error, 42200);
                        }

                        $host = is_array($response['host'] ?? null) ? $response['host'] : [];
                        $runtime = is_array($response['runtime'] ?? null) ? $response['runtime'] : [];
                        $runtimeError = trim((string) ($response['runtime_error'] ?? ''));

                        // 实例详情是主数据：上游没返回实例数据说明实例读不到（已删除/不存在），
                        // 必须判失败，不能被「电源状态失败降级为仅同步详情」的规则吞掉。
                        if ($host === []) {
                            throw new BusinessException('读取主机详情失败：上游未返回实例数据', 42200);
                        }

                        $this->syncServiceSnapshot($service, (int) $supplier->id, $host, $runtime, $runtimeError !== '' ? $runtimeError : null);
                        $summary['synced']++;
                    } catch (\Throwable $exception) {
                        $this->recordSyncFailure($summary, $service, (int) $supplier->id, $exception->getMessage());

                        Log::warning('[定时任务] 用户产品状态同步失败', [
                            'service_id' => $service->id,
                            'supplier_id' => $supplier->id,
                            'host_id' => $this->resolveHostId($service),
                            'message' => $exception->getMessage(),
                            'exception' => $exception::class,
                        ]);
                    }
                }
            });
    }

    private function buildPluginStatusSyncItems(Collection $services): array
    {
        return $services
            ->filter(fn ($service): bool => $service instanceof Service && $this->resolveHostId($service) !== null)
            ->map(fn (Service $service): array => [
                'service_id' => (int) $service->id,
                'host_id' => $this->resolveHostId($service),
            ])
            ->values()
            ->all();
    }

    private function executeBatchRequests(object $statusSync, Supplier $supplier, Collection $services, string $jwt): array
    {
        $requests = $this->buildBatchRequests($services);
        $responses = $statusSync->parallelGet($supplier, $requests, $jwt);

        if ($this->shouldRetryWithFreshJwt($responses)) {
            $jwt = $statusSync->refreshJwt($supplier);
            $responses = $statusSync->parallelGet($supplier, $requests, $jwt);
        }

        return [
            'jwt' => $jwt,
            'responses' => $responses,
        ];
    }

    private function buildBatchRequests(Collection $services): array
    {
        $requests = [];

        foreach ($services as $service) {
            if (! $service instanceof Service) {
                continue;
            }

            $hostId = $this->resolveHostId($service);
            if ($hostId === null) {
                continue;
            }

            $requests['detail_'.$service->id] = [
                'uri' => "/v1/hosts/{$hostId}",
            ];
            $requests['runtime_'.$service->id] = [
                'uri' => "/v1/hosts/{$hostId}/module/status",
                'query' => [
                    'type' => 'host',
                ],
            ];
        }

        return $requests;
    }

    private function shouldRetryWithFreshJwt(array $responses): bool
    {
        foreach ($responses as $response) {
            if (! is_array($response)) {
                continue;
            }

            if ((int) ($response['status_code'] ?? 0) === 401) {
                return true;
            }

            $payload = is_array($response['response'] ?? null) ? $response['response'] : [];
            $status = (int) ($payload['status'] ?? $payload['code'] ?? $payload['status_code'] ?? 0);

            if ($status === 401) {
                return true;
            }
        }

        return false;
    }

    private function extractHostPayload(array $response, string $providerKey): array
    {
        $payload = $this->extractParallelPayload($response, '读取主机详情', $providerKey);
        $host = is_array($payload['host'] ?? null) ? $payload['host'] : [];

        if ($host === []) {
            throw new BusinessException('读取主机详情失败：上游未返回实例数据', 42200);
        }

        return $host;
    }

    /**
     * 读取运行（电源）状态。
     *
     * 电源状态是辅助信息，实例详情才是主数据：读取失败时不再向上抛异常中断整条同步，
     * 而是一律降级为「仅同步实例详情」，失败原因随结果返回，由调用方写进 status_sync_error。
     *
     * 上游实例真的不存在或已删除由 host detail 那条路径判定（见 extractHostPayload），
     * 两条路径互相独立：这里放宽的只是运行状态这条。
     */
    private function extractRuntimePayload(array $response, Service $service, array $host, string $providerKey): array
    {
        try {
            return ['payload' => $this->extractParallelPayload($response, '读取电源状态', $providerKey), 'error' => null];
        } catch (\Throwable $exception) {
            $runtimeUnavailableContext = $this->resolveRuntimeUnavailableContext($response, $host);

            if ($runtimeUnavailableContext !== null) {
                Log::debug('[定时任务] 电源状态不可用，降级为仅同步实例详情', [
                    'service_id' => $service->id,
                    'reason' => $runtimeUnavailableContext['reason'],
                    'upstream_status' => $runtimeUnavailableContext['upstream_status'],
                ]);

                return ['payload' => [], 'error' => null];
            }

            // 电源状态是辅助信息，实例详情才是主数据：这里不再抛异常中断整条同步，
            // 失败原因交给调用方写进 status_sync_error 并记日志。
            return ['payload' => [], 'error' => $exception->getMessage()];
        }
    }

    private function resolveRuntimeUnavailableContext(array $response, array $host): ?array
    {
        $upstreamStatus = strtolower(trim((string) ($host['domainstatus'] ?? '')));

        $message = $this->extractRuntimeFailureMessage($response);
        if ($message === '') {
            return null;
        }

        $payload = is_array($response['response'] ?? null) ? $response['response'] : [];
        $httpStatus = (int) ($response['status_code'] ?? 0);
        $businessStatus = (int) ($payload['status'] ?? $payload['code'] ?? $payload['status_code'] ?? 0);

        // 无论主机当前状态如何，"不能执行该操作"均视为暂时不可查询，降级为仅同步实例详情
        if ($this->messageContainsAny($message, self::RUNTIME_OPERATION_NOT_ALLOWED_KEYWORDS)) {
            return [
                'upstream_status' => $upstreamStatus,
                'reason' => 'operation_not_allowed',
                'message' => $message,
                'http_status' => $httpStatus,
                'business_status' => $businessStatus,
            ];
        }

        if (! $this->isExpectedRuntimeFailureStatus($httpStatus, $businessStatus)) {
            return null;
        }

        if (
            in_array($upstreamStatus, self::RUNTIME_UNAVAILABLE_UPSTREAM_STATUSES, true)
            && in_array($upstreamStatus, ['cancelled', 'deleted'], true)
            && $this->messageContainsAny($message, self::RUNTIME_HOST_MISSING_KEYWORDS)
        ) {
            return [
                'upstream_status' => $upstreamStatus,
                'reason' => 'host_missing_after_termination',
                'message' => $message,
                'http_status' => $httpStatus,
                'business_status' => $businessStatus,
            ];
        }

        return null;
    }

    private function extractRuntimeFailureMessage(array $response): string
    {
        $errorMessage = trim((string) ($response['error'] ?? ''));
        if ($errorMessage !== '') {
            return $errorMessage;
        }

        $payload = is_array($response['response'] ?? null) ? $response['response'] : [];

        return trim((string) ($payload['msg'] ?? $payload['message'] ?? ''));
    }

    private function isExpectedRuntimeFailureStatus(int $httpStatus, int $businessStatus): bool
    {
        $expectedStatuses = [400, 403, 404, 422];

        if ($httpStatus > 0 && in_array($httpStatus, $expectedStatuses, true)) {
            return true;
        }

        if ($businessStatus > 0 && in_array($businessStatus, $expectedStatuses, true)) {
            return true;
        }

        return $httpStatus === 0 && $businessStatus === 0;
    }

    private function messageContainsAny(string $message, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (mb_stripos($message, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    private function extractParallelPayload(array $response, string $action, string $providerKey): array
    {
        if ($response === []) {
            throw new BusinessException($action.'失败：未获取到有效响应', 42200);
        }

        $error = trim((string) ($response['error'] ?? ''));
        if ($error !== '') {
            throw new BusinessException($action.'失败：'.$error, 42200);
        }

        $payload = is_array($response['response'] ?? null) ? $response['response'] : [];
        if ($payload === []) {
            throw new BusinessException($action.'失败：响应为空', 42200);
        }

        $this->assertSuccess($payload, $action, $providerKey);

        return $this->extractPayload($payload);
    }

    private function assertSuccess(array $response, string $action, string $providerKey): void
    {
        $status = (int) ($response['status'] ?? $response['code'] ?? $response['status_code'] ?? 0);

        if (in_array($status, [200, 1001], true)) {
            return;
        }

        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[上游状态同步] 返回失败', [
            'action' => $action,
            'status' => $status,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        throw new BusinessException(app(ProviderErrorMapper::class)->toUserMessage($providerKey, $action, $message), 42200);
    }

    private function extractPayload(array $response): array
    {
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    private function syncServiceSnapshot(Service $service, int $observedSupplierId, array $host, array $runtime, ?string $runtimeError): void
    {
        $observedHostId = $this->resolveHostId($service);
        $synced = DB::transaction(function () use ($service, $host, $runtime, $runtimeError, $observedHostId, $observedSupplierId): ?Service {
            $current = Service::query()->with('product')->lockForUpdate()->find($service->id);
            $this->bindingResolver()->forgetService((int) $service->id);
            if (! $current instanceof Service
                || ! $this->isSyncableService($current)
                || $this->resolveHostId($current) !== $observedHostId
                || $this->resolveSupplierId($current, $current->product) !== $observedSupplierId) {
                return null;
            }

            $this->persistServiceSnapshot($current, $host, $runtime, $runtimeError);

            return $current;
        }, 3);

        if (! $synced instanceof Service) {
            throw new BusinessException('读取状态时实例绑定已变更，请按当前绑定重新同步');
        }

        if (strtolower(trim((string) ($host['domainstatus'] ?? ''))) === 'active'
            && empty($synced->provision_data['upstream_provision_uncertain_at'])) {
            app(ProvisionService::class)->reconcileActiveOrder($synced);
        }
    }

    private function persistServiceSnapshot(Service $service, array $host, array $runtime = [], ?string $runtimeError = null): void
    {
        [$saved, $provisionData, $resolvedServiceStatus] = DB::transaction(function () use ($service, $host, $runtime, $runtimeError): array {
            // 上游快照可能早于并发加时、续费、人工状态订正或连接刷新读取。
            // 所有合并都以锁内 fresh 行为基底，只覆盖本次允许上游提供的字段。
            $current = Service::query()->lockForUpdate()->find($service->id);
            if (! $current instanceof Service) {
                return [null, [], (int) $service->status];
            }

            $now = now()->format('Y-m-d H:i:s');
            $override = ManualServiceStatusOverride::forService($current);
            $currentProvisionData = $this->serviceProvisionData($current, includeSecrets: true);
            $markedProvisionData = ManualServiceStatusOverride::keepLegacyMarker($currentProvisionData, $current);
            $cachedConnection = $this->readCachedConnection($markedProvisionData);
            $normalizedHostStatus = strtolower(trim((string) ($host['domainstatus'] ?? '')));
            $resolvedUpstreamStatus = $this->resolveServiceStatusFromUpstream((string) ($host['domainstatus'] ?? ''));
            $resolvedServiceStatus = $this->resolveSyncedServiceStatus($current, $resolvedUpstreamStatus);
            if ((int) $current->status === ServiceStatus::PENDING && ! empty($markedProvisionData['upstream_provision_uncertain_at'])
                && $resolvedServiceStatus === ServiceStatus::ACTIVE) {
                $resolvedServiceStatus = ServiceStatus::PENDING;
            }
            $resolvedServiceStatus = ManualServiceStatusOverride::resolveStatus($override, $resolvedServiceStatus);

            if ($resolvedServiceStatus === ServiceStatus::ACTIVE
                && (int) $current->status === ServiceStatus::ACTIVE
                && $resolvedUpstreamStatus === ServiceStatus::SUSPENDED) {
                Log::warning('[状态同步] 续费保护生效：上游仍暂停但本地已开通且未到期，保留本地状态', [
                    'service_id' => $current->id,
                    'expires_at' => $current->expires_at?->toDateTimeString(),
                ]);
            }
            $shouldResetRuntimeSnapshot = $normalizedHostStatus !== '' && $normalizedHostStatus !== 'active';
            // 上游状态同步的 host 是定长结构（缺失字段被补成 ''/0/[]），
            // 不能拿这些空默认值覆盖本地快照：重装期间会因此把密码、端口、连接地址
            // 一起清成 `-`，等下一次完整详情同步才恢复。
            $mergedConnection = ServiceHostname::mergeConnection(
                $host,
                $cachedConnection,
                $current,
                $markedProvisionData
            );

            $businessFields = [
                'upstream_status' => (string) ($host['domainstatus'] ?? ($markedProvisionData['upstream_status'] ?? '')),
                'upstream_product_id' => (int) (($host['product_id'] ?? ($markedProvisionData['upstream_product_id'] ?? 0)) ?: 0),
                'upstream_product_name' => trim((string) ($host['product_name'] ?? ($markedProvisionData['upstream_product_name'] ?? ''))),
                'dedicated_ip' => ServiceHostname::preferNonEmpty($host['dedicatedip'] ?? null, $markedProvisionData['dedicated_ip'] ?? ''),
                // 附加 IP 是数组：空数组同样视为「本次没读到」，保留原列表
                'assigned_ips' => is_array($host['assignedips'] ?? null) && $host['assignedips'] !== []
                    ? $host['assignedips']
                    : (array) ($markedProvisionData['assigned_ips'] ?? []),
                'host_config_option' => is_array($host['config_option'] ?? null) ? $host['config_option'] : (array) ($markedProvisionData['host_config_option'] ?? []),
                'os' => ServiceHostname::preferNonEmpty($host['os'] ?? null, $markedProvisionData['os'] ?? ''),
                'runtime_status' => array_key_exists('status', $runtime)
                    ? (string) ($runtime['status'] ?? '')
                    : ($shouldResetRuntimeSnapshot ? '' : (string) ($markedProvisionData['runtime_status'] ?? '')),
                'runtime_description' => array_key_exists('des', $runtime)
                    ? (string) ($runtime['des'] ?? '')
                    : ($shouldResetRuntimeSnapshot ? '' : (string) ($markedProvisionData['runtime_description'] ?? '')),
                'connection_cached_hostname' => $mergedConnection['hostname'],
                'status_sync_error' => $this->resolveStatusSyncError($runtimeError),
            ];

            $candidateProvisionData = array_merge($markedProvisionData, $businessFields);
            $candidateProvisionData = ManualServiceStatusOverride::keepLegacyMarker($candidateProvisionData, $current);
            // includeSecrets 投影同样可能带着历史脏 hostname；保存前再兜一次，
            // 确保状态同步会清理并落库，而不只在非机密读取路径生效。
            $cleanedProvisionData = $this->bindingResolver()->removePollutedProvisionHostname($candidateProvisionData);

            $nextName = ServiceHostname::resolveInstanceName($current, $cleanedProvisionData, $host);
            $nextDomain = ServiceHostname::preferNonEmpty($host['domain'] ?? null, $current->domain);
            $nextExpiry = $this->resolveExpiry($host, $current);
            $resolvedSuspendedReason = ManualServiceStatusOverride::resolveSuspendedReason(
                $override,
                $this->resolveSyncedSuspendedReason($current, $resolvedServiceStatus, $resolvedUpstreamStatus)
            );

            $provisionDataDirty = $cleanedProvisionData !== $candidateProvisionData
                || $markedProvisionData !== $currentProvisionData
                || ! is_string($currentProvisionData['connection_secret'] ?? null)
                || trim((string) $currentProvisionData['connection_secret']) === ''
                || (string) ($cachedConnection['hostname'] ?? '') !== $mergedConnection['hostname']
                || (string) ($cachedConnection['username'] ?? '') !== $mergedConnection['username']
                || (string) ($cachedConnection['password'] ?? '') !== $mergedConnection['password']
                || (int) ($cachedConnection['port'] ?? 0) !== $mergedConnection['port']
                || (string) ($cachedConnection['internal_ip'] ?? '') !== $mergedConnection['internal_ip'];

            if (! $provisionDataDirty) {
                foreach ($businessFields as $key => $nextValue) {
                    $currentValue = $currentProvisionData[$key] ?? null;
                    if ($currentValue !== $nextValue) {
                        $provisionDataDirty = true;
                        break;
                    }
                }
            }

            $modelDirty = (string) $current->name !== $nextName
                || (string) $current->domain !== $nextDomain
                || (int) $current->status !== $resolvedServiceStatus
                || $current->expires_at?->getTimestamp() !== $nextExpiry?->getTimestamp()
                || $current->suspended_reason !== $resolvedSuspendedReason;

            $lastSyncAtRaw = trim((string) ($currentProvisionData['last_status_sync_at'] ?? ($currentProvisionData['last_synced_at'] ?? '')));
            $heartbeatDue = true;
            if ($lastSyncAtRaw !== '') {
                try {
                    $heartbeatDue = Carbon::parse($lastSyncAtRaw)->lte(now()->subHours(6));
                } catch (\Throwable) {
                    $heartbeatDue = true;
                }
            }

            if (! $modelDirty && ! $provisionDataDirty && ! $heartbeatDue) {
                return [$current, $currentProvisionData, $resolvedServiceStatus];
            }

            $provisionData = array_merge($cleanedProvisionData, [
                'connection_secret' => $this->writeCachedConnection($mergedConnection),
                'connection_cached_at' => $now,
                'last_synced_at' => $now,
                'last_status_sync_at' => $now,
                'last_status_sync_attempt_at' => $now,
            ]);

            $current->forceFill([
                'name' => $nextName,
                'domain' => $nextDomain,
                'status' => $resolvedServiceStatus,
                'expires_at' => $nextExpiry,
                'suspended_reason' => $resolvedSuspendedReason,
                'provision_data' => $this->bindingResolver()->sanitizeServiceProvisionData($provisionData),
            ])->save();

            return [$current, $provisionData, $resolvedServiceStatus];
        }, 3);
        if (! $saved instanceof Service) {
            return;
        }

        $service->refresh()->loadMissing('product.supplier');
        $this->bindingWriter()->syncServiceState($service, $service->product, $provisionData);
        app(ServiceDeletionEvidenceService::class)->recordFromHost(
            $service,
            $host,
            ServiceDeletionEvidenceService::SOURCE_STATUS_SYNC,
            (string) ($service->trace_id ?? ($provisionData['trace_id'] ?? '')),
        );

        $this->completeActivatedOrderIfNeeded($service, $resolvedServiceStatus);
    }

    /**
     * 上游异步开通时，首次提交可能只拿到 Pending，订单只能停在「开通中」；
     * 状态同步确认实例已 Active 后，补上新购订单的完成投影，避免服务已激活
     * 但订单永久卡在处理中。只收敛绑定到当前服务的新购订单，续费/其他投影不动。
     */
    private function completeActivatedOrderIfNeeded(Service $service, int $resolvedServiceStatus): void
    {
        if ($resolvedServiceStatus !== ServiceStatus::ACTIVE || (int) ($service->order_id ?? 0) <= 0) {
            return;
        }

        try {
            $order = Order::query()->find((int) $service->order_id);
            if (! $order instanceof Order
                || (int) $order->status !== OrderStatus::PROCESSING
                || (string) $order->type !== 'new'
                || (int) $order->service_id !== (int) $service->id) {
                return;
            }

            $updated = Order::query()
                ->whereKey((int) $order->id)
                ->where('status', OrderStatus::PROCESSING)
                ->where('type', 'new')
                ->where('service_id', (int) $service->id)
                ->update([
                    'status' => OrderStatus::COMPLETED,
                    'service_snapshot' => json_encode([
                        'instance_id' => (int) $service->id,
                        'hostname' => (string) ($service->domain ?? ''),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ]);

            if ($updated > 0) {
                Log::info('[状态同步] 上游实例已激活，订单自动完成', [
                    'order_id' => (int) $order->id,
                    'service_id' => (int) $service->id,
                    'order_no' => (string) $order->order_no,
                ]);
            }
        } catch (\Throwable $exception) {
            Log::warning('[状态同步] 上游激活后补完成订单投影失败', [
                'order_id' => (int) ($service->order_id ?? 0),
                'service_id' => (int) $service->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * 电源状态降级原因：写进 status_sync_error。
     *
     * 实例详情已经同步成功，只是电源状态没读到；把原因记在这里，
     * 运维就能区分「整条同步失败」和「同步成功但缺电源状态」。
     */
    private function resolveStatusSyncError(?string $runtimeError): ?string
    {
        $message = trim((string) $runtimeError);

        return $message === '' ? null : mb_substr($message, 0, 200);
    }

    /**
     * 电源状态读取失败时的降级日志。
     *
     * 电源状态是辅助信息，读不到不影响实例详情同步；但故障必须留痕，
     * 否则运维无从判断「实例详情已同步、只是电源状态没读到」。
     */
    private function logRuntimeDegraded(Service $service, Supplier $supplier, string $message): void
    {
        Log::warning('[定时任务] 读取电源状态失败，降级为仅同步实例详情', [
            'service_id' => $service->id,
            'supplier_id' => $supplier->id,
            'host_id' => $this->resolveHostId($service),
            'message' => $message,
        ]);
    }

    /**
     * 判断异常是否为上游边缘网关限流（阿里云 ESA / Tengine 的 http_auto_ratelimit 等）。
     *
     * 限流期间继续请求只会延长封禁窗口，因此批量同步见到它必须停止该供应商本轮请求。
     */
    private function isEdgeRateLimited(\Throwable $exception): bool
    {
        if ((int) $exception->getCode() === HostingPanelApiTransport::ERROR_EDGE_RATE_LIMITED) {
            return true;
        }

        $message = mb_strtolower($exception->getMessage());

        return str_contains($message, '频次限制') || str_contains($message, 'ratelimit');
    }

    private function recordSyncFailure(array &$summary, Service $service, int $supplierId, string $message): void
    {
        $hostId = $this->resolveHostId($service);
        $reason = mb_substr(SensitiveDataSanitizer::sanitizeText($message), 0, 500);
        $summary['failed']++;
        $summary['failures'][(int) $service->id] = [
            'supplier_id' => $supplierId,
            'upstream_service_id' => $hostId,
            'reason' => $reason,
        ];
        $this->markSyncFailure($service, $hostId, $reason);
    }

    private function markSyncFailure(Service $service, int $hostId, string $message): void
    {
        try {
            DB::transaction(function () use ($service, $hostId, $message): void {
                $current = Service::query()->lockForUpdate()->find($service->id);
                $this->bindingResolver()->forgetService((int) $service->id);
                if ($current === null || $hostId <= 0 || $this->resolveHostId($current) !== $hostId) {
                    return;
                }

                // 只写诊断字段，保留并行开通或续费在上游读取期间提交的业务检查点。
                $provisionData = (array) ($current->provision_data ?? []);
                $provisionData['last_status_sync_attempt_at'] = now()->format('Y-m-d H:i:s');
                $provisionData['status_sync_error'] = mb_substr($message, 0, 200);
                $current->forceFill(['provision_data' => $provisionData])->saveQuietly();

                $current->upstreamBinding()
                    ->where('upstream_service_id', (string) $hostId)
                    ->where('provider_key', $this->bindingResolver()->providerKeyForService($current))
                    ->update(['last_sync_error' => $message]);
                $this->bindingResolver()->forgetService((int) $current->id);
            }, 3);
        } catch (\Throwable $exception) {
            Log::warning('[定时任务] 用户产品状态同步失败记录写入异常', [
                'service_id' => $service->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    private function resolveSupplierId(Service $service, ?Product $product = null): int
    {
        $supplierId = (int) (($this->bindingResolver()->supplierIdForService($service) ?? 0) ?: 0);

        if ($supplierId <= 0 && $product instanceof Product) {
            $supplierId = (int) (($this->bindingResolver()->supplierIdForProduct($product) ?? 0) ?: 0);
        }

        if ($supplierId > 0) {
            return $supplierId;
        }

        return 0;
    }

    private function resolveHostId(Service $service): int|string|null
    {
        return UpstreamInstanceId::normalize($this->bindingResolver()->upstreamServiceIdForService($service));
    }

    private function applySyncableUpstreamBindingScope($query, ?string $providerKey = null, array $excludedProviderKeys = []): void
    {
        if (! Schema::hasTable('service_upstream_bindings')) {
            $query->whereRaw('0 = 1');

            return;
        }

        $normalizedProviderKey = trim((string) $providerKey);
        $normalizedExcluded = array_values(array_unique(array_map(
            static fn (string $key): string => trim($key),
            $excludedProviderKeys
        )));

        $query->whereExists(function ($subQuery) use ($normalizedProviderKey, $normalizedExcluded): void {
            $subQuery
                ->selectRaw('1')
                ->from('service_upstream_bindings as sub')
                ->whereColumn('sub.service_id', 'services.id')
                ->whereNotNull('sub.upstream_service_id')
                ->where('sub.upstream_service_id', '<>', '');

            if ($normalizedProviderKey !== '') {
                $subQuery->where('sub.provider_key', $normalizedProviderKey);
            }

            if ($normalizedExcluded !== []) {
                $subQuery->whereNotIn('sub.provider_key', $normalizedExcluded);
            }
        });
    }

    private function bindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= app(PluginBindingResolver::class);
    }

    private function bindingWriter(): ServiceUpstreamBindingWriter
    {
        return $this->bindingWriter ??= app(ServiceUpstreamBindingWriter::class);
    }

    private function serviceProvisionData(Service $service, bool $includeSecrets = false): array
    {
        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = $this->bindingResolver()->serviceProvisionProjection($service, $includeSecrets);

        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);
        $provisionData = $this->bindingResolver()->removePollutedProvisionHostname($provisionData);

        return $includeSecrets
            ? $provisionData
            : $this->bindingResolver()->sanitizeServiceProvisionData($provisionData);
    }

    private function readCachedConnection(array $provisionData): array
    {
        $payload = trim((string) ($provisionData['connection_secret'] ?? ''));
        if ($payload === '') {
            return [];
        }

        try {
            $decoded = json_decode(Crypt::decryptString($payload), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function writeCachedConnection(array $connection): string
    {
        return Crypt::encryptString((string) json_encode([
            'hostname' => trim((string) ($connection['hostname'] ?? '')),
            'username' => trim((string) ($connection['username'] ?? '')),
            'password' => (string) ($connection['password'] ?? ''),
            'port' => (int) (($connection['port'] ?? 0) ?: 0),
            'internal_ip' => trim((string) ($connection['internal_ip'] ?? '')),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function resolveServiceStatusFromUpstream(string $status): int
    {
        return match (strtolower(trim($status))) {
            'active', 'on', 'off', 'task', 'wait_reboot', 'paused' => ServiceStatus::ACTIVE,
            'suspended', 'suspend' => ServiceStatus::SUSPENDED,
            'expired' => ServiceStatus::EXPIRED,
            'cancelled', 'deleted' => ServiceStatus::CANCELLED,
            default => ServiceStatus::PENDING,
        };
    }

    private function resolveSyncedServiceStatus(Service $service, int $upstreamStatus): int
    {
        if ($this->shouldPreserveLocalSuspendedState($service, $upstreamStatus)) {
            return (int) $service->status;
        }

        // 续费保护：本地已开通且未到期、无本地暂停原因，但上游仍显示暂停
        // （续费后魔方未解除暂停的过渡态），保留本地状态，避免"续费成功却仍被暂停"。
        if ($this->shouldPreserveLocalActiveState($service, $upstreamStatus)) {
            return (int) $service->status;
        }

        return $upstreamStatus;
    }

    private function resolveSyncedSuspendedReason(Service $service, int $resolvedStatus, int $upstreamStatus): ?string
    {
        if ($this->shouldPreserveLocalSuspendedState($service, $upstreamStatus)) {
            return $service->suspended_reason;
        }

        return $resolvedStatus === ServiceStatus::SUSPENDED
            && (int) $service->status === ServiceStatus::SUSPENDED
            ? $service->suspended_reason
            : null;
    }

    private function shouldPreserveLocalSuspendedState(Service $service, int $upstreamStatus): bool
    {
        $localReason = trim((string) ($service->suspended_reason ?? ''));

        return (int) $service->status === ServiceStatus::SUSPENDED
            && $localReason !== ''
            && in_array($upstreamStatus, [ServiceStatus::ACTIVE, ServiceStatus::PENDING, ServiceStatus::SUSPENDED], true);
    }

    /**
     * 续费保护：本地已开通、未到期且无本地暂停原因，而上游显示暂停时，
     * 在最近 24 小时续费过渡窗口内保留本地已开通状态；超出 24 小时窗口后不再长期遮蔽上游暂停态。
     */
    private function shouldPreserveLocalActiveState(Service $service, int $upstreamStatus): bool
    {
        if ((int) $service->status !== ServiceStatus::ACTIVE
            || trim((string) ($service->suspended_reason ?? '')) !== ''
            || ! ($service->expires_at instanceof Carbon)
            || ! $service->expires_at->isFuture()
            || $upstreamStatus !== ServiceStatus::SUSPENDED) {
            return false;
        }

        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $renewedAtRaw = trim((string) ($provisionData['last_renewed_at'] ?? ''));
        if ($renewedAtRaw === '') {
            return false;
        }

        try {
            return Carbon::parse($renewedAtRaw)->gt(now()->subHours(24));
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveExpiry(array $host, Service $service): ?Carbon
    {
        $nextDueDate = $host['nextduedate'] ?? null;
        $resolved = null;

        if (is_numeric($nextDueDate)) {
            $timestamp = (int) $nextDueDate;

            if ($timestamp > 0) {
                $resolved = Carbon::createFromTimestamp($timestamp, config('app.timezone'));
            }
        } elseif (is_string($nextDueDate) && trim($nextDueDate) !== '') {
            // 兼容上游 Y-m-d / Y-m-d H:i:s 日期字符串。
            try {
                $resolved = Carbon::parse(trim($nextDueDate));
            } catch (\Throwable) {
                $resolved = null;
            }
        }

        // 仅本地自营计费实例保留较晚的本地到期时间；普通上游计费实例接受上游更早的
        // 纠错/退款/降配结果，不能无条件取 max。
        $currentExpiry = $service->expires_at === null ? null : Carbon::parse($service->expires_at);
        if ($resolved instanceof Carbon && $currentExpiry instanceof Carbon && $currentExpiry->greaterThan($resolved)) {
            $policy = new LocalRenewalBillingPolicy($this->providerResolver, $this->bindingResolver());

            return $policy->shouldPreserveLaterLocalExpiry($service) ? $currentExpiry : $resolved;
        }

        return $resolved ?? $currentExpiry;
    }
}
