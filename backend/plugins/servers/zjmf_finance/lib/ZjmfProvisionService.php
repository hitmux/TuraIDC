<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Servers\ZjmfFinance\Lib;

use App\Exceptions\BusinessException;
use App\Exceptions\ProvisionRetryNotAllowedException;
use App\Exceptions\UpstreamStockShortageException;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Integrations\Support\ProviderErrorMapper;
use App\Services\Upstream\ProviderKey;
use App\Support\ProductConfigOptionPresenter;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ZjmfProvisionService
{
    private const UPSTREAM_HTTP_CODE_META_KEY = ZjmfUpstreamResponse::HTTP_CODE_META_KEY;

    private const TYPE_FIELD_MAP = [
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

    public function __construct(
        private readonly ZjmfFinanceTransport $transport,
        private ?PluginBindingResolver $bindingResolver = null,
        private readonly ?ZjmfProductConfigGateway $productConfigGateway = null,
    ) {}

    /**
     * 商品配置统一入口：新版上游只认 api/product/prodetail，老版本认
     * cart/get_product_config，用哪条由供应商档位 + 实测结果决定。
     */
    private function productConfig(): ZjmfProductConfigGateway
    {
        return $this->productConfigGateway ?? new ZjmfProductConfigGateway($this->transport);
    }

    public function provisionOrder(Order $order, Supplier $supplier, ?Service $existingService = null): array
    {
        $product = $order->product;
        if (! $product instanceof Product) {
            throw new BusinessException('商品信息不存在，无法自动开通');
        }

        if ($existingService instanceof Service) {
            $this->reconcileExistingAttempt($existingService, $supplier, $order, $product);
        }

        if ($existingService && $this->resolveExistingHostId($existingService) > 0) {
            $existingHostId = $this->resolveExistingHostId($existingService);
            $existingProvisionData = (array) ($existingService->provision_data ?? []);
            try {
                $jwt = $this->transport->login($supplier);
                $detailResponse = $this->responseWithHttpCode(
                    $this->transport->getHostDetailWithMeta($supplier, $existingHostId, $jwt)
                );
                $this->assertUpstreamSuccess($detailResponse, [200], '确认已创建的上游实例状态');
                $detailPayload = $this->extractPayload($detailResponse);
                $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
                $this->assertHostDetailPresent($hostDetail, $existingHostId);
                $this->assertHostMatchesProduct($hostDetail, $this->resolveProductUpstreamProductId($product));
                $this->assertHostMatchesRequestedHostname(
                    $hostDetail,
                    (string) ($existingProvisionData['requested_host'] ?? '')
                );
                $callback = ['token' => null, 'id' => null];

                $existingInvoiceId = (int) ($existingProvisionData['upstream_provision_submit']['invoice_id'] ?? $existingProvisionData['upstream_invoice_id'] ?? 0);
                if ($existingInvoiceId > 0) {
                    $reportedInvoiceId = (int) ($hostDetail['invoice_id'] ?? $hostDetail['invoiceid'] ?? 0);
                    throw_if($reportedInvoiceId > 0 && $reportedInvoiceId !== $existingInvoiceId, new BusinessException('上游实例与原账单不匹配'));
                    $paymentState = $this->transport->readInvoicePaymentStatus($supplier, $existingInvoiceId, $jwt);
                    if ($paymentState === 'unpaid') {
                        $this->transport->payInvoiceWithCredit($supplier, $existingInvoiceId, $jwt);
                        $paymentState = $this->transport->readInvoicePaymentStatus($supplier, $existingInvoiceId, $jwt);
                        $detailResponse = $this->responseWithHttpCode(
                            $this->transport->getHostDetailWithMeta($supplier, $existingHostId, $jwt)
                        );
                        $this->assertUpstreamSuccess($detailResponse, [200], '确认已创建的上游实例状态');
                        $hostDetail = $this->extractPayload($detailResponse)['host'] ?? [];
                        $this->assertHostDetailPresent(is_array($hostDetail) ? $hostDetail : [], $existingHostId);
                    }
                    throw_unless($paymentState === 'paid', new BusinessException('无法确认原上游账单已付款'));
                }
                $this->clearUncertainMarker($existingService);

                Log::info('[ZJMF 财务开通] 上游 host 已存在，跳过重复开通', [
                    'order_id' => $order->id,
                    'upstream_host_id' => $existingHostId,
                ]);

                return [
                    'requested_host' => (string) ($existingProvisionData['requested_host'] ?? ''),
                    'upstream_invoice_id' => $existingInvoiceId,
                    'upstream_host_ids' => $existingProvisionData['upstream_host_ids'] ?? [$existingHostId],
                    'upstream_host_id' => $existingHostId,
                    'host_detail' => $hostDetail,
                    'downstream_token' => $callback['token'],
                    'downstream_id' => $callback['id'],
                ];
            } catch (\Throwable $exception) {
                Log::warning('[ZJMF 财务开通] 上游 host 幂等回查失败，已停止重复开通', [
                    'order_id' => $order->id,
                    'upstream_host_id' => $existingHostId,
                    'message' => $exception->getMessage(),
                ]);

                throw new BusinessException('无法确认已创建的上游实例状态，已停止重复开通，请稍后重试或先核实上游实例');
            }
        }

        $startedAt = microtime(true);
        $latency = [
            'login_ms' => 0,
            'clear_cart_before_ms' => 0,
            'product_config_ms' => 0,
            'add_cart_ms' => 0,
            'checkout_ms' => 0,
            'apply_credit_ms' => 0,
            'find_host_ids_ms' => 0,
            'host_detail_ms' => 0,
            'clear_cart_after_ms' => 0,
        ];
        $result = 'failed';
        $requestedHost = '';
        $invoiceId = 0;
        $hostId = 0;
        $errorMessage = '';
        $errorClass = '';
        $jwt = null;
        $cartCookieJar = [];

        try {
            $this->markPreparing($existingService);
            $stepStartedAt = microtime(true);
            $jwt = $this->transport->login($supplier);
            $latency['login_ms'] = $this->elapsedMilliseconds($stepStartedAt);

            $stepStartedAt = microtime(true);
            $this->clearCart($supplier, $jwt, $cartCookieJar);
            $latency['clear_cart_before_ms'] = $this->elapsedMilliseconds($stepStartedAt);

            $upstreamProductId = $this->resolveProductUpstreamProductId($product);

            $stepStartedAt = microtime(true);
            $productConfigResponse = $this->productConfig()->fetch(
                $supplier,
                $upstreamProductId,
                $jwt,
                $cartCookieJar,
            );
            $latency['product_config_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($productConfigResponse, [200], '读取上游商品配置');

            $payload = $this->buildCartPayload(
                $order,
                $product,
                $this->resolveCurrencyId($order, $product, $this->extractPayload($productConfigResponse), $upstreamProductId)
            );
            $requestedHost = (string) ($payload['host'] ?? '');

            $stepStartedAt = microtime(true);
            $addCartResponse = $this->addProductToCart($supplier, $jwt, $payload, $cartCookieJar);
            $latency['add_cart_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($addCartResponse, [200], '加入上游购物车');
            $cartPosition = $this->extractCartPosition($addCartResponse, $this->extractPayload($addCartResponse));

            if ($existingService?->exists) {
                $priorHostIds = null;
                try {
                    $priorHostIds = array_keys($this->findHostsForProvision($supplier, $jwt, 0, $requestedHost));
                } catch (\Throwable $lookupException) {
                    Log::warning('[ZJMF 财务开通] 无法固定结算前的实例清单，结果未知时需要原账单凭证', [
                        'order_id' => (int) $order->id,
                        'exception' => $lookupException::class,
                    ]);
                }
                $this->beginSettlement($existingService, $supplier, $order, $product, $requestedHost, $priorHostIds);
            }

            $stepStartedAt = microtime(true);
            $checkoutResponse = $this->requestCartWithSession(
                $supplier,
                'POST',
                '/cart/settle',
                [
                    'pos' => [$cartPosition],
                    'checkout' => 1,
                ],
                $jwt,
                $cartCookieJar,
                [
                    'Content-Type: application/x-www-form-urlencoded',
                    'Accept: application/json',
                ]
            );
            $latency['checkout_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($checkoutResponse, [200, 1001], '上游购物车结算');

            $checkoutPayload = $this->extractPayload($checkoutResponse);
            $invoiceId = $this->extractInvoiceId($checkoutResponse, $checkoutPayload);
            $hostIds = $this->extractHostIds($checkoutResponse, $checkoutPayload);
            $this->checkpointUpstreamProvision($existingService, $supplier, $product, $invoiceId, $hostIds, $requestedHost);
            throw_if(count($hostIds) > 1, new ProvisionRetryNotAllowedException('原上游账单返回了多个实例，等待人工核实'));

            if ($invoiceId <= 0) {
                throw new ProvisionRetryNotAllowedException('上游已接受结算但未返回账单号，等待对账后恢复原订单');
            }

            if ($this->extractResponseStatus($checkoutResponse) !== 1001) {
                $stepStartedAt = microtime(true);
                $creditResponse = $this->requestCartWithSession(
                    $supplier,
                    'POST',
                    '/apply_credit',
                    [
                        'invoiceid' => $invoiceId,
                        'use_credit' => 1,
                        'enough' => 1,
                    ],
                    $jwt,
                    $cartCookieJar,
                    [
                        'Content-Type: application/x-www-form-urlencoded',
                        'Accept: application/json',
                    ]
                );
                $latency['apply_credit_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->assertUpstreamSuccess($creditResponse, [200, 1001], '使用供应商余额支付上游账单');

                // `/apply_credit` 扣完余额返回 1001 即已付（与 `/check_order` 中 1001=支付失败 口径不同）；
                // 仅返回 200 且未带已付状态时才回查上游账单状态。
                $creditPaid = $this->extractResponseStatus($creditResponse) === 1001
                    || ZjmfUpstreamResponse::isInvoicePaid($creditResponse);

                throw_if(
                    ! $creditPaid
                        && $this->transport->readInvoicePaymentStatus($supplier, $invoiceId, $jwt) !== 'paid',
                    new ProvisionRetryNotAllowedException('供应商尚未确认原账单已付款')
                );

                $creditPayload = $this->extractPayload($creditResponse);
                $hostIds = array_values(array_unique([
                    ...$hostIds,
                    ...$this->extractHostIds($creditResponse, $creditPayload),
                ]));
                $this->checkpointUpstreamProvision($existingService, $supplier, $product, $invoiceId, $hostIds, $requestedHost);
            }

            if ($hostIds === []) {
                $stepStartedAt = microtime(true);
                $hostIds = array_keys($this->findHostsForProvision($supplier, $jwt, $invoiceId, ''));
                $latency['find_host_ids_ms'] = $this->elapsedMilliseconds($stepStartedAt);
                $this->checkpointUpstreamProvision($existingService, $supplier, $product, $invoiceId, $hostIds, $requestedHost);
            }

            throw_unless(count($hostIds) === 1, new ProvisionRetryNotAllowedException('原上游账单尚未确认唯一实例，等待对账'));

            $hostId = $this->resolveUniqueHostId($hostIds);

            $stepStartedAt = microtime(true);
            $detailResponse = $this->responseWithHttpCode(
                $this->transport->getHostDetailWithMeta($supplier, $hostId, $jwt)
            );
            $latency['host_detail_ms'] = $this->elapsedMilliseconds($stepStartedAt);
            $this->assertUpstreamSuccess($detailResponse, [200], '读取上游产品详情');
            $detailPayload = $this->extractPayload($detailResponse);
            $hostDetail = is_array($detailPayload['host'] ?? null) ? $detailPayload['host'] : [];
            $this->assertHostDetailPresent($hostDetail, $hostId);
            $this->assertHostMatchesProduct($hostDetail, $this->resolveProductUpstreamProductId($product));
            $this->assertHostMatchesRequestedHostname($hostDetail, (string) $payload['host']);
            $reportedInvoiceId = (int) ($hostDetail['invoice_id'] ?? $hostDetail['invoiceid'] ?? 0);
            throw_if($reportedInvoiceId > 0 && $reportedInvoiceId !== $invoiceId, new BusinessException('上游实例与原账单不匹配'));
            $callback = ['token' => null, 'id' => null];
            if ($existingService instanceof Service) {
                $this->clearUncertainMarker($existingService);
            }

            $result = 'success';

            return [
                'requested_host' => (string) $payload['host'],
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_ids' => $hostIds,
                'upstream_host_id' => $hostId,
                'host_detail' => $hostDetail,
                'downstream_token' => $callback['token'],
                'downstream_id' => $callback['id'],
            ];
        } catch (\Throwable $exception) {
            $errorMessage = $exception->getMessage();
            $errorClass = $exception::class;

            throw $exception;
        } finally {
            $clearStartedAt = microtime(true);

            try {
                if (is_string($jwt) && trim($jwt) !== '') {
                    $this->clearCart($supplier, $jwt, $cartCookieJar);
                }
            } catch (\Throwable $exception) {
                Log::warning('[ZJMF 财务开通] 清理供应商购物车失败', [
                    'supplier_id' => $supplier->id,
                    'order_id' => $order->id,
                    'message' => $exception->getMessage(),
                ]);
            } finally {
                $latency['clear_cart_after_ms'] = $this->elapsedMilliseconds($clearStartedAt);
            }

            $logContext = array_merge($latency, [
                'result' => $result,
                'order_id' => (int) $order->id,
                'order_no' => (string) $order->order_no,
                'supplier_id' => (int) $supplier->id,
                'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                'requested_host' => $requestedHost,
                'upstream_invoice_id' => $invoiceId,
                'upstream_host_id' => $hostId,
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            if ($result === 'success') {
                Log::info('[ZJMF 财务开通] 上游开通请求耗时', $logContext);
            } else {
                $logContext['message'] = $errorMessage;
                $logContext['exception'] = $errorClass;
                Log::warning('[ZJMF 财务开通] 上游开通请求耗时', $logContext);
            }
        }
    }

    public function getProductProvisionConfig(Supplier $supplier, int $productId): array
    {
        return $this->productConfig()->fetch($supplier, $productId);
    }

    private function buildCartPayload(Order $order, Product $product, int $currencyId): array
    {
        $configSnapshot = array_merge(
            (array) (($product->purchase_requires ?? [])['upstream_default_config'] ?? []),
            (array) ($order->config_snapshot ?? [])
        );
        $hostname = $this->resolveRequestedHostname($order, $product);
        $password = trim((string) ($configSnapshot['password'] ?? ''));

        if ($password === '') {
            $password = $this->generateProvisionPassword();
        }

        $configOption = $this->buildConfigOptionMap($product, $configSnapshot);

        $payload = [
            'pid' => $this->resolveProductUpstreamProductId($product),
            'billingcycle' => (string) $order->billing_cycle,
            'qty' => 1,
            'configoption' => $configOption,
            'customfield' => (array) ($configSnapshot['customfield'] ?? []),
            'currencyid' => $currencyId,
            'host' => $hostname,
            'password' => $password,
            'checkout' => 0,
        ];

        $osSelectionId = $this->resolveOsSelectionId($product, $configOption);
        if ($osSelectionId > 0) {
            $payload['os'] = ['id' => $osSelectionId];
        }

        return $payload;
    }

    private function resolveExistingHostId(Service $service): int
    {
        $bindingHostId = $this->bindingResolver()->upstreamServiceIdForService($service);
        $provisionData = (array) ($service->provision_data ?? []);

        return (int) (($bindingHostId ?? '') ?: ($provisionData['upstream_host_id'] ?? 0) ?: 0);
    }

    /**
     * Persist upstream references before any later network call can fail.
     *
     * The supplied service instance is updated as well, allowing the core
     * failure path to retain the checkpoint and a retry to verify the existing
     * resource instead of checking out another cart.
     */
    private function checkpointUpstreamProvision(
        ?Service $service,
        Supplier $supplier,
        Product $product,
        int $upstreamInvoiceId,
        array $upstreamHostIds,
        string $requestedHost,
    ): void {
        if (! $service instanceof Service || ! $service->exists) {
            return;
        }

        DB::transaction(function () use ($service, $supplier, $product, $upstreamInvoiceId, $upstreamHostIds, $requestedHost): void {
            $locked = Service::query()->lockForUpdate()->findOrFail($service->id);
            $data = (array) ($locked->provision_data ?? []);
            $hostIds = array_values(array_filter(array_map('intval', $upstreamHostIds), fn (int $id) => $id > 0));
            $hostId = count($hostIds) === 1 ? $hostIds[0] : (int) ($data['upstream_host_id'] ?? 0);
            if ($upstreamInvoiceId > 0 && ! empty($data['upstream_provision_submit'])) {
                $knownInvoiceId = (int) ($data['upstream_provision_submit']['invoice_id'] ?? 0);
                throw_if($knownInvoiceId > 0 && $knownInvoiceId !== $upstreamInvoiceId, new BusinessException('原上游账单标识发生冲突'));
                $data['upstream_provision_submit']['invoice_id'] = $upstreamInvoiceId;
            }

            $locked->forceFill([
                'provision_data' => array_replace($data, array_filter([
                    'provider_key' => ProviderKey::ZJMF_FINANCE_API,
                    'supplier_id' => (int) $supplier->id,
                    'requested_host' => trim($requestedHost) !== '' ? trim($requestedHost) : null,
                    'upstream_invoice_id' => $upstreamInvoiceId > 0 ? $upstreamInvoiceId : null,
                    'upstream_host_id' => $hostId > 0 ? $hostId : null,
                    'upstream_host_ids' => $hostIds !== [] ? $hostIds : null,
                    'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                    'last_provision_attempt_at' => now()->toDateTimeString(),
                ], static fn (mixed $value): bool => $value !== null)),
            ])->save();
            $service->setAttribute('provision_data', $locked->provision_data);
        });
    }

    private function reconcileExistingAttempt(Service $service, Supplier $supplier, Order $order, Product $product): void
    {
        $provisionData = (array) ($service->provision_data ?? []);
        $attempt = $provisionData['upstream_provision_submit'] ?? [];
        $invoiceId = (int) ($attempt['invoice_id'] ?? $provisionData['upstream_invoice_id'] ?? 0);
        $knownSupplierId = (int) ($attempt['supplier_id'] ?? $provisionData['supplier_id'] ?? 0);
        $knownProductId = (int) ($attempt['upstream_product_id'] ?? $provisionData['upstream_product_id'] ?? 0);
        $productId = $this->resolveProductUpstreamProductId($product);
        $hasUnresolvedAttempt = $attempt !== []
            || $invoiceId > 0
            || ! empty($provisionData['upstream_provision_uncertain_at'])
            || (! empty($provisionData['last_provision_attempt_at']) && empty($provisionData['upstream_provision_preparing']));
        $hostId = $this->resolveExistingHostId($service);

        if (! $hasUnresolvedAttempt && $hostId <= 0) {
            return;
        }

        throw_if(
            ($knownSupplierId > 0 && $knownSupplierId !== (int) $supplier->id)
                || ($knownProductId > 0 && $knownProductId !== $productId)
                || (isset($attempt['supplier_account_hash']) && $attempt['supplier_account_hash'] !== $this->supplierAccountHash($supplier))
                || (isset($attempt['order_id']) && (int) $attempt['order_id'] !== (int) $order->id),
            new ProvisionRetryNotAllowedException('上游绑定与上次开通尝试不一致，请核实原供应商和商品')
        );

        if ($hostId > 0) {
            throw_if(
                ($invoiceId <= 0 && ! empty($provisionData['upstream_provision_uncertain_at']))
                    || $this->upstreamHostBoundToOtherService($supplier, $hostId, (int) $service->id),
                new ProvisionRetryNotAllowedException('原上游实例归属或付款尚未确认，请核实后再处理')
            );

            return;
        }

        $hostname = (string) ($attempt['hostname'] ?? $provisionData['requested_host'] ?? '');
        throw_if(
            $invoiceId <= 0 && ($hostname === '' || ! is_array($attempt['prior_host_ids'] ?? null)),
            new ProvisionRetryNotAllowedException('缺少原上游账单或结算前实例清单，请核实原尝试')
        );

        $jwt = $this->transport->login($supplier);
        $hosts = $this->findHostsForProvision($supplier, $jwt, $invoiceId, $hostname);
        if ($invoiceId <= 0) {
            // 只准采用结算前未出现、商品一致且明确关联上游账单的唯一候选。
            $hosts = array_diff_key($hosts, array_fill_keys($attempt['prior_host_ids'], true));
        }

        $hostId = (int) array_key_first($hosts);
        $hostInvoiceId = (int) ($hosts[$hostId]['invoice_id'] ?? $hosts[$hostId]['invoiceid'] ?? 0);
        $hostProductId = (int) ($hosts[$hostId]['product_id'] ?? $hosts[$hostId]['productid'] ?? 0);
        throw_if(
            count($hosts) !== 1
                || $hostInvoiceId <= 0
                || ($invoiceId <= 0 && $hostProductId !== $productId)
                || ($hostProductId > 0 && $hostProductId !== $productId)
                || $this->upstreamHostBoundToOtherService($supplier, $hostId, (int) $service->id),
            new ProvisionRetryNotAllowedException('供应商尚未返回与原尝试一致的唯一实例，保留原尝试等待核实')
        );

        $this->checkpointUpstreamProvision($service, $supplier, $product, $hostInvoiceId, [$hostId], $hostname);
    }

    private function beginSettlement(
        Service $service,
        Supplier $supplier,
        Order $order,
        Product $product,
        string $requestedHost,
        ?array $priorHostIds,
    ): void {
        DB::transaction(function () use ($service, $supplier, $order, $product, $requestedHost, $priorHostIds): void {
            $locked = Service::query()->lockForUpdate()->findOrFail($service->id);
            $data = (array) ($locked->provision_data ?? []);
            throw_if(
                ! empty($data['upstream_provision_submit'])
                    || ! empty($data['upstream_provision_uncertain_at'])
                    || ! empty($data['upstream_invoice_id'])
                    || $this->resolveExistingHostId($locked) > 0,
                new ProvisionRetryNotAllowedException('已有上游开通尝试，请先核实原订单')
            );

            unset($data['upstream_provision_preparing']);
            $data['provider_key'] = ProviderKey::ZJMF_FINANCE_API;
            $data['supplier_id'] = (int) $supplier->id;
            $data['upstream_product_id'] = $this->resolveProductUpstreamProductId($product);
            $data['requested_host'] = $requestedHost;
            $data['upstream_provision_submit'] = [
                'id' => (string) Str::uuid(),
                'supplier_id' => (int) $supplier->id,
                'supplier_account_hash' => $this->supplierAccountHash($supplier),
                'upstream_product_id' => $this->resolveProductUpstreamProductId($product),
                'order_id' => (int) $order->id,
                'hostname' => $requestedHost,
                'prior_host_ids' => $priorHostIds,
            ];
            $data['upstream_provision_uncertain_at'] = now()->toDateTimeString();
            $data['upstream_provision_uncertain_reason'] = '等待确认购物车结算及付款结果';
            $locked->forceFill(['provision_data' => $data])->save();
            $service->setAttribute('provision_data', $data);
        });
    }

    private function markPreparing(?Service $service): void
    {
        if ($service?->exists) {
            DB::transaction(function () use ($service): void {
                $locked = Service::query()->lockForUpdate()->findOrFail($service->id);
                $data = (array) ($locked->provision_data ?? []);
                throw_if(
                    ! empty($data['upstream_provision_submit']) || ! empty($data['upstream_provision_uncertain_at']),
                    new ProvisionRetryNotAllowedException('已有上游开通尝试，请先核实原订单')
                );
                $data['upstream_provision_preparing'] = true;
                $locked->forceFill(['provision_data' => $data])->save();
                $service->setAttribute('provision_data', $data);
            });
        }
    }

    private function clearUncertainMarker(Service $service): void
    {
        DB::transaction(function () use ($service): void {
            $locked = Service::query()->lockForUpdate()->findOrFail($service->id);
            $data = (array) ($locked->provision_data ?? []);
            unset($data['upstream_provision_uncertain_at'], $data['upstream_provision_uncertain_reason']);
            $locked->forceFill(['provision_data' => $data])->save();
            $service->setAttribute('provision_data', $data);
        });
    }

    private function upstreamHostBoundToOtherService(Supplier $supplier, int $upstreamHostId, int $serviceId): bool
    {
        return ServiceUpstreamBinding::query()
            ->whereHas('supplierPluginBinding', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->where('upstream_service_id', (string) $upstreamHostId)
            ->where('service_id', '!=', $serviceId)
            ->exists();
    }

    private function supplierAccountHash(Supplier $supplier): string
    {
        return hash('sha256', json_encode([
            rtrim(trim((string) $supplier->getAttribute('api_url')), '/'),
            trim((string) $supplier->getAttribute('api_username')),
        ], JSON_THROW_ON_ERROR));
    }

    private function resolveRequestedHostname(Order $order, Product $product): string
    {
        $configSnapshot = array_merge(
            (array) (($product->purchase_requires ?? [])['upstream_default_config'] ?? []),
            (array) ($order->config_snapshot ?? [])
        );

        return trim((string) ($configSnapshot['hostname'] ?? $order->domain ?? ''));
    }

    private function resolveProductUpstreamProductId(Product $product): int
    {
        $upstreamProductId = $this->bindingResolver()->upstreamProductIdForProduct($product);

        if ($upstreamProductId !== null) {
            return (int) $upstreamProductId;
        }

        throw new BusinessException('商品上游绑定不存在，无法自动开通');
    }

    private function bindingResolver(): PluginBindingResolver
    {
        return $this->bindingResolver ??= app(PluginBindingResolver::class);
    }

    private function buildConfigOptionMap(Product $product, array $configSnapshot): array
    {
        $result = [];
        $options = ProductConfigOptionPresenter::present($product->config_options);
        $selectableFieldCounts = $this->selectableFieldCounts($options);

        // present() 补出商品内唯一的 form_key：官网按它提交，config_snapshot
        // 里的键也是它，这里必须同一口径才能取到值。
        foreach ($options as $item) {
            if ((int) ($item['hidden'] ?? 0) === 1 || (bool) ($item['hidden'] ?? false) === true) {
                continue;
            }

            // 「流量说明」等提示项不参与上游 configoption 提交，即使其 field
            // 与真实规格项重名（上游常见把提示项也标成 cpu）也不能映射。
            if ($this->isTextConfigOption($item)) {
                continue;
            }

            $optionId = $this->resolveOptionId($item);
            $field = $this->parseField($item);

            if ($optionId <= 0 || $field === '') {
                continue;
            }

            if (ProductConfigOptionPresenter::isRangeOptionType($item['option_type'] ?? 0)
                || ($item['option_mode'] ?? '') === 'range') {
                $value = $this->resolveSelectedConfigValue($item, $configSnapshot, $selectableFieldCounts);
                if ($value === null || $value === '') {
                    continue;
                }
                $result[$optionId] = (int) $value;

                continue;
            }

            if ($field === 'os' && ! empty($configSnapshot['os_sub_id'])) {
                $osSubId = $this->resolveSubId($item, $configSnapshot['os_sub_id']);
                if ($osSubId !== null) {
                    $result[$optionId] = $osSubId;

                    continue;
                }
            }

            $selected = $this->resolveSelectedConfigValue($item, $configSnapshot, $selectableFieldCounts);
            if ($selected === null || $selected === '') {
                continue;
            }

            $subId = $this->resolveSubId($item, $selected);
            if ($subId !== null) {
                $result[$optionId] = $subId;
            }
        }

        return $result;
    }

    /**
     * 统计真实可提交配置项里每个原始 field 的出现次数。
     *
     * present() 因 field 重名给出的 form_key 可能是 cpu#276032，而名称推导的
     * upstream_default_config 仍使用 cpu。只有该 field 在可提交项里唯一时，
     * 才允许回退读取原始 field，避免把同一个默认值误发给两个真实配置项。
     *
     * @param  array<int, array<string, mixed>>  $options
     * @return array<string, int>
     */
    private function selectableFieldCounts(array $options): array
    {
        $counts = [];

        foreach ($options as $item) {
            if ($this->isTextConfigOption($item)) {
                continue;
            }

            $field = trim((string) ($item['field'] ?? ''));
            if ($field !== '') {
                $counts[$field] = ($counts[$field] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isTextConfigOption(array $item): bool
    {
        return trim((string) ($item['option_mode'] ?? '')) === ProductConfigOptionPresenter::MODE_TEXT;
    }

    /**
     * 先按商品内唯一 form_key 取值；匹配不到时，只有原始 field 唯一才回退。
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $configSnapshot
     * @param  array<string, int>  $selectableFieldCounts
     */
    private function resolveSelectedConfigValue(array $item, array $configSnapshot, array $selectableFieldCounts): mixed
    {
        $formKey = trim((string) ($item['form_key'] ?? ''));
        $values = [];

        if ($formKey !== '') {
            $values[] = $configSnapshot[$formKey] ?? null;
        }

        $field = trim((string) ($item['field'] ?? ''));
        if ($field !== '' && ($selectableFieldCounts[$field] ?? 0) === 1) {
            $values[] = $configSnapshot[$field] ?? null;
        }

        foreach ($values as $value) {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            return $value;
        }

        return null;
    }

    private function resolveOptionId(array $item): int
    {
        foreach ([
            $item['id'] ?? null,
            $item['config_id'] ?? null,
            $item['extra']['id'] ?? null,
            $item['extra']['config_id'] ?? null,
        ] as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        foreach ([(array) ($item['sub'] ?? []), (array) ($item['extra']['sub'] ?? [])] as $subList) {
            foreach ($subList as $sub) {
                $configId = $sub['config_id'] ?? $sub['configid'] ?? null;
                if (is_numeric($configId) && (int) $configId > 0) {
                    return (int) $configId;
                }
            }
        }

        return 0;
    }

    private function resolveSubId(array $item, mixed $selected): ?int
    {
        $selected = trim((string) $selected);
        if ($selected === '') {
            return null;
        }

        foreach ((array) ($item['sub'] ?? []) as $sub) {
            if (! is_array($sub)) {
                continue;
            }

            if ((int) ($sub['hidden'] ?? 0) === 1 || (bool) ($sub['hidden'] ?? false) === true) {
                continue;
            }

            $subId = (int) ($sub['id'] ?? 0);
            if ($subId <= 0) {
                continue;
            }

            if ($selected === (string) $subId) {
                return $subId;
            }

            foreach (['value', 'option_name_first', 'option_name', 'version', 'label'] as $field) {
                if (trim((string) ($sub[$field] ?? '')) === $selected) {
                    return $subId;
                }
            }
        }

        // 商品名推导的兜底值是紧凑数字（如 1核1G → cpu=1、memory=1），
        // 上游子项文案可能是「1核 vCPU」「1G」（option_name_first 却是 1024）。
        // 数字型兜底值再与可见子项文案开头的数字比较；已有完整上下文的官网订单
        // 在前面精确匹配阶段就会命中，不受这一步影响。
        if (is_numeric($selected)) {
            foreach ((array) ($item['sub'] ?? []) as $sub) {
                if (! is_array($sub)) {
                    continue;
                }

                if ((int) ($sub['hidden'] ?? 0) === 1 || (bool) ($sub['hidden'] ?? false) === true) {
                    continue;
                }

                $subId = (int) ($sub['id'] ?? 0);
                if ($subId <= 0) {
                    continue;
                }

                foreach (['option_name_first', 'option_name', 'version'] as $labelKey) {
                    $label = trim((string) ($sub[$labelKey] ?? ''));
                    if ($label === '' || preg_match('/^(\d+(?:\.\d+)?)/u', $label, $matches) !== 1) {
                        continue;
                    }

                    if (abs((float) $matches[1] - (float) $selected) < 0.000001) {
                        return $subId;
                    }
                }
            }
        }

        // 不允许透传未出现在可见子项白名单中的任意数字 ID
        return null;
    }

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
        if (isset(self::TYPE_FIELD_MAP[$type])) {
            return self::TYPE_FIELD_MAP[$type];
        }

        $source = (string) ($item['option_name'] ?? $item['spec_key'] ?? '');
        $parts = explode('|', $source);

        return trim($parts[0]);
    }

    private function addProductToCart(Supplier $supplier, string $jwt, array $payload, array &$cookieJar): array
    {
        return $this->requestCartWithSession(
            $supplier,
            'POST',
            '/cart/add_to_shop',
            $payload,
            $jwt,
            $cookieJar,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ]
        );
    }

    private function clearCart(Supplier $supplier, string $jwt, array &$cookieJar): void
    {
        $response = $this->requestCartWithSession(
            $supplier,
            'POST',
            '/cart/clear',
            [],
            $jwt,
            $cookieJar,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ]
        );

        if ($this->hasSuccessfulUpstreamHttpStatus($response)
            && $this->extractResponseStatus($response) === 400
            && $this->isKnownEmptyCartResponse($response)) {
            return;
        }

        $this->assertUpstreamSuccess($response, [200], '清空上游购物车');
    }

    private function isKnownEmptyCartResponse(array $response): bool
    {
        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));

        return str_contains($message, '该订单已开通')
            && str_contains($message, '请勿重新开通');
    }

    private function requestCartWithSession(
        Supplier $supplier,
        string $method,
        string $uri,
        array|string $payload,
        string $jwt,
        array &$cookieJar,
        array $headers = [],
        array $query = []
    ): array {
        $meta = $this->transport->requestWithMeta(
            $supplier,
            $method,
            $uri,
            $payload,
            $jwt,
            $this->buildCartSessionHeaders($cookieJar, $headers),
            $query
        );

        $this->mergeResponseCookies($cookieJar, $meta['headers']);

        return $this->responseWithHttpCode($meta);
    }

    private function buildCartSessionHeaders(array $cookieJar, array $headers = []): array
    {
        if ($cookieJar === []) {
            return $headers;
        }

        return array_merge($headers, ['Cookie: '.$this->formatCookieJar($cookieJar)]);
    }

    private function formatCookieJar(array $cookieJar): string
    {
        $pairs = [];

        foreach ($cookieJar as $name => $value) {
            $name = trim((string) $name);
            $value = trim((string) $value);

            if ($name !== '' && $value !== '') {
                $pairs[] = "{$name}={$value}";
            }
        }

        return implode('; ', $pairs);
    }

    private function mergeResponseCookies(array &$cookieJar, array $responseHeaders): void
    {
        foreach ($responseHeaders as $header) {
            $line = trim((string) $header);
            if (! str_starts_with(strtolower($line), 'set-cookie:')) {
                continue;
            }

            $cookie = trim(substr($line, strlen('set-cookie:')));
            [$pair, $attributes] = array_pad(explode(';', $cookie, 2), 2, '');
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            $name = trim($name);
            $value = trim($value);

            if ($name === '') {
                continue;
            }

            if ($value === '' || str_contains(strtolower($attributes), 'max-age=0')) {
                unset($cookieJar[$name]);

                continue;
            }

            $cookieJar[$name] = $value;
        }
    }

    private function extractPayload(array $response): array
    {
        return ZjmfUpstreamResponse::payload($response);
    }

    private function extractInvoiceId(array $response, array $payload): int
    {
        $invoice = is_array($payload['invoice'] ?? null) ? $payload['invoice'] : [];

        return (int) (
            $payload['invoiceid']
            ?? $payload['invoice_id']
            ?? $invoice['id']
            ?? $response['invoiceid']
            ?? $response['invoice_id']
            ?? 0
        );
    }

    private function extractCartPosition(array $response, array $payload): int
    {
        foreach ([
            $payload['i'] ?? null,
            $payload['position'] ?? null,
            $response['i'] ?? null,
            $response['position'] ?? null,
            $response['data'] ?? null,
        ] as $candidate) {
            if (is_numeric($candidate) && (int) $candidate >= 0) {
                return (int) $candidate;
            }
        }

        // The standard endpoint omits i on some Mofang Finance releases.
        // The cart is cleared under the supplier-scoped lock before adding one item.
        return 0;
    }

    private function extractHostIds(array $response, array $payload): array
    {
        $hostIds = $payload['hostid']
            ?? $payload['host_id']
            ?? $payload['hostids']
            ?? $payload['host_ids']
            ?? $response['hostid']
            ?? $response['host_id']
            ?? $response['hostids']
            ?? $response['host_ids']
            ?? [];

        if (! is_array($hostIds)) {
            $hostIds = [$hostIds];
        }

        return array_values(array_filter(array_map(
            fn ($value) => is_numeric($value) && (int) $value > 0 ? (int) $value : null,
            $hostIds
        )));
    }

    private function assertUpstreamSuccess(array $response, array $allowedStatuses, string $action): void
    {
        if (array_key_exists(self::UPSTREAM_HTTP_CODE_META_KEY, $response)
            && ! $this->hasSuccessfulUpstreamHttpStatus($response)) {
            $this->throwUpstreamFailure($response, $action);
        }

        $hasStatus = array_key_exists('status', $response)
            || array_key_exists('code', $response)
            || array_key_exists('status_code', $response);

        if (! $hasStatus) {
            return;
        }

        $status = $this->extractResponseStatus($response);
        if (in_array($status, $allowedStatuses, true)) {
            return;
        }

        $this->throwUpstreamFailure($response, $action);
    }

    private function hasSuccessfulUpstreamHttpStatus(array $response): bool
    {
        return ZjmfUpstreamResponse::hasSuccessfulHttpStatus($response);
    }

    private function throwUpstreamFailure(array $response, string $action): never
    {
        $status = $this->extractResponseStatus($response);
        $message = trim((string) ($response['msg'] ?? $response['message'] ?? ''));
        Log::warning('[ZJMF 财务开通] 返回失败', [
            'action' => $action,
            'status' => $status,
            'http_code' => $response[self::UPSTREAM_HTTP_CODE_META_KEY] ?? null,
            'message' => SensitiveDataSanitizer::sanitizeText($message),
        ]);

        $userMessage = app(ProviderErrorMapper::class)->toUserMessage(ProviderKey::ZJMF_FINANCE_API, $action, $message);

        // 上游加购/结算是唯一的真实库存闸门：命中「库存不足」类文案时用分类异常上抛，
        // 编排层据此校准本地库存快照（上游 qty 只是展示口径）。
        // 用户文案与既有链路完全一致，只是异常类型不同。
        throw UpstreamStockShortageException::matches($message)
            ? new UpstreamStockShortageException($userMessage)
            : new BusinessException($userMessage);
    }

    private function extractResponseStatus(array $response): int
    {
        return ZjmfUpstreamResponse::status($response);
    }

    /**
     * Resolve a single upstream host without silently binding an ambiguous result.
     */
    private function resolveUniqueHostId(array $hostIds): int
    {
        $hostIds = array_values(array_unique(array_filter(
            array_map('intval', $hostIds),
            static fn (int $hostId): bool => $hostId > 0
        )));

        if (count($hostIds) !== 1) {
            throw new ProvisionRetryNotAllowedException(
                '上游返回多个或不明确的实例候选，已停止自动绑定，请人工核验后重试'
            );
        }

        return $hostIds[0];
    }

    private function findHostsForProvision(Supplier $supplier, string $jwt, int $invoiceId, string $hostname): array
    {
        throw_if($invoiceId <= 0 && $hostname === '', new BusinessException('缺少原账单或主机名，无法核查上游实例'));

        $matches = [];
        $seen = [];
        $limit = 100;

        for ($page = 1; $page <= 100; $page++) {
            $response = $this->responseWithHttpCode($this->transport->requestWithMeta(
                $supplier,
                'GET',
                '/host/list',
                [],
                $jwt,
                [],
                ['show_type' => 'list', 'orderby' => 'id', 'sort' => 'DESC', 'page' => $page, 'limit' => $limit],
            ));
            $this->assertUpstreamSuccess($response, [200], '查询上游实例');

            $payload = $this->extractPayload($response);
            $hosts = $payload['list'] ?? null;
            throw_unless(is_array($hosts), new BusinessException('供应商实例清单响应不完整'));
            $total = $payload['total'] ?? $payload['count'] ?? null;

            foreach ($hosts as $host) {
                $hostId = (int) ($host['id'] ?? 0);
                throw_if($hostId <= 0 || isset($seen[$hostId]), new BusinessException('供应商实例清单分页不完整'));
                $seen[$hostId] = true;

                $isMatch = $invoiceId > 0
                    ? (int) ($host['invoice_id'] ?? $host['invoiceid'] ?? 0) === $invoiceId
                    : strcasecmp(trim((string) ($host['domain'] ?? '')), $hostname) === 0;
                if ($isMatch) {
                    $matches[$hostId] = $host;
                }
            }
            if (is_numeric($total) ? count($seen) >= (int) $total : $hosts === []) {
                return $matches;
            }
            throw_if($hosts === [], new BusinessException('供应商实例清单与记录总数不符'));
        }

        throw new BusinessException('供应商实例清单超出可核对范围');
    }

    /**
     * 保留底层 HTTP 状态，避免上游 4xx/5xx JSON 缺少业务状态码时被误判为成功。
     */
    private function responseWithHttpCode(array $meta): array
    {
        return ZjmfUpstreamResponse::withHttpCode($meta);
    }

    private function assertHostDetailPresent(array $hostDetail, int $hostId): void
    {
        if ((int) ($hostDetail['id'] ?? $hostDetail['host_id'] ?? $hostDetail['hostid'] ?? 0) === $hostId) {
            return;
        }

        Log::warning('[ZJMF 财务开通] 上游实例详情缺失或标识不符，已停止标记开通成功', [
            'upstream_host_id' => $hostId,
        ]);

        throw new BusinessException('上游未返回实例详情，无法确认开通结果，请稍后重试或先核实上游实例');
    }

    /**
     * The host list is not guaranteed to carry product ownership metadata, but
     * host detail normally includes product_id/productid/pid. If it does, a
     * mismatch is an integrity failure and must not be accepted silently.
     */
    private function assertHostMatchesProduct(array $hostDetail, int $expectedProductId): void
    {
        if ($expectedProductId <= 0) {
            return;
        }

        foreach (['product_id', 'productid', 'pid'] as $field) {
            $actualProductId = (int) ($hostDetail[$field] ?? 0);
            if ($actualProductId > 0 && $actualProductId !== $expectedProductId) {
                throw new ProvisionRetryNotAllowedException(
                    '上游实例与本地商品不匹配，已停止自动绑定，请人工核验'
                );
            }
        }
    }

    private function assertHostMatchesRequestedHostname(array $hostDetail, string $expectedHostname): void
    {
        $expectedHostname = strtolower(rtrim(trim($expectedHostname), '.'));
        if ($expectedHostname === '') {
            return;
        }

        $actualHostname = '';
        foreach (['domain', 'hostname', 'host'] as $field) {
            $candidate = strtolower(rtrim(trim((string) ($hostDetail[$field] ?? '')), '.'));
            if ($candidate !== '') {
                $actualHostname = $candidate;

                break;
            }
        }

        if ($actualHostname !== '' && $actualHostname !== $expectedHostname) {
            throw new ProvisionRetryNotAllowedException(
                '上游实例与请求主机名不匹配，已停止自动绑定，请人工核验'
            );
        }
    }

    private function resolveCurrencyId(Order $order, Product $product, array $upstreamProductConfig, int $upstreamProductId): int
    {
        $configSnapshot = (array) ($order->config_snapshot ?? []);
        $candidates = [
            $configSnapshot['currencyid'] ?? null,
            $configSnapshot['currency_id'] ?? null,
            $product->getAttribute('currency_id'),
        ];

        foreach ((array) ($upstreamProductConfig['product_pricings'] ?? []) as $pricing) {
            if (! is_array($pricing)) {
                continue;
            }

            $pricedProductId = (int) ($pricing['relid'] ?? 0);
            if ($pricedProductId > 0 && $pricedProductId !== $upstreamProductId) {
                continue;
            }

            $candidates[] = $pricing['currency'] ?? $pricing['currencyid'] ?? $pricing['currency_id'] ?? null;
        }

        foreach ((array) ($product->config_options ?? []) as $option) {
            foreach ((array) ((array) $option)['sub'] as $subOption) {
                foreach ((array) (((array) $subOption)['pricings'] ?? []) as $pricing) {
                    if (is_array($pricing)) {
                        $candidates[] = $pricing['currency'] ?? $pricing['currencyid'] ?? $pricing['currency_id'] ?? null;
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                return (int) $candidate;
            }
        }

        throw new BusinessException('无法确定上游商品币种，已停止创建上游订单');
    }

    private function resolveOsSelectionId(Product $product, array $configOption): int
    {
        foreach ((array) ($product->config_options ?? []) as $item) {
            $item = (array) $item;
            if ($this->parseField($item) !== 'os') {
                continue;
            }

            $optionId = $this->resolveOptionId($item);
            $selectionId = $configOption[$optionId] ?? null;
            if (is_numeric($selectionId) && (int) $selectionId > 0) {
                return (int) $selectionId;
            }
        }

        return 0;
    }

    private function generateProvisionPassword(): string
    {
        $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';

        for ($i = 0; $i < 13; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return substr($password.'Aa1', 0, 16);
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
