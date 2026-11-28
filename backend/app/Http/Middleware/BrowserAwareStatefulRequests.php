<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\BrowserSessionService;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/** 显式 PAT 与浏览器 Cookie transport 不得回退到另一个 web guard 身份。 */
final class BrowserAwareStatefulRequests extends EnsureFrontendRequestsAreStateful
{
    public function handle($request, $next)
    {
        if ($request->headers->has('Authorization') || app(BrowserSessionService::class)->isBrowser($request)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
