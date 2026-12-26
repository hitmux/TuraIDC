<?php

declare(strict_types=1);

use App\Http\Controllers\Internal\V1\OpsInternalController;
use App\Http\Controllers\Internal\V1\VncRelayInternalController;
use Illuminate\Support\Facades\Route;

// 同仓 Go 模块化子系统（turaidc-edge）专用本地环回控制面路由。
// 强制经由 internal.subsystem 中间件执行环回白名单 + HMAC-SHA256 + Nonce 防重放校验。
Route::prefix('vnc')->group(function (): void {
    Route::post('/consume', [VncRelayInternalController::class, 'consume'])
        ->middleware('throttle:3000,1,internal-vnc-consume')
        ->name('internal.v1.vnc.consume');
    Route::post('/refresh', [VncRelayInternalController::class, 'refresh'])
        ->middleware('throttle:1200,1,internal-vnc-refresh')
        ->name('internal.v1.vnc.refresh');
});

Route::prefix('ops')->group(function (): void {
    Route::post('/flush-ip-ban-hits', [OpsInternalController::class, 'flushIpBanHits'])
        ->middleware('throttle:300,1,internal-ops-flush')
        ->name('internal.v1.ops.flush-ip-ban-hits');
});
