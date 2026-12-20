<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\DemoStyle\Lib;

use App\Exceptions\BusinessException;
use App\Services\Automation\Contracts\ScheduleHook;

final class DemoStyleHook implements ScheduleHook
{
    /**
     * @return array<string, mixed>
     */
    public function handle(string $hook, array $context = []): array
    {
        if (app()->environment('production')) {
            throw new BusinessException('示例扩展插件禁止在生产环境运行', 42200);
        }

        return [
            'handled' => true,
            'hook' => $hook,
            'addon' => 'demo_style',
            'source' => (string) ($context['source'] ?? 'unknown'),
            'task_key' => $context['task_key'] ?? null,
        ];
    }
}
