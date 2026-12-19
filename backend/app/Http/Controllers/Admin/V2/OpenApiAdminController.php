<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\OpenApi\ListOpenApiKeysRequest;
use App\Http\Requests\Admin\V2\OpenApi\ListOpenApiUsageLogsRequest;
use App\Http\Requests\Admin\V2\OpenApi\ListUpstreamUsageLogsRequest;
use App\Http\Requests\Admin\V2\OpenApi\SaveOpenApiConfigRequest;
use App\Http\Requests\Admin\V2\OpenApi\UpdateOpenApiKeyStatusRequest;
use App\Http\Resources\Admin\V2\AdminOpenApiKeyResource;
use App\Http\Resources\Admin\V2\AdminOpenApiUsageLogResource;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Setting;
use App\Services\OpenApi\OpenApiConfig;
use App\Support\SqlLike;
use Illuminate\Http\JsonResponse;

class OpenApiAdminController extends Controller
{
    /** 管理员停用标记（复用 api_keys.status VARCHAR(16) 列，阻止客户端自行恢复）。 */
    private const STATUS_ADMIN_DISABLED = 'admin_disabled';

    public function __construct(private readonly OpenApiConfig $config) {}

    public function config(): JsonResponse
    {
        // 统一走 toArray()：原先手写返回比 toArray() 少 usage_log_retention_days，
        // 导致读（GET config）与写（saveConfig 返回）拿到的 payload 形状不一致。
        return $this->success($this->config->toArray());
    }

    public function saveConfig(SaveOpenApiConfigRequest $request): JsonResponse
    {
        $data = $request->validated();

        $values = [];
        foreach (['enabled', 'require_phone', 'require_verified'] as $booleanKey) {
            if (array_key_exists($booleanKey, $data)) {
                $values[$booleanKey] = in_array($data[$booleanKey], [1, '1', true, 'true'], true) ? '1' : '0';
            }
        }
        foreach (['max_keys_per_user', 'rate_limit', 'write_rate_limit', 'usage_log_retention_days'] as $integerKey) {
            if (array_key_exists($integerKey, $data)) {
                $values[$integerKey] = (string) (int) $data[$integerKey];
            }
        }

        if ($values !== []) {
            Setting::setValues(OpenApiConfig::GROUP, $values);
        }

        return $this->success($this->config->toArray(), '开放接口配置已更新');
    }

    public function keys(ListOpenApiKeysRequest $request): JsonResponse
    {
        $data = $request->validated();
        $page = $request->pageNumber();
        $pageSize = $request->pageSize();

        $query = ApiKey::query()->with('user:id,email,phone,nickname,status');

        $keyword = trim((string) ($data['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($builder) use ($keyword): void {
                $builder->where('name', 'like', SqlLike::contains($keyword))
                    ->orWhere('key_prefix', 'like', SqlLike::contains($keyword));
            });
        }

        $status = trim((string) ($data['status'] ?? ''));
        if ($status === ApiKey::STATUS_ENABLED) {
            $query->where('status', ApiKey::STATUS_ENABLED);
        } elseif ($status === ApiKey::STATUS_DISABLED) {
            $query->whereIn('status', [ApiKey::STATUS_DISABLED, self::STATUS_ADMIN_DISABLED]);
        }

        $paginator = $query->orderByDesc('id')->paginate($pageSize, ['*'], 'page', $page);

        return $this->paginate($paginator, AdminOpenApiKeyResource::class);
    }

    public function setStatus(UpdateOpenApiKeyStatusRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();
        $key = $this->findKey($id);

        $storedStatus = $data['status'] === 'enabled' ? ApiKey::STATUS_ENABLED : self::STATUS_ADMIN_DISABLED;
        $key->forceFill(['status' => $storedStatus])->save();
        $key->loadMissing('user:id,email,phone,nickname,status');

        return $this->success(
            ['key' => AdminOpenApiKeyResource::make($key)->resolve($request)],
            $data['status'] === 'enabled' ? '密钥已启用' : '密钥已停用'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $key = $this->findKey($id);
        $key->delete();

        return $this->success([], 'API 密钥已删除');
    }

    public function usageLogs(ListOpenApiUsageLogsRequest $request, int $id): JsonResponse
    {
        $this->findKey($id);

        $page = $request->pageNumber();
        $pageSize = $request->pageSize();

        $paginator = ApiKeyUsageLog::query()
            ->where('api_key_id', $id)
            ->orderByDesc('created_at')
            ->paginate($pageSize, ['*'], 'page', $page);

        return $this->paginate($paginator, AdminOpenApiUsageLogResource::class);
    }

    /**
     * 魔方财务上游链路（channel=zjmf_upstream）的调用审计。
     *
     * 该链路的日志 api_key_id 固定写 0 哨兵（凭据不在 api_keys 表），
     * 走 usageLogs() 会被 findKey(0) 挡下，此前管理端没有任何入口能看到
     * 这条链路的审计，只能查用户控制台侧。
     *
     * 支持按 user_id 与状态码过滤，分页口径与 usageLogs() 一致。
     */
    public function upstreamUsageLogs(ListUpstreamUsageLogsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $page = $request->pageNumber();
        $pageSize = $request->pageSize();

        $query = ApiKeyUsageLog::query()
            ->where('channel', ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM)
            ->when(isset($data['user_id']), fn ($builder) => $builder->where('user_id', (int) $data['user_id']))
            ->when(isset($data['status_code']), fn ($builder) => $builder->where('status_code', (int) $data['status_code']))
            ->orderByDesc('created_at');

        $paginator = $query->paginate($pageSize, ['*'], 'page', $page);

        return $this->paginate($paginator, AdminOpenApiUsageLogResource::class);
    }

    private function findKey(int $id): ApiKey
    {
        $key = ApiKey::query()->find($id);

        if (! $key instanceof ApiKey) {
            throw new BusinessException('API 密钥不存在', 40400, 404);
        }

        return $key;
    }
}
