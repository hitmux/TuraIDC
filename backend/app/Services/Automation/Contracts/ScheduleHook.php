<?php

declare(strict_types=1);

namespace App\Services\Automation\Contracts;

interface ScheduleHook
{
    public function handle(string $hook, array $context = []): mixed;
}
