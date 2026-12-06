<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Automation\Heartbeat\HeartbeatScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SchedulerHalfMinuteCommand extends Command
{
    protected $signature = 'scheduler:half-minute';

    protected $description = '执行已注册的 30 秒实例状态快照任务';

    public function handle(HeartbeatScheduler $scheduler): int
    {
        return $scheduler->runHalfMinuteTasks(CarbonImmutable::now()) ? self::SUCCESS : self::FAILURE;
    }
}
