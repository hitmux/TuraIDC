<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\OAuth\SaveOAuthProviderRequest;
use App\Models\OAuthProvider;
use App\Services\Auth\OAuth\OAuthProviderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 第三方登录提供商配置。
 *
 * 保持薄层控制器：CRUD 事务、行锁、历史绑定防碰撞、URL 归一化与密文隔离全部下沉至 OAuthProviderService。
 */
class OAuthProviderController extends Controller
{
    public function __construct(
        private readonly OAuthProviderService $providerService,
    ) {}

    public function index(): JsonResponse
    {
        return $this->success($this->providerService->listForAdmin());
    }

    public function store(SaveOAuthProviderRequest $request): JsonResponse
    {
        $provider = $this->providerService->create(
            data: $request->validated(),
            operatorId: (int) ($request->user()->id ?? 0),
            ip: (string) $request->ip(),
        );

        return $this->success(['id' => (int) $provider->id], '第三方登录配置已创建');
    }

    public function update(SaveOAuthProviderRequest $request, OAuthProvider $provider): JsonResponse
    {
        $updated = $this->providerService->update(
            provider: $provider,
            data: $request->validated(),
            operatorId: (int) ($request->user()->id ?? 0),
            ip: (string) $request->ip(),
        );

        return $this->success(['id' => (int) $updated->id], '第三方登录配置已保存');
    }

    public function destroy(Request $request, OAuthProvider $provider): JsonResponse
    {
        $this->providerService->delete(
            provider: $provider,
            operatorId: (int) ($request->user()->id ?? 0),
            ip: (string) $request->ip(),
        );

        return $this->success(null, '第三方登录配置已删除');
    }
}
