<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\OpenApi\ListOpenApiKeysRequest;
use App\Http\Requests\Admin\V2\OpenApi\ListUpstreamUsageLogsRequest;
use App\Http\Requests\Admin\V2\OpenApi\SaveOpenApiConfigRequest;
use App\Http\Requests\Admin\V2\OpenApi\UpdateOpenApiKeyStatusRequest;
use App\Http\Requests\OpenApi\UsageReportRequest;
use App\Http\Resources\Admin\V2\AdminOpenApiKeyResource;
use App\Http\Resources\Admin\V2\AdminOpenApiUsageLogResource;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Setting;
use App\Services\OpenApi\ApiKeyUsageLogService;
use App\Services\OpenApi\ApiMonitor;
use App\Services\OpenApi\OpenApiConfig;
use App\Support\SqlLike;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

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
        if ($request->has('debug_enabled')) {
            $debugData = $request->validate([
                'debug_enabled' => ['in:0,1,true,false'],
            ]);
            $data['debug_enabled'] = $debugData['debug_enabled'];
        }

        $values = [];
        foreach (['enabled', 'debug_enabled', 'require_phone', 'require_verified'] as $booleanKey) {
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

    /**
     * 全站开放接口调用监控（只读，权限挂在 OPEN_API_VIEW，限流由路由声明）。
     */
    public function monitor(Request $request, ApiMonitor $monitor): JsonResponse
    {
        $filters = $request->validate([
            'days' => ['sometimes', 'integer', 'in:1,7,30'],
            'key_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'integer', 'between:400,599'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return $this->success($monitor->forAdmin($filters))
            ->header('Cache-Control', 'private, no-store');
    }

    public function usageLogs(UsageReportRequest $request, int $id, ApiKeyUsageLogService $logs): JsonResponse|Response
    {
        $key = $this->findKey($id);
        $filters = $request->validated();
        if (! empty($filters['export'])) {
            return $this->usageCsvResponse($logs->exportCsv($key, $filters), (int) $key->id);
        }

        return $this->success($logs->report($key, $filters))
            ->header('Cache-Control', 'private, no-store');
    }

    private function usageCsvResponse(string $csv, int $keyId): Response
    {
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="api-key-'.$keyId.'-usage-logs-'.Carbon::now()->format('YmdHis').'.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
