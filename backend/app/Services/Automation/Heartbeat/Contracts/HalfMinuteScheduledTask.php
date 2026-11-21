<?php

declare(strict_types=1);

namespace App\Services\Automation\Heartbeat\Contracts;

/** 从独立的 30 秒入口执行，只用于只读上游并更新本地快照的任务。 */
interface HalfMinuteScheduledTask extends ScheduledTask {}
