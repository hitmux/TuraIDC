<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\ApiAccessRequest;
use App\Services\OpenApi\ApiAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ApiAccessController extends Controller
{
    public function show(Request $request, ApiAccessService $access): JsonResponse
    {
        return $this->success($access->status($request->user()));
    }

    public function store(ApiAccessRequest $request, ApiAccessService $access): JsonResponse
    {
        return $this->success($access->apply($request->user(), $request->validated('reason')), 'API 申请已提交，请等待管理员审核');
    }
}
