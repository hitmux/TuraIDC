<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Constants\OrderStatus;
use App\Constants\PaymentStatus;
use App\Http\Resources\Finance\FinanceLedgerResource;
use App\Models\AccountTransaction;
use App\Models\Invoice;
use App\Models\OperationLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentCallback;
use App\Models\Service;
use App\Models\User;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Support\AdminPrivacy;
use App\Support\ServiceHostname;
use App\Support\SqlLike;
use App\Support\VersionedJson;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class FinanceLedgerQueryService
{
    private const SUMMARY_CACHE_TTL_SECONDS = 30;

    public function paginateForClient(User $user, array $filters, int $perPage): array
    {
        $paginator = $this->buildQuery(array_merge($filters, ['user_id' => (int) $user->id]))->paginate($perPage);

        return [
            'list' => collect(FinanceLedgerResource::collection($paginator->items())->resolve())
                ->map(fn (array $item) => $this->sanitizeClientLedgerPayload($item))
                ->values()
                ->all(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    public function paginateForAdmin(array $filters, int $perPage): array
    {
        $paginator = $this->buildQuery($filters)->paginate($perPage);

        return [
            'list' => FinanceLedgerResource::collection($paginator->items())->resolve(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    public function paginatorForUser(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->buildQuery(array_merge($filters, ['user_id' => (int) $user->id]))->paginate($perPage);
    }

    public function detailForClient(User $user, int $ledgerId): array
    {
        $record = $this->buildQuery(['user_id' => (int) $user->id], true, true)
            ->where('account_transactions.id', $ledgerId)
            ->firstOrFail();

        return $this->buildClientDetailPayload($record);
    }

    public function detailForAdmin(int $ledgerId): array
    {
        $record = $this->buildQuery([], true, true)
            ->where('account_transactions.id', $ledgerId)
            ->firstOrFail();

        return $this->buildDetailPayload($record);
    }

    public function summaryForClient(User $user, array $filters): array
    {
        return $this->summary(array_merge($filters, ['user_id' => (int) $user->id]), $user);
    }

    public function summaryForAdmin(array $filters): array
    {
        return $this->summary($filters);
    }

    private function summary(array $filters, ?User $boundUser = null): array
    {
        $cacheKey = $this->buildSummaryCacheKey($filters);
        $cached = Cache::get($cacheKey);

        if (is_array($cached) && $cached !== []) {
            $balance = $boundUser?->balance;
            if ($balance === null && ! empty($filters['user_id'])) {
                $balance = optional(User::query()->find((int) $filters['user_id']))->balance;
            }
            $cached['cash_balance'] = number_format((float) ($balance ?? 0), 2, '.', '');
            unset($cached['balance']);

            return $cached;
        }

        $baseQuery = AccountTransaction::query()
            ->where('account_type', 'cash');

        $this->applyFilters($baseQuery, $filters);

        $rechargeTypes = [FinanceLedgerEventType::RECHARGE, FinanceLedgerEventType::MANUAL_RECHARGE];
        [$rechargeInSql, $rechargeInBindings] = $this->eventTypeInSql('account_transactions.event_type', $rechargeTypes);
        [$invoicePaymentSql, $invoicePaymentBindings] = $this->eventTypeInSql('account_transactions.event_type', [
            FinanceLedgerEventType::INVOICE_PAYMENT,
        ]);
        [$invoiceRefundSql, $invoiceRefundBindings] = $this->eventTypeInSql('account_transactions.event_type', [
            FinanceLedgerEventType::INVOICE_REFUND,
        ]);
        [$manualAdjustSql, $manualAdjustBindings] = $this->eventTypeInSql('account_transactions.event_type', [
            FinanceLedgerEventType::MANUAL_DEDUCTION,
            FinanceLedgerEventType::SYSTEM_ADJUSTMENT,
        ]);

        $summaryRow = (clone $baseQuery)
            ->selectRaw('COALESCE(SUM(CASE WHEN change_amount > 0 THEN change_amount ELSE 0 END), 0) as total_in')
            ->selectRaw('COALESCE(SUM(CASE WHEN change_amount < 0 THEN ABS(change_amount) ELSE 0 END), 0) as total_out')
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN {$rechargeInSql} THEN change_amount ELSE 0 END), 0) as recharge_in",
                $rechargeInBindings
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN {$invoicePaymentSql} THEN ABS(change_amount) ELSE 0 END), 0) as invoice_payment_out",
                $invoicePaymentBindings
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN {$invoiceRefundSql} THEN change_amount ELSE 0 END), 0) as refund_in",
                $invoiceRefundBindings
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN {$manualAdjustSql} AND change_amount < 0 THEN ABS(change_amount) ELSE 0 END), 0) as manual_adjust_out",
                $manualAdjustBindings
            )
            ->first();

        $invoiceQuery = Invoice::query();
        if (! empty($filters['user_id'])) {
            $invoiceQuery->where('user_id', (int) $filters['user_id']);
        }
        $this->applyDateFilter($invoiceQuery, $filters);
        $invoiceSummary = $invoiceQuery
            ->selectRaw('COUNT(*) as total_invoices')
            ->selectRaw('COALESCE(SUM(CASE WHEN status IN (0, 3) THEN amount - COALESCE(paid_amount, 0) ELSE 0 END), 0) as unpaid_amount')
            ->selectRaw('COALESCE(SUM(CASE WHEN status IN (0, 3) THEN 1 ELSE 0 END), 0) as unpaid_count')
            ->first();

        $recharge30Days = (clone $baseQuery)
            ->where('created_at', '>=', now()->subDays(30))
            ->whereIn('event_type', $this->expandEventTypes($rechargeTypes))
            ->sum('change_amount');

        $refund30Days = (clone $baseQuery)
            ->where('created_at', '>=', now()->subDays(30))
            ->whereIn('event_type', $this->expandEventTypes([FinanceLedgerEventType::INVOICE_REFUND]))
            ->sum('change_amount');

        $balance = $boundUser?->balance;
        if ($balance === null && ! empty($filters['user_id'])) {
            $balance = optional(User::query()->find((int) $filters['user_id']))->balance;
        }

        $result = [
            'cash_balance' => number_format((float) ($balance ?? 0), 2, '.', ''),
            'total_in' => number_format((float) ($summaryRow->total_in ?? 0), 2, '.', ''),
            'total_out' => number_format((float) ($summaryRow->total_out ?? 0), 2, '.', ''),
            'total_count' => (int) ($summaryRow->total_count ?? 0),
            'recharge_in' => number_format((float) ($summaryRow->recharge_in ?? 0), 2, '.', ''),
            'invoice_payment_out' => number_format((float) ($summaryRow->invoice_payment_out ?? 0), 2, '.', ''),
            'refund_in' => number_format((float) ($summaryRow->refund_in ?? 0), 2, '.', ''),
            'manual_adjust_out' => number_format((float) ($summaryRow->manual_adjust_out ?? 0), 2, '.', ''),
            'unpaid_amount' => number_format((float) ($invoiceSummary->unpaid_amount ?? 0), 2, '.', ''),
            'unpaid_count' => (int) ($invoiceSummary->unpaid_count ?? 0),
            'total_invoices' => (int) ($invoiceSummary->total_invoices ?? 0),
            'recent_30d_recharge' => number_format((float) $recharge30Days, 2, '.', ''),
            'recent_30d_refund' => number_format((float) $refund30Days, 2, '.', ''),
        ];

        Cache::put($cacheKey, $result, now()->addSeconds(self::SUMMARY_CACHE_TTL_SECONDS));

        return $result;
    }

    /**
     * summary 的缓存键必须覆盖全部参与计算的过滤条件。
     *
     * 原实现只拼了 user_id 与日期区间，而 summary() 里的 applyFilters 会应用全部 9 类过滤
     * （event_type / direction / tab / status / invoice_no / payment_no / keyword / service_id / 日期）。
     * 结果是同一用户在 30 秒 TTL 内切换 tab 或改 event_type 时，第二次会命中第一次的缓存，
     * 返回与当前筛选条件不符的汇总数字。写法对齐 AdminLogService::buildListSummaryCacheKey。
     *
     * @param  array<string, mixed>  $filters
     */
    private function buildSummaryCacheKey(array $filters): string
    {
        ksort($filters);

        return 'finance:ledger:summary:v2:'.md5((string) json_encode(
            $filters,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * @return Builder<AccountTransaction>
     */
    private function buildQuery(array $filters, bool $withRelations = true, bool $includeCallbacks = false): Builder
    {
        $query = AccountTransaction::query()
            ->where('account_type', 'cash')
            ->select('account_transactions.*');

        if ($withRelations) {
            $query->with(['user']);
        }

        $this->applyFilters($query, $filters);

        $rows = $query->orderByDesc('created_at')->orderByDesc('id');

        if ($withRelations) {
            $this->attachContextResolvers($rows, $includeCallbacks);
        }

        return $rows;
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (! empty($filters['event_type'])) {
            $query->whereIn('event_type', $this->expandEventTypes([(string) $filters['event_type']]));
        }

        if (! empty($filters['direction'])) {
            if ($filters['direction'] === FinanceLedgerEventType::DIRECTION_IN) {
                $query->where('change_amount', '>', 0);
            } elseif ($filters['direction'] === FinanceLedgerEventType::DIRECTION_OUT) {
                $query->where('change_amount', '<', 0);
            }
        }

        $this->applyDateFilter($query, $filters);

        if (! empty($filters['service_id'])) {
            $this->applyServiceFilter($query, (int) $filters['service_id']);
        }

        if (! empty($filters['tab'])) {
            match ($filters['tab']) {
                'invoices' => $query->whereIn('event_type', $this->expandEventTypes([
                    FinanceLedgerEventType::INVOICE_PAYMENT,
                    FinanceLedgerEventType::INVOICE_REFUND,
                ])),
                'balance' => $query->whereIn('event_type', $this->expandEventTypes([
                    FinanceLedgerEventType::RECHARGE,
                    FinanceLedgerEventType::RECHARGE_REFUND,
                    FinanceLedgerEventType::MANUAL_RECHARGE,
                    FinanceLedgerEventType::MANUAL_DEDUCTION,
                    FinanceLedgerEventType::SYSTEM_ADJUSTMENT,
                    FinanceLedgerEventType::REFERRAL_CREDIT_CASH,
                    FinanceLedgerEventType::VERIFICATION_FEE,
                ])),
                'recharge' => $query->whereIn('event_type', $this->expandEventTypes([
                    FinanceLedgerEventType::RECHARGE,
                    FinanceLedgerEventType::RECHARGE_REFUND,
                    FinanceLedgerEventType::MANUAL_RECHARGE,
                ])),
                'adjustment' => $query->whereIn('event_type', $this->expandEventTypes([
                    FinanceLedgerEventType::MANUAL_DEDUCTION,
                    FinanceLedgerEventType::SYSTEM_ADJUSTMENT,
                ])),
                default => null,
            };
        }

        if (isset($filters['status']) && $filters['status'] !== '') {
            $status = (int) $filters['status'];
            $query->where(function (Builder $builder) use ($status): void {
                $builder->where(function (Builder $inner) use ($status): void {
                    $inner->where('source_type', 'invoice')
                        ->whereExists(function ($subQuery) use ($status): void {
                            $subQuery->selectRaw('1')
                                ->from('invoices')
                                ->whereNull('invoices.deleted_at')
                                ->whereColumn('invoices.id', 'account_transactions.source_id')
                                ->where('invoices.status', $status);
                        });
                })->orWhere(function (Builder $inner) use ($status): void {
                    $inner->where('source_type', 'payment')
                        ->whereExists(function ($subQuery) use ($status): void {
                            $subQuery->selectRaw('1')
                                ->from('payments')
                                ->whereNull('payments.deleted_at')
                                ->whereColumn('payments.id', 'account_transactions.source_id')
                                ->where('payments.status', $status);
                        });
                });
            });
        }

        if (! empty($filters['invoice_no'])) {
            $invoiceNoLike = SqlLike::contains(trim((string) $filters['invoice_no']));

            $query->where(function (Builder $builder) use ($invoiceNoLike): void {
                $builder->where(function (Builder $inner) use ($invoiceNoLike): void {
                    $inner->where('source_type', 'invoice')
                        ->whereExists(function ($subQuery) use ($invoiceNoLike): void {
                            $subQuery->selectRaw('1')
                                ->from('invoices')
                                ->whereNull('invoices.deleted_at')
                                ->whereColumn('invoices.id', 'account_transactions.source_id')
                                ->where('invoices.invoice_no', 'like', $invoiceNoLike);
                        });
                })->orWhere(function (Builder $inner) use ($invoiceNoLike): void {
                    $inner->where('source_type', 'payment')
                        ->whereExists(function ($subQuery) use ($invoiceNoLike): void {
                            $subQuery->selectRaw('1')
                                ->from('payments')
                                ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                                ->whereNull('payments.deleted_at')
                                ->whereNull('invoices.deleted_at')
                                ->whereColumn('payments.id', 'account_transactions.source_id')
                                ->where('invoices.invoice_no', 'like', $invoiceNoLike);
                        });
                });
            });
        }

        if (! empty($filters['payment_no'])) {
            $paymentNoLike = SqlLike::contains(trim((string) $filters['payment_no']));

            $query->where(function (Builder $builder) use ($paymentNoLike): void {
                $builder->where(function (Builder $inner) use ($paymentNoLike): void {
                    $inner->where('source_type', 'payment')
                        ->whereExists(function ($subQuery) use ($paymentNoLike): void {
                            $subQuery->selectRaw('1')
                                ->from('payments')
                                ->whereNull('payments.deleted_at')
                                ->whereColumn('payments.id', 'account_transactions.source_id')
                                ->where('payments.payment_no', 'like', $paymentNoLike);
                        });
                })->orWhere(function (Builder $inner) use ($paymentNoLike): void {
                    $inner->where('source_type', 'invoice')
                        ->whereExists(function ($subQuery) use ($paymentNoLike): void {
                            $subQuery->selectRaw('1')
                                ->from('payments')
                                ->whereNull('payments.deleted_at')
                                ->whereColumn('payments.invoice_id', 'account_transactions.source_id')
                                ->where('payments.payment_no', 'like', $paymentNoLike);
                        });
                });
            });
        }

        if (! empty($filters['keyword'])) {
            $keyword = trim((string) $filters['keyword']);

            // digital exact match → user_id
            if (ctype_digit($keyword)) {
                $query->where('user_id', (int) $keyword);
            } else {
                $keywordLike = SqlLike::contains($keyword);

                $query->where(function (Builder $builder) use ($keywordLike): void {
                    $builder->where(function (Builder $inner) use ($keywordLike): void {
                        $inner->where('source_type', 'invoice')
                            ->where(function (Builder $match) use ($keywordLike): void {
                                $match->whereExists(function ($subQuery) use ($keywordLike): void {
                                    $subQuery->selectRaw('1')
                                        ->from('invoices')
                                        ->whereNull('invoices.deleted_at')
                                        ->whereColumn('invoices.id', 'account_transactions.source_id')
                                        ->where('invoices.invoice_no', 'like', $keywordLike);
                                })->orWhereExists(function ($subQuery) use ($keywordLike): void {
                                    $subQuery->selectRaw('1')
                                        ->from('payments')
                                        ->whereNull('payments.deleted_at')
                                        ->whereColumn('payments.invoice_id', 'account_transactions.source_id')
                                        ->where('payments.payment_no', 'like', $keywordLike);
                                });
                            });
                    })->orWhere(function (Builder $inner) use ($keywordLike): void {
                        $inner->where('source_type', 'payment')
                            ->where(function (Builder $match) use ($keywordLike): void {
                                $match->whereExists(function ($subQuery) use ($keywordLike): void {
                                    $subQuery->selectRaw('1')
                                        ->from('payments')
                                        ->whereNull('payments.deleted_at')
                                        ->whereColumn('payments.id', 'account_transactions.source_id')
                                        ->where('payments.payment_no', 'like', $keywordLike);
                                })->orWhereExists(function ($subQuery) use ($keywordLike): void {
                                    $subQuery->selectRaw('1')
                                        ->from('payments')
                                        ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                                        ->whereNull('payments.deleted_at')
                                        ->whereNull('invoices.deleted_at')
                                        ->whereColumn('payments.id', 'account_transactions.source_id')
                                        ->where('invoices.invoice_no', 'like', $keywordLike);
                                });
                            });
                    });
                });
            }
        }
    }

    private function applyServiceFilter(Builder $query, int $serviceId): void
    {
        if ($serviceId <= 0) {
            return;
        }

        $query->where(function (Builder $builder) use ($serviceId): void {
            $builder->where(function (Builder $inner) use ($serviceId): void {
                $inner->where('source_type', 'invoice')
                    ->whereExists(function ($subQuery) use ($serviceId): void {
                        $subQuery->selectRaw('1')
                            ->from('invoices')
                            ->whereNull('invoices.deleted_at')
                            ->whereColumn('invoices.id', 'account_transactions.source_id')
                            ->where(function ($scope) use ($serviceId): void {
                                $scope->where('invoices.service_id', $serviceId)
                                    ->orWhereExists(function ($orderQuery) use ($serviceId): void {
                                        $orderQuery->selectRaw('1')
                                            ->from('orders')
                                            ->whereNull('orders.deleted_at')
                                            ->whereColumn('orders.id', 'invoices.order_id')
                                            ->where('orders.service_id', $serviceId);
                                    });
                            });
                    });
            })->orWhere(function (Builder $inner) use ($serviceId): void {
                $inner->where('source_type', 'payment')
                    ->whereExists(function ($subQuery) use ($serviceId): void {
                        $subQuery->selectRaw('1')
                            ->from('payments')
                            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                            ->whereNull('payments.deleted_at')
                            ->whereNull('invoices.deleted_at')
                            ->whereColumn('payments.id', 'account_transactions.source_id')
                            ->where(function ($scope) use ($serviceId): void {
                                $scope->where('invoices.service_id', $serviceId)
                                    ->orWhereExists(function ($orderQuery) use ($serviceId): void {
                                        $orderQuery->selectRaw('1')
                                            ->from('orders')
                                            ->whereNull('orders.deleted_at')
                                            ->whereColumn('orders.id', 'invoices.order_id')
                                            ->where('orders.service_id', $serviceId);
                                    });
                            });
                    });
            });
        });
    }

    private function applyDateFilter(Builder $query, array $filters): void
    {
        $start = trim((string) ($filters['start_date'] ?? ''));
        $end = trim((string) ($filters['end_date'] ?? ''));

        if ($start === '' && $end === '') {
            return;
        }

        if ($start !== '' && $end !== '') {
            $query->whereBetween('created_at', [
                CarbonImmutable::parse($start)->startOfDay(),
                CarbonImmutable::parse($end)->endOfDay(),
            ]);

            return;
        }

        if ($start !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($start)->startOfDay());

            return;
        }

        $query->where('created_at', '<=', CarbonImmutable::parse($end)->endOfDay());
    }

    private function attachContextResolvers(Builder $query, bool $includeCallbacks = false): void
    {
        $query->afterQuery(function ($records) use ($includeCallbacks) {
            $isCollection = $records instanceof Collection;
            $items = $isCollection ? $records : collect($records);
            if ($items->isEmpty()) {
                return $records;
            }

            $invoiceIds = $items
                ->filter(fn ($item) => (string) ($item->source_type ?? '') === 'invoice')
                ->pluck('source_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            $paymentIds = $items
                ->filter(fn ($item) => (string) ($item->source_type ?? '') === 'payment')
                ->pluck('source_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            // Payment-sourced ledger rows reference their invoice indirectly. Include those
            // invoice IDs (and on detail views, payment callbacks) in the same eager-load batch
            // so row loops never fall back to N+1 queries on payment_callbacks or invoices.
            $paymentQuery = Payment::query()->whereIn('id', array_unique($paymentIds));
            if ($includeCallbacks) {
                $paymentQuery->with(['callbacks' => fn ($relation) => $relation->orderBy('received_at')->orderBy('id')]);
            }
            $paymentMap = $paymentQuery
                ->get()
                ->keyBy('id');

            $invoiceIds = array_values(array_unique(array_merge(
                $invoiceIds,
                $paymentMap
                    ->pluck('invoice_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->all()
            )));

            $invoiceMap = Invoice::query()
                ->with([
                    'payments' => function ($relation) use ($includeCallbacks): void {
                        if ($includeCallbacks) {
                            $relation->with(['callbacks' => fn ($callbackQuery) => $callbackQuery->orderBy('received_at')->orderBy('id')]);
                        }
                        $relation->orderByDesc('id');
                    },
                    'service:id,name,domain,status,expires_at,provision_data',
                    'order:id,order_no,type,service_id,billing_cycle,quantity,remark,operator,trace_id,product_spec_snapshot',
                ])
                ->whereIn('id', $invoiceIds)
                ->get()
                ->map(function (Invoice $invoice) {
                    $invoice->setAttribute('type_label', InvoiceType::label((string) $invoice->type));

                    return $invoice;
                })
                ->keyBy('id');

            foreach ($items as $item) {
                $invoice = null;
                $payment = null;

                if ((string) ($item->source_type ?? '') === 'invoice') {
                    $invoice = $invoiceMap->get((int) ($item->source_id ?? 0));
                    $payment = $invoice?->payments?->first();
                } elseif ((string) ($item->source_type ?? '') === 'payment') {
                    $payment = $paymentMap->get((int) ($item->source_id ?? 0));
                    $invoice = $payment?->invoice_id ? $invoiceMap->get((int) $payment->invoice_id) : null;
                }

                $item->setRelation('invoice', $invoice);
                $item->setRelation('payment', $payment);
            }

            return $isCollection ? $items : $items->all();
        });
    }

    private function buildDetailPayload(AccountTransaction $record): array
    {
        $base = FinanceLedgerResource::make($record)->resolve();
        $invoice = $record->getRelationValue('invoice');
        $payment = $record->getRelationValue('payment');
        $order = $invoice?->order_id ? Order::query()->find((int) $invoice->order_id) : null;
        $paymentCallbacks = $this->buildPaymentCallbacks($payment);

        return array_merge($base, [
            'related_service' => $this->buildRelatedServicePayload($invoice, $order),
            'audit' => [
                'source_chain' => $this->buildSourceChain($record, $invoice, $payment, $order),
                'status_timeline' => $this->buildStatusTimeline($record, $invoice, $payment, $order, $paymentCallbacks),
                'audit_logs' => $this->buildAuditLogs($record, $invoice, $payment, $order),
                'payment_callbacks' => $paymentCallbacks,
                'trace_links' => $this->buildTraceLinks($record, $invoice, $payment, $order),
            ],
        ]);
    }

    private function buildClientDetailPayload(AccountTransaction $record): array
    {
        $base = $this->sanitizeClientLedgerPayload(FinanceLedgerResource::make($record)->resolve());
        $invoice = $record->getRelationValue('invoice');
        $order = $invoice?->order_id ? Order::query()->find((int) $invoice->order_id) : null;

        return array_merge($base, [
            'related_service' => $this->buildRelatedServicePayload($invoice, $order),
        ]);
    }

    private function sanitizeClientLedgerPayload(array $payload): array
    {
        unset($payload['trace_id']);

        return $payload;
    }

    private function buildRelatedServicePayload(?Invoice $invoice, ?Order $order): ?array
    {
        $service = $invoice?->service;
        $serviceId = (int) (($service->id ?? ($invoice->service_id ?? $order->service_id ?? 0)) ?: 0);

        $configSnapshot = is_array($invoice->config_snapshot ?? null)
            ? (array) $invoice->config_snapshot
            : (is_array($order->config_snapshot ?? null) ? (array) $order->config_snapshot : []);
        $configSnapshot = VersionedJson::withoutMeta($configSnapshot) ?? [];

        $pricingSnapshot = is_array($invoice->config_pricing_snapshot ?? null)
            ? (array) $invoice->config_pricing_snapshot
            : (is_array($order->config_pricing_snapshot ?? null) ? (array) $order->config_pricing_snapshot : []);
        $pricingSnapshot = VersionedJson::withoutMeta($pricingSnapshot) ?? [];

        $productDisplayName = trim((string) ($invoice->display_product_name ?? $order->display_product_name ?? $invoice->product_spec_snapshot ?? $order->product_spec_snapshot ?? ''));
        if ($serviceId <= 0 && $productDisplayName === '' && $configSnapshot === [] && $pricingSnapshot === []) {
            return null;
        }

        $provisionData = $this->serviceProvisionData($service);
        $configItems = collect((array) data_get($pricingSnapshot, 'items', []))
            ->filter(fn ($item) => is_array($item))
            ->map(fn (array $item) => [
                'field' => trim((string) ($item['field'] ?? '')),
                'label' => trim((string) ($item['label'] ?? '')),
                'value' => trim((string) (($item['value_label'] ?? $item['value'] ?? ''))),
                'amount' => number_format((float) ($item['amount'] ?? 0), 2, '.', ''),
            ])
            ->values()
            ->all();

        $totalAmount = trim((string) data_get($pricingSnapshot, 'total_amount', ''));
        if ($totalAmount === '') {
            $totalAmount = number_format((float) ($invoice->amount ?? $order->amount ?? 0), 2, '.', '');
        }

        return [
            'service_id' => $serviceId,
            'service_name' => ServiceHostname::resolveInstanceName($service, $provisionData),
            'hostname' => ServiceHostname::resolveDisplayDomain($service, $provisionData),
            'product_display_name' => $productDisplayName,
            'billing_cycle' => (string) ($invoice->billing_cycle ?? $order->billing_cycle ?? ''),
            'quantity' => (int) data_get($pricingSnapshot, 'quantity', $invoice->quantity ?? $order->quantity ?? 1),
            'base_amount' => trim((string) data_get($pricingSnapshot, 'base_amount', '')),
            'config_amount' => trim((string) data_get($pricingSnapshot, 'config_amount', '')),
            'setup_fee' => trim((string) data_get($pricingSnapshot, 'setup_fee', '')),
            'total_amount' => $totalAmount,
            'config_snapshot' => $configSnapshot,
            'config_items' => $configItems,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceProvisionData(?Service $service): array
    {
        if (! $service instanceof Service) {
            return [];
        }

        $legacy = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $projection = app(PluginBindingResolver::class)->serviceProvisionProjection($service);
        $provisionData = $projection === [] ? $legacy : array_replace($legacy, $projection);

        return app(PluginBindingResolver::class)->sanitizeServiceProvisionData($provisionData);
    }

    private function buildSourceChain(AccountTransaction $record, ?Invoice $invoice, ?Payment $payment, ?Order $order): array
    {
        $items = [];

        $standaloneSourceNode = $this->buildStandaloneSourceNode($record);
        if ($standaloneSourceNode !== null) {
            $items[] = $standaloneSourceNode;
        }

        if ($order instanceof Order) {
            $items[] = [
                'key' => 'order',
                'label' => '来源订单',
                'id' => (int) $order->id,
                'no' => (string) $order->order_no,
                'status' => (int) $order->status,
                'status_label' => OrderStatus::$labels[(int) $order->status] ?? (string) $order->status,
                'occurred_at' => ($order->paid_at ?? $order->created_at)?->format('Y-m-d H:i:s'),
                'description' => trim((string) $order->display_product_name) !== '' ? (string) $order->display_product_name : '订单记录',
            ];
        }

        if ($invoice instanceof Invoice) {
            $items[] = [
                'key' => 'invoice',
                'label' => '关联账单',
                'id' => (int) $invoice->id,
                'no' => (string) $invoice->invoice_no,
                'status' => (int) $invoice->status,
                'status_label' => InvoiceStatus::$labels[(int) $invoice->status] ?? (string) $invoice->status,
                'occurred_at' => $invoice->created_at?->format('Y-m-d H:i:s'),
                'description' => InvoiceType::label((string) $invoice->type),
            ];
        }

        if ($payment instanceof Payment) {
            $items[] = [
                'key' => 'payment',
                'label' => '关联支付',
                'id' => (int) $payment->id,
                'no' => (string) $payment->payment_no,
                'status' => (int) $payment->status,
                'status_label' => PaymentStatus::$labels[(int) $payment->status] ?? (string) $payment->status,
                'occurred_at' => ($payment->paid_at ?? $payment->created_at)?->format('Y-m-d H:i:s'),
                'description' => $payment->gatewayKey() !== '' ? $payment->gatewayKey() : '支付记录',
            ];
        }

        $items[] = [
            'key' => 'ledger',
            'label' => '资金台账',
            'id' => (int) $record->id,
            'no' => 'LEDGER-'.(int) $record->id,
            'status' => null,
            'status_label' => $this->eventStatusLabel($record, $invoice, $payment),
            'occurred_at' => $record->created_at?->format('Y-m-d H:i:s'),
            'description' => trim((string) ($record->remark ?? '')) ?: FinanceLedgerEventType::label((string) $record->event_type),
        ];

        return $items;
    }

    private function buildStatusTimeline(
        AccountTransaction $record,
        ?Invoice $invoice,
        ?Payment $payment,
        ?Order $order,
        array $paymentCallbacks = [],
    ): array {
        $timeline = collect();

        if ($order instanceof Order) {
            $timeline->push([
                'key' => 'order',
                'label' => '订单状态',
                'status' => (int) $order->status,
                'status_label' => OrderStatus::$labels[(int) $order->status] ?? (string) $order->status,
                'occurred_at' => ($order->paid_at ?? $order->updated_at ?? $order->created_at)?->format('Y-m-d H:i:s'),
                'source' => $order->order_no,
                'description' => trim((string) $order->display_product_name),
            ]);
        }

        if ($invoice instanceof Invoice) {
            $timeline->push([
                'key' => 'invoice',
                'label' => '账单状态',
                'status' => (int) $invoice->status,
                'status_label' => InvoiceStatus::$labels[(int) $invoice->status] ?? (string) $invoice->status,
                'occurred_at' => ($invoice->paid_at ?? $invoice->updated_at ?? $invoice->created_at)?->format('Y-m-d H:i:s'),
                'source' => $invoice->invoice_no,
                'description' => InvoiceType::label((string) $invoice->type),
            ]);
        }

        if ($payment instanceof Payment) {
            $timeline->push([
                'key' => 'payment',
                'label' => '支付状态',
                'status' => (int) $payment->status,
                'status_label' => PaymentStatus::$labels[(int) $payment->status] ?? (string) $payment->status,
                'occurred_at' => ($payment->paid_at ?? $payment->updated_at ?? $payment->created_at)?->format('Y-m-d H:i:s'),
                'source' => $payment->payment_no,
                'description' => $payment->gatewayKey(),
            ]);
        }

        foreach ($paymentCallbacks as $callback) {
            $timeline->push([
                'key' => 'payment_callback_'.(int) ($callback['id'] ?? 0),
                'label' => ($callback['callback_type'] ?? '') === 'refund' ? '退款回调' : '支付回调',
                'status' => (int) ($callback['is_verified'] ?? 0),
                'status_label' => (int) ($callback['is_verified'] ?? 0) === 1 ? '回调已核验' : '回调待核验',
                'occurred_at' => (string) ($callback['received_at'] ?? ''),
                'source' => trim((string) ($callback['gateway_trade_no'] ?? '')) !== ''
                    ? (string) $callback['gateway_trade_no']
                    : ($payment->payment_no ?? ('CALLBACK-'.(int) ($callback['id'] ?? 0))),
                'description' => trim((string) ($callback['summary'] ?? '')),
            ]);
        }

        $timeline->push([
            'key' => 'ledger',
            'label' => '资金台账入账',
            'status' => null,
            'status_label' => $this->eventStatusLabel($record, $invoice, $payment),
            'occurred_at' => $record->created_at?->format('Y-m-d H:i:s'),
            'source' => 'LEDGER-'.(int) $record->id,
            'description' => trim((string) ($record->remark ?? '')) ?: FinanceLedgerEventType::label((string) $record->event_type),
        ]);

        return $timeline
            ->filter(fn (array $item) => trim((string) ($item['occurred_at'] ?? '')) !== '')
            ->sortBy('occurred_at')
            ->values()
            ->all();
    }

    private function buildAuditLogs(AccountTransaction $record, ?Invoice $invoice, ?Payment $payment, ?Order $order): array
    {
        $logs = collect();

        if ($invoice instanceof Invoice && $invoice->order_id) {
            $logs = $logs->merge(
                $this->queryOperationLogs('order', (int) $invoice->order_id)
            );
        }

        if ($invoice instanceof Invoice) {
            $logs = $logs->merge(
                $this->queryOperationLogs('invoice', (int) $invoice->id)
            );
        }

        if (trim((string) ($record->trace_id ?? '')) !== '') {
            $logs = $logs->merge($this->queryTraceLogs((string) $record->trace_id));
        }

        return $logs
            ->unique('id')
            ->sortByDesc('created_at')
            ->values()
            ->all();
    }

    private function buildPaymentCallbacks(?Payment $payment): array
    {
        if (! $payment instanceof Payment) {
            return [];
        }

        /** @var Collection<int, PaymentCallback> $callbacks */
        $callbacks = $payment->relationLoaded('callbacks')
            ? $payment->callbacks->sortBy([
                ['received_at', 'asc'],
                ['id', 'asc'],
            ])->values()
            : PaymentCallback::query()
                ->where('payment_id', (int) $payment->id)
                ->orderBy('received_at')
                ->orderBy('id')
                ->get();

        $items = [];
        foreach ($callbacks as $callback) {
            $payload = (array) ($callback->payload_json ?? []);

            $items[] = [
                'id' => (int) $callback->id,
                'callback_type' => (string) ($callback->callback_type ?? ''),
                'gateway_trade_no' => (string) ($callback->gateway_trade_no ?? ''),
                'is_verified' => (int) ($callback->is_verified ?? 0),
                'received_at' => $callback->received_at?->format('Y-m-d H:i:s'),
                'summary' => $this->stringifyDetail($payload),
                'payload' => $payload,
            ];
        }

        return $items;
    }

    private function buildTraceLinks(AccountTransaction $record, ?Invoice $invoice, ?Payment $payment, ?Order $order): array
    {
        $links = [];
        $traceId = trim((string) ($record->trace_id ?? ''));

        if ($traceId !== '') {
            $links[] = [
                'label' => '台账 Trace ID',
                'value' => $traceId,
                'kind' => 'trace_id',
            ];
        }

        if ($payment instanceof Payment) {
            $paymentTraceId = trim((string) data_get($payment->callbackPayload(), 'trace_id', ''));
            if ($paymentTraceId !== '' && $paymentTraceId !== $traceId) {
                $links[] = [
                    'label' => '支付回调 Trace ID',
                    'value' => $paymentTraceId,
                    'kind' => 'trace_id',
                ];
            }

            $tradeNo = trim((string) ($payment->trade_no ?? ''));
            if ($tradeNo !== '') {
                $links[] = [
                    'label' => '渠道交易号',
                    'value' => $tradeNo,
                    'kind' => 'trade_no',
                ];
            }
        }

        if ($invoice instanceof Invoice) {
            $links[] = [
                'label' => '账单号',
                'value' => (string) $invoice->invoice_no,
                'kind' => 'invoice_no',
            ];
        }

        if ($order instanceof Order) {
            $links[] = [
                'label' => '订单号',
                'value' => (string) $order->order_no,
                'kind' => 'order_no',
            ];
        }

        return $links;
    }

    private function queryOperationLogs(string $module, int $subjectId): array
    {
        if ($subjectId <= 0) {
            return [];
        }

        return OperationLog::query()
            ->where('module', $module)
            ->where('subject_id', $subjectId)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (OperationLog $log) => $this->transformOperationLog($log))
            ->values()
            ->all();
    }

    private function queryTraceLogs(string $traceId): array
    {
        return OperationLog::query()
            ->where('context->trace_id', $traceId)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (OperationLog $log) => $this->transformOperationLog($log))
            ->values()
            ->all();
    }

    private function buildStandaloneSourceNode(AccountTransaction $record): ?array
    {
        $sourceType = trim((string) ($record->source_type ?: $record->origin_type));
        $sourceId = (int) ($record->source_id ?: $record->origin_id ?: 0);

        if ($sourceType === '' || in_array($sourceType, ['invoice', 'payment', 'order'], true)) {
            return null;
        }

        $sourceNo = $sourceId > 0 ? strtoupper($sourceType).'-'.$sourceId : strtoupper($sourceType);

        return [
            'key' => 'source',
            'label' => $this->sourceTypeLabel($sourceType),
            'id' => $sourceId > 0 ? $sourceId : null,
            'no' => $sourceNo,
            'status' => null,
            'status_label' => trim((string) ($record->operator ?? '')) ?: '系统触发',
            'occurred_at' => $record->created_at?->format('Y-m-d H:i:s'),
            'description' => trim((string) ($record->remark ?? '')) ?: $this->sourceTypeDescription($sourceType),
        ];
    }

    private function sourceTypeLabel(string $sourceType): string
    {
        return match ($sourceType) {
            'manual_adjustment' => '人工调账来源',
            'referral_withdrawal' => '返佣转余额来源',
            default => '来源对象',
        };
    }

    private function sourceTypeDescription(string $sourceType): string
    {
        return match ($sourceType) {
            'manual_adjustment' => '后台人工发起的加款或扣款动作',
            'referral_withdrawal' => '返佣或奖励转入现金余额',
            default => $sourceType,
        };
    }

    private function transformOperationLog(OperationLog $log): array
    {
        $privacy = AdminPrivacy::current();
        $detail = (array) $privacy->payload((array) ($log->detail ?? []));

        return [
            'id' => (int) $log->id,
            'module' => (string) ($log->module ?? ''),
            'action' => (string) ($log->action ?? ''),
            'user_type' => (string) ($log->user_type ?? ''),
            'user_id' => $log->user_id !== null ? (int) $log->user_id : null,
            'subject_id' => $log->subject_id !== null ? (int) $log->subject_id : null,
            'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
            'ip_address' => $privacy->ip($log->ip_address ?? ''),
            'trace_id' => trim((string) ($detail['trace_id'] ?? '')),
            'operator_name' => trim((string) ($detail['operator_name'] ?? $detail['actor_name'] ?? '')),
            'summary' => $this->stringifyDetail($detail),
            'detail' => $detail,
            'tone' => $this->resolveOperationLogTone((string) ($log->action ?? '')),
        ];
    }

    private function resolveOperationLogTone(string $action): string
    {
        return match (true) {
            str_contains($action, 'refund') => 'danger',
            str_contains($action, 'cancel'), str_contains($action, 'unpaid') => 'warning',
            str_contains($action, 'paid'), str_contains($action, 'create') => 'success',
            default => 'info',
        };
    }

    private function eventStatusLabel(AccountTransaction $record, ?Invoice $invoice, ?Payment $payment): string
    {
        if ($payment instanceof Payment) {
            return PaymentStatus::$labels[(int) $payment->status] ?? (string) $payment->status;
        }

        if ($invoice instanceof Invoice) {
            return InvoiceStatus::$labels[(int) $invoice->status] ?? (string) $invoice->status;
        }

        return FinanceLedgerEventType::label((string) $record->event_type);
    }

    private function stringifyDetail(array $detail): string
    {
        if ($detail === []) {
            return '-';
        }

        $pairs = [];
        foreach ($detail as $key => $value) {
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif ($value === null) {
                $value = '';
            }

            $pairs[] = "{$key}: {$value}";
        }

        return implode(' | ', $pairs);
    }

    /**
     * 将标准化 event_type 集合在 PHP 层反向展开为等价的原始值集合，
     * 使 WHERE 条件直接走 event_type 列索引而不是 CASE 表达式全表扫描。
     *
     * @param  list<string>  $eventTypes
     * @return list<string>
     */
    private function expandEventTypes(array $eventTypes): array
    {
        $reverseMap = [
            FinanceLedgerEventType::INVOICE_PAYMENT => [FinanceLedgerEventType::INVOICE_PAYMENT, 'consume'],
            FinanceLedgerEventType::INVOICE_REFUND => [FinanceLedgerEventType::INVOICE_REFUND, 'refund'],
            FinanceLedgerEventType::MANUAL_DEDUCTION => [FinanceLedgerEventType::MANUAL_DEDUCTION, 'admin_deduct', 'deduct'],
            FinanceLedgerEventType::SYSTEM_ADJUSTMENT => [FinanceLedgerEventType::SYSTEM_ADJUSTMENT, 'adjust'],
            FinanceLedgerEventType::REFERRAL_CREDIT_CASH => [FinanceLedgerEventType::REFERRAL_CREDIT_CASH, 'referral_withdraw_approved'],
        ];

        $expanded = [];
        foreach ($eventTypes as $rawEventType) {
            $trimmed = trim((string) $rawEventType);
            if ($trimmed === '') {
                continue;
            }

            $normalized = FinanceLedgerEventType::normalize($trimmed);
            foreach ($reverseMap[$normalized] ?? [$normalized] as $candidate) {
                $expanded[] = $candidate;
            }
            $expanded[] = $trimmed;
        }

        return array_values(array_unique($expanded));
    }

    /**
     * @param  list<string>  $eventTypes
     * @return array{0: string, 1: list<string>}
     */
    private function eventTypeInSql(string $column, array $eventTypes): array
    {
        $values = $this->expandEventTypes($eventTypes);
        if ($values === []) {
            return ['1 = 0', []];
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        return ["{$column} IN ({$placeholders})", $values];
    }
}
