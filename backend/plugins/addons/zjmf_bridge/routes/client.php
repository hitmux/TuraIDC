<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use TuraIDC\Plugins\Addons\ZjmfBridge\Http\Controllers\AgentController;

Route::post('/agent/apply', [AgentController::class, 'store'])->middleware('throttle:30,1,bridge-api-apply');
Route::post('/agent/rotate', [AgentController::class, 'rotate'])->middleware('throttle:10,1,bridge-api-rotate');
Route::get('/agent/info', [AgentController::class, 'info'])->middleware('throttle:30,1,bridge-api-info');
