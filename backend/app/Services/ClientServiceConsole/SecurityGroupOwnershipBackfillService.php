<?php

declare(strict_types=1);

namespace App\Services\ClientServiceConsole;

use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 存量租户安全组归属回填服务（SEC-005 升级兼容）。
 *
 * 仅从 operation_logs 的 `service.console.security_group.create` 与
 * `service.console.security_group.delete` 重放正整数 `group_id` 差集，
 * 严格忽略 `apply` 动作与 `group_name` 文本，持行锁幂等合并写入
 * `services.provision_data['owned_security_group_ids']`。
 */
final class SecurityGroupOwnershipBackfillService
{
    public const OWNED_SECURITY_GROUP_IDS_KEY = 'owned_security_group_ids';

    public const ACTION_CREATE = 'service.console.security_group.create';

    public const ACTION_DELETE = 'service.console.security_group.delete';

    /**
     * @return array{scanned_logs: int, matched_services: int, updated_services: int, backfilled_group_links: int}
     */
    public function backfill(?int $serviceId = null, bool $dryRun = false): array
    {
        $summary = [
            'scanned_logs' => 0,
            'matched_services' => 0,
            'updated_services' => 0,
            'backfilled_group_links' => 0,
        ];

        if (! Schema::hasTable('operation_logs') || ! Schema::hasTable('services')) {
            return $summary;
        }

        /** @var array<int, array<int, true>> $activeGroupsByService */
        $activeGroupsByService = [];

        $query = DB::table('operation_logs')
            ->select(['id', 'subject_id', 'action', 'context'])
            ->where('module', 'service')
            ->whereIn('action', [self::ACTION_CREATE, self::ACTION_DELETE])
            ->orderBy('id');

        if ($serviceId !== null && $serviceId > 0) {
            $query->where('subject_id', $serviceId);
        }

        $query->chunkById(500, function ($rows) use (&$summary, &$activeGroupsByService): void {
            foreach ($rows as $row) {
                $summary['scanned_logs']++;

                $context = $this->decodeContext($row->context ?? null);
                $resolvedServiceId = $this->parsePositiveInt($row->subject_id ?? null);
                if ($resolvedServiceId === 0) {
                    $resolvedServiceId = $this->parsePositiveInt($context['service_id'] ?? null);
                }

                $groupId = $this->parsePositiveInt($context['group_id'] ?? null);
                if ($resolvedServiceId <= 0 || $groupId <= 0) {
                    continue;
                }

                if ((string) $row->action === self::ACTION_CREATE) {
                    $activeGroupsByService[$resolvedServiceId][$groupId] = true;
                } elseif ((string) $row->action === self::ACTION_DELETE) {
                    unset($activeGroupsByService[$resolvedServiceId][$groupId]);
                }
            }
        });

        foreach ($activeGroupsByService as $targetServiceId => $groupIdMap) {
            $historicalIds = array_keys($groupIdMap);
            sort($historicalIds, SORT_NUMERIC);
            if ($historicalIds === []) {
                continue;
            }

            $summary['matched_services']++;

            if ($dryRun) {
                $existingService = Service::query()->whereKey($targetServiceId)->first(['id', 'provision_data']);
                if (! $existingService instanceof Service) {
                    continue;
                }
                $provisionData = is_array($existingService->provision_data ?? null) ? $existingService->provision_data : [];
                $existingIds = $this->normalizePositiveIntIds((array) ($provisionData[self::OWNED_SECURITY_GROUP_IDS_KEY] ?? []));
                $added = array_values(array_diff($historicalIds, $existingIds));
                if ($added !== []) {
                    $summary['updated_services']++;
                    $summary['backfilled_group_links'] += count($added);
                }

                continue;
            }

            $addedCount = DB::transaction(function () use ($targetServiceId, $historicalIds): int {
                $locked = Service::query()->lockForUpdate()->find($targetServiceId);
                if (! $locked instanceof Service) {
                    return 0;
                }

                $provisionData = is_array($locked->provision_data ?? null) ? $locked->provision_data : [];
                $existingIds = $this->normalizePositiveIntIds((array) ($provisionData[self::OWNED_SECURITY_GROUP_IDS_KEY] ?? []));
                $mergedIds = $this->normalizePositiveIntIds(array_merge($existingIds, $historicalIds));

                if ($mergedIds === $existingIds) {
                    return 0;
                }

                $provisionData[self::OWNED_SECURITY_GROUP_IDS_KEY] = $mergedIds;
                $locked->forceFill(['provision_data' => $provisionData])->save();

                return count($mergedIds) - count($existingIds);
            });

            if ($addedCount > 0) {
                $summary['updated_services']++;
                $summary['backfilled_group_links'] += $addedCount;
            }
        }

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeContext(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function parsePositiveInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }

        if (is_string($value) && ctype_digit(trim($value))) {
            $parsed = (int) trim($value);

            return $parsed > 0 ? $parsed : 0;
        }

        return 0;
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return list<int>
     */
    private function normalizePositiveIntIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            $parsed = $this->parsePositiveInt($value);
            if ($parsed > 0) {
                $ids[$parsed] = true;
            }
        }

        $result = array_keys($ids);
        sort($result, SORT_NUMERIC);

        return $result;
    }
}
