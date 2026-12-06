<?php

declare(strict_types=1);

namespace App\Services\Automation\Heartbeat;

use RuntimeException;

final class ScheduleTaskIncomplete extends RuntimeException
{
    /** @param array<string, mixed> $summary */
    public function __construct(public readonly array $summary)
    {
        parent::__construct(($summary['outcome'] ?? '') === 'partial_failure'
            ? '本次同步部分失败，须补跑失败对象'
            : '本次同步失败，须重试');
    }
}
