<?php

declare(strict_types=1);

namespace App\Http\Controllers\Site\V2;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;

/**
 * 站长配置的统计代码片段（原样返回，仅限官网公开面消费）。
 *
 * 独立于 /v2/site/config：片段可能到 20KB，而 config 是首页每次必拉的载荷，
 * 有 50KB 体积断言，塞进去会挤占首屏预算；且只有不经过 SSR 的 SPA 兜底路径
 * 需要运行时拉取，按需一条接口最省。
 *
 * 安全边界：
 * - 写入端严格限制为仅超级管理员（AdminPermissions::ALL）可修改，普通子管理员
 *   即使具备 SETTINGS_MANAGE 也返回 403，且每次变更均强制记录操作审计日志；
 * - 仅允许官网（SeoRenderService 与 frontend-user-v3-www）注入，管理端与用户控制台严禁调用。
 */
class AnalyticsController extends Controller
{
    private const SETTING_GROUP = 'basic';

    private const SETTING_KEY = 'analytics_head_code';

    public function show(): JsonResponse
    {
        $code = (string) Setting::getValue(self::SETTING_GROUP, self::SETTING_KEY, '');

        return $this->success(['code' => $code]);
    }
}
