<?php

declare(strict_types=1);

namespace App\Services\Provisioning;

use App\Constants\BillingCycle;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Product;
use App\Models\ProductUpstreamBinding;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Plugins\ServiceUpstreamBindingWriter;
use App\Services\System\OperationLogService;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\ProviderResolver;
use App\Support\DatabaseSchema;
use App\Support\StockReservation;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ExistingUpstreamServiceImporter
{
    public function __construct(
        private PluginBindingResolver $bindings,
        private ProviderResolver $providers,
        private ServiceUpstreamBindingWriter $writer,
        private OperationLogService $operationLog,
    ) {}

    public function import(User $user, Product $product, array $data, array $context): Service
    {
        $hostId = (int) ($data['upstream_host_id'] ?? 0);
        throw_if($hostId <= 0, new BusinessException('请输入已存在的上游实例 ID'));
        $amount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE);
        throw_if($amount === null || $amount < 0 || $amount > 99999999.99, new BusinessException('请填写原服务的客户价格'));
        $reference = trim((string) ($data['import_reference'] ?? ''));

        $supplier = $this->bindings->supplierForProduct($product);
        $upstreamProductId = $this->bindings->upstreamProductIdForProduct($product);
        throw_if(! $supplier instanceof Supplier || (int) $supplier->status !== 1 || (int) $upstreamProductId <= 0,
            new BusinessException('商品缺少可用的上游绑定'));

        $provider = $this->providers->resolveForSupplier($supplier);
        $driver = $provider->require(ProvidesConsoleRuntime::class, '当前供应商无法查询已有实例');
        throw_if(! method_exists($driver, 'getHostDetail'), new BusinessException('当前供应商无法查询已有实例'));
        $response = $driver->getHostDetail($this->bindings->supplierWithRuntimeCredentials($supplier), $hostId);
        $host = $response['data']['host'] ?? null;
        throw_if(
            ! in_array($response['status'] ?? null, [200, '200'], true)
                || ! is_array($host)
                || (string) ($host['id'] ?? '') !== (string) $hostId
                || (string) ($host['product_id'] ?? $host['productid'] ?? '') !== (string) $upstreamProductId,
            new BusinessException('无法确认该实例属于所选商品与供应商')
        );

        $billingCycle = BillingCycle::normalize((string) ($data['billing_cycle'] ?? ''));
        $remoteCycle = BillingCycle::normalize((string) ($host['billingcycle'] ?? $host['billing_cycle'] ?? ''));
        throw_if($billingCycle === '' || $remoteCycle !== $billingCycle, new BusinessException('上游实例的原计费周期无法确认'));
        $upstreamStatus = strtolower(trim((string) ($host['domainstatus'] ?? '')));
        $status = match ($upstreamStatus) {
            'active' => ServiceStatus::ACTIVE,
            'suspended' => ServiceStatus::SUSPENDED,
            'expired' => ServiceStatus::EXPIRED,
            'pending' => ServiceStatus::PENDING,
            default => throw new BusinessException('上游实例当前状态无法补录'),
        };
        $expiresAt = $this->parseExpiry($host['nextduedate'] ?? null);
        $nonRecurring = in_array($billingCycle, [BillingCycle::ONE_TIME, BillingCycle::FREE], true);
        throw_if(! $nonRecurring && $expiresAt === null, new BusinessException('无法核实上游实例的原到期日'));
        $domain = mb_substr(trim((string) ($host['domain'] ?? $host['hostname'] ?? '')), 0, 200);
        $name = mb_substr(trim((string) ($data['name'] ?? '')) ?: ($domain !== '' ? $domain : (string) $product->name), 0, 200);

        return DB::transaction(function () use (
            $supplier, $product, $user, $context, $hostId, $upstreamProductId, $status, $billingCycle,
            $expiresAt, $amount, $name, $domain, $provider, $reference, $upstreamStatus,
        ): Service {
            // 按供应商串行核对同一个实例的补录，涵盖同一上游商品对应多个本地商品的情况。
            $lockedSupplier = Supplier::query()->lockForUpdate()->find($supplier->id);
            throw_if(! $lockedSupplier instanceof Supplier || (int) $lockedSupplier->status !== 1,
                new BusinessException('商品的上游供应商已停用，请重新核对'));
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $binding = StockReservation::lockUpstreamBinding($lockedProduct);
            throw_if(
                $binding === null || (int) $binding->status !== 1 || (string) $binding->upstream_product_id !== (string) $upstreamProductId
                    || $binding->provider_key !== $provider->key()
                    || ! $binding->supplierPluginBinding()->where('supplier_id', $supplier->id)->where('status', 1)->exists(),
                new BusinessException('商品的上游绑定已变更，请重试')
            );

            // 商品下架或售罄可以补录。迁入商品应以留档中的原客户和实例关系为准。
            $legacyService = $this->findMigratedService($user, $lockedProduct, $supplier, $upstreamProductId, $hostId);
            $linkedIds = ServiceUpstreamBinding::query()
                ->where('upstream_service_id', (string) $hostId)
                ->whereHas('supplierPluginBinding', fn ($query) => $query->where('supplier_id', $supplier->id))
                ->distinct()
                ->pluck('service_id');
            if ($linkedIds->isNotEmpty()) {
                throw_if($linkedIds->count() > 1, new BusinessException('该上游实例存在多条绑定，请先人工核对'));
                $existing = Service::query()->find($linkedIds->first());
                throw_if(
                    ! $existing instanceof Service || (int) $existing->user_id !== (int) $user->id
                        || (int) $existing->product_id !== (int) $lockedProduct->id
                        || ($legacyService !== null && ! $legacyService->is($existing)),
                    new BusinessException('该上游实例已关联其他服务，请先核对归属')
                );

                return $existing;
            }
            throw_if($legacyService === null && $reference === '', new BusinessException('请填写可核对的原实例归属凭证'));

            $provisionData = [
                'source_type' => 'upstream',
                'provider_key' => $provider->key(),
                'supplier_id' => (int) $supplier->id,
                'upstream_product_id' => (int) $upstreamProductId,
                'upstream_host_id' => $hostId,
                'existing_upstream_import' => true,
                'upstream_status' => $upstreamStatus,
                'created_from_admin_id' => $context['operator_id'] ?? null,
            ];
            if ($legacyService instanceof Service) {
                throw_if(ServiceUpstreamBinding::query()->where('service_id', $legacyService->id)->exists(),
                    new BusinessException('原服务另有上游绑定，请先核对'));
                $legacyExpiresRaw = trim((string) ($legacyService->expires_at ?? ''));
                $legacyTimestamp = $legacyExpiresRaw !== ''
                    ? Carbon::parse($legacyExpiresRaw)->getTimestamp()
                    : null;
                throw_if(
                    BillingCycle::normalize($legacyService->billing_cycle) !== $billingCycle
                        || $legacyTimestamp !== $expiresAt?->timestamp,
                    new BusinessException('原服务周期或到期日与上游不一致，请先核对')
                );
                $provisionData = array_replace($legacyService->provision_data ?? [], $provisionData);
                $legacyService->forceFill(['provision_data' => $provisionData])->save();
                $service = $legacyService;
            } else {
                $service = Service::query()->create([
                    'user_id' => $user->id,
                    'product_id' => $lockedProduct->id,
                    'name' => $name,
                    'domain' => $domain,
                    'status' => $status,
                    'amount' => $amount,
                    'billing_cycle' => $billingCycle,
                    'expires_at' => $expiresAt,
                    'locked_pricing' => Service::buildDefaultRenewPricing($lockedProduct->pricing, $billingCycle, $amount),
                    'provision_data' => $provisionData,
                    'auto_renew' => 0,
                ]);
            }

            throw_if($this->writer->syncServiceState($service, $lockedProduct, $provisionData) === null,
                new BusinessException('无法保存上游实例绑定'));

            $this->operationLog->write(
                userId: (int) ($context['operator_id'] ?? 0) ?: null,
                userType: 'admin',
                action: 'service.upstream.import',
                module: 'service',
                targetId: (int) $service->id,
                detail: [
                    'customer_id' => (int) $user->id,
                    'supplier_id' => (int) $supplier->id,
                    'upstream_host_id' => $hostId,
                    'legacy_service_id' => $legacyService?->id,
                    'reference' => $reference,
                    'trace_id' => $context['trace_id'] ?? null,
                ],
                ipAddress: $context['ip_address'] ?? null,
            );

            return $service;
        }, 3);
    }

    private function findMigratedService(User $user, Product $product, Supplier $supplier, string $upstreamProductId, int $hostId): ?Service
    {
        if (! DatabaseSchema::hasTable('mofang_migration_evidence')) {
            return null;
        }

        $productIds = ProductUpstreamBinding::query()
            ->where('upstream_product_id', $upstreamProductId)
            ->whereHas('supplierPluginBinding', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->pluck('product_id');
        $evidence = DB::table('mofang_migration_evidence')
            ->where('source_table', 'shd_host')
            ->where('payload->dcimid', (string) $hostId)
            ->whereIn('payload->productid', $productIds->map(fn ($id) => (string) $id))
            ->limit(2)
            ->get(['source_id', 'legacy_user_id']);
        if ($evidence->isEmpty()) {
            return null;
        }

        $source = $evidence->first();
        $service = Service::query()->lockForUpdate()->find($source->source_id);
        throw_if(
            $evidence->count() !== 1 || (int) $source->legacy_user_id !== (int) $user->id
                || ! $service instanceof Service || (int) $service->user_id !== (int) $user->id
                || (int) $service->product_id !== (int) $product->id,
            new BusinessException('原实例归属与所选客户或商品不符，请先核对')
        );

        return $service;
    }

    private function parseExpiry(mixed $value): ?Carbon
    {
        $timestamp = filter_var($value, FILTER_VALIDATE_INT);
        $timezone = config('app.timezone');
        if ($timestamp !== false) {
            return $timestamp > 0 && $timestamp <= 2147483647 ? Carbon::createFromTimestamp($timestamp, $timezone) : null;
        }

        if (! is_string($value) || ! Carbon::canBeCreatedFromFormat($value, 'Y-m-d H:i:s')) {
            return null;
        }

        $date = Carbon::createFromFormat('Y-m-d H:i:s', $value, $timezone);

        return $date !== null && $date->format('Y-m-d H:i:s') === $value && $date->timestamp > 0 && $date->timestamp <= 2147483647
            ? $date
            : null;
    }
}
