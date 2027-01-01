<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\BrowserSessionController;
use App\Http\Controllers\Client\V2\AuthController;
use App\Http\Controllers\Client\V2\InvoiceWorkflowController;
use App\Http\Controllers\Client\V2\RechargeController;
use App\Http\Controllers\Client\V2\ServiceConsoleController;
use App\Http\Controllers\Client\V2\ServiceController;
use App\Http\Controllers\Client\V2\VerificationController;
use App\Models\User;
use App\Services\Auth\AuthPageTurnstileGateService;
use App\Services\Security\EmailPolicyService;
use App\Support\ApiResponseBuilder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClientAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return ApiResponseBuilder::error(40100, '未认证');
        }

        if (! $user instanceof User) {
            return ApiResponseBuilder::error(40300, '仅允许客户访问');
        }

        if ((int) $user->status !== 1) {
            return ApiResponseBuilder::error(40300, '当前账号已被禁用');
        }

        if (trim((string) ($user->email ?? '')) !== ''
            && app(EmailPolicyService::class)->isBanned((string) $user->email)) {
            return ApiResponseBuilder::error(EmailPolicyService::BANNED_ERROR_CODE, '该邮箱已被永久封禁，无法访问', null, 403);
        }

        if ($user->trashed()) {
            return ApiResponseBuilder::error(40300, '当前账号不可用');
        }

        if (ForbidAdminImpersonationMutation::isImpersonation($user->currentAccessToken())
            && ! $this->allowsImpersonation($request)) {
            return ApiResponseBuilder::error(40300, '代登录会话禁止执行此操作', null, 403);
        }

        $turnstileDenied = app(AuthPageTurnstileGateService::class)
            ->denyIfRequired($request, AuthPageTurnstileGateService::SCOPE_CLIENT);
        if ($turnstileDenied !== null) {
            return $turnstileDenied;
        }

        return $next($request);
    }

    private function allowsImpersonation(Request $request): bool
    {
        $action = $request->route()?->getActionName();
        if (in_array($action, [AuthController::class.'@logout', BrowserSessionController::class.'@migrate'], true)) {
            return true;
        }

        return in_array($request->method(), ['GET', 'HEAD'], true)
            && ! in_array($action, [
                InvoiceWorkflowController::class.'@queryAlipayStatus',
                RechargeController::class.'@status',
                ServiceConsoleController::class.'@vnc',
                ServiceController::class.'@connection',
                VerificationController::class.'@status',
            ], true);
    }
}
