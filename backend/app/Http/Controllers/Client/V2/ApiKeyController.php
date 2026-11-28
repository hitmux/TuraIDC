<?php

declare(strict_types=1);

namespace App\Http\Controllers\Client\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\V2\ApiKey\StoreApiKeyRequest;
use App\Http\Requests\Client\V2\ApiKey\UpdateApiKeyRequest;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Services\OpenApi\ApiAccessService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\OpenApiConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiKeyController extends Controller
{
    /** 管理员停用标记（复用 api_keys.status VARCHAR(16) 列，避免破坏性改表）。 */
    private const STATUS_ADMIN_DISABLED = 'admin_disabled';

    public function __construct(
        private readonly ApiKeyService $keys,
        private readonly ApiAccessService $apiAccess,
        private readonly OpenApiConfig $openApiConfig,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $items = ApiKey::query()
            ->where('user_id', (int) $request->user()->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (ApiKey $key) => $this->present($key));

        return $this->success(['list' => $items]);
    }

    public function store(StoreApiKeyRequest $request): JsonResponse
    {
        $data = $request->validated();
        [$key, $plain] = $this->keys->createForUser(
            $request->user(),
            (string) $data['name'],
            (array) ($data['scopes'] ?? []),
            isset($data['expires_at']) && $data['expires_at'] !== '' ? (string) $data['expires_at'] : null,
            (array) ($data['ip_allowlist'] ?? []),
        );

        return $this->success([
            'key' => $this->present($key),
            'secret' => $plain,
            'secret_warning' => '密钥仅显示这一次，请立即妥善保存。',
        ], 'API 密钥创建成功');
    }

    public function update(UpdateApiKeyRequest $request, int $id): JsonResponse
    {
        $key = $this->findOwnedKey($request, $id);
        $updated = $this->keys->update($key, $request->validated());

        return $this->success(['key' => $this->present($updated)], 'API 密钥已更新');
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:enabled,disabled']]);
        $key = $this->findOwnedKey($request, $id);
        $user = $request->user();

        if ($data['status'] === 'enabled') {
            if ((string) $key->status === self::STATUS_ADMIN_DISABLED) {
                throw new BusinessException('该 API 密钥已被管理员停用，无法自行重新启用', 40300, 403);
            }

            $this->apiAccess->assertApproved($user);
            if (! $this->openApiConfig->enabled()) {
                throw new BusinessException('系统未开放 API 密钥功能', 40300, 403);
            }
            if ((int) $key->api_access_version !== (int) $user->api_access_version) {
                throw new BusinessException('API 密钥已撤销，请重新生成', 40300, 403);
            }

            $key->forceFill(['status' => ApiKey::STATUS_ENABLED])->save();

            return $this->success(['key' => $this->present($key)], '密钥已启用');
        }

        // 保留管理员停用标记，避免客户端先置 disabled 再置 enabled 抹除管理员停用状态。
        if ((string) $key->status !== self::STATUS_ADMIN_DISABLED) {
            $key->forceFill(['status' => ApiKey::STATUS_DISABLED])->save();
        }

        return $this->success(['key' => $this->present($key)], '密钥已停用');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $key = $this->findOwnedKey($request, $id);
        $key->delete();

        return $this->success([], 'API 密钥已删除');
    }

    public function usageLogs(Request $request, int $id): JsonResponse
    {
        $this->findOwnedKey($request, $id);

        $logs = ApiKeyUsageLog::query()
            ->where('api_key_id', $id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (ApiKeyUsageLog $log) => [
                'method' => (string) $log->method,
                'path' => (string) $log->path,
                'status_code' => (int) $log->status_code,
                'ip' => (string) $log->ip,
                'duration_ms' => (int) $log->duration_ms,
                'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
            ]);

        return $this->success(['list' => $logs]);
    }

    private function findOwnedKey(Request $request, int $id): ApiKey
    {
        $key = ApiKey::query()
            ->where('user_id', (int) $request->user()->id)
            ->find($id);

        if (! $key) {
            throw new BusinessException('API 密钥不存在', 40400, 404);
        }

        return $key;
    }

    private function present(ApiKey $key): array
    {
        return [
            'id' => (int) $key->id,
            'name' => (string) $key->name,
            'key_prefix' => (string) $key->key_prefix,
            'secret_last4' => (string) $key->secret_last4,
            'scopes' => is_array($key->scopes) ? $key->scopes : [],
            'expires_at' => $key->expires_at?->format('Y-m-d H:i:s'),
            'ip_allowlist' => is_array($key->ip_allowlist) ? $key->ip_allowlist : [],
            'status' => (string) $key->status === ApiKey::STATUS_ENABLED ? ApiKey::STATUS_ENABLED : ApiKey::STATUS_DISABLED,
            'disabled_by_admin' => (string) $key->status === self::STATUS_ADMIN_DISABLED,
            'last_used_at' => $key->last_used_at?->format('Y-m-d H:i:s'),
            'created_at' => $key->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
