<?php

declare(strict_types=1);

namespace App\Services\ClientServiceConsole;

use App\Models\Supplier;
use App\Services\Upstream\Contracts\ProvidesBoundedCustomModulePage;
use App\Services\Upstream\Support\UpstreamRequestDeadline;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

final class NatModulePageReader
{
    private const RETRY_DELAY_MS = 120;

    public static function lock(int $supplierId, int $hostId): Lock
    {
        // 能力、详情和队列共享供应商实例级锁，不等待正在执行的探测。
        return Cache::lock("service_console:nat_probe:{$supplierId}:{$hostId}", 30);
    }

    /**
     * @template T
     *
     * @param  Closure(string): (T|null)  $accept
     * @return T|null
     */
    public static function read(
        ProvidesBoundedCustomModulePage $runtime,
        Supplier $supplier,
        int $hostId,
        string $jwt,
        string $moduleKey,
        Closure $accept,
        int $budgetMs,
        int $attempts,
        int $usableAttempts = 1,
        bool $tryFallback = false,
    ): mixed {
        $deadline = new UpstreamRequestDeadline($budgetMs);

        for ($attempt = 1; $attempt <= $attempts && $deadline->remainingMilliseconds() > 0; $attempt++) {
            $html = self::fetch($runtime, $supplier, $hostId, $jwt, $moduleKey, $deadline, $tryFallback && $attempt === $attempts);
            if ($deadline->remainingMilliseconds() <= 0) {
                break;
            }

            if (ServiceNatService::isUsableModulePage($html)) {
                $result = $accept($html);
                if ($result !== null) {
                    return $result;
                }

                if (--$usableAttempts === 0) {
                    break;
                }
            }

            if ($attempt === $attempts || $deadline->remainingMilliseconds() <= self::RETRY_DELAY_MS) {
                break;
            }

            usleep(self::RETRY_DELAY_MS * 1000);
        }

        return null;
    }

    private static function fetch(
        ProvidesBoundedCustomModulePage $runtime,
        Supplier $supplier,
        int $hostId,
        string $jwt,
        string $moduleKey,
        UpstreamRequestDeadline $deadline,
        bool $fallback,
    ): string {
        try {
            $html = $runtime->fetchCustomModulePageWithin($supplier, $hostId, $moduleKey, $jwt, $deadline, $fallback);
        } catch (\Throwable) {
            return '';
        }

        if (! $fallback) {
            return $html;
        }

        $body = trim($html, "\xEF\xBB\xBF");
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return $body;
        }

        $payload = $decoded['data'] ?? $decoded;
        if (is_string($payload)) {
            return $payload;
        }

        foreach (['html', 'content', 'view', 'template'] as $key) {
            if (is_string($payload[$key] ?? null) && trim($payload[$key]) !== '') {
                return $payload[$key];
            }
        }

        return '';
    }
}
