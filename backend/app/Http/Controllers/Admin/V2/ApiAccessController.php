<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\ApiAccessReviewRequest;
use App\Models\User;
use App\Services\OpenApi\ApiAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ApiAccessController extends Controller
{
    public function show(Request $request, User $user, ApiAccessService $access): JsonResponse
    {
        return $this->success($access->status($user));
    }

    public function update(ApiAccessReviewRequest $request, User $user, ApiAccessService $access): JsonResponse
    {
        return $this->success($access->review(
            $user,
            $request->validated('decision'),
            $request->validated('version'),
            (int) $request->user()->id,
        ), 'API 审批状态已更新');
    }
}
