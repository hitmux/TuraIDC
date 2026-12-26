<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Install\InstallException;
use App\Services\Install\InstallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Web 安装向导：GET /install。
 *
 * 已安装（安装锁或管理员已存在）后所有入口直接 404，防止向导被重放。
 * 安装期间不依赖 session/cookie，接口统一豁免 CSRF（见 bootstrap/app.php）。
 *
 * 部署级访问控制：必须携带与 env INSTALL_TOKEN 匹配的令牌（请求头
 * X-Install-Token 或 URL 参数 token）；未配置令牌或令牌不匹配一律 404，
 * 避免外部请求者抢先安装创建管理员。令牌不进入安装表单、不写入 .env。
 */
class InstallController extends Controller
{
    public function __construct(
        private readonly InstallService $installer,
    ) {}

    public function index(Request $request)
    {
        $this->assertInstallAccess(allowQueryToken: true);

        abort_if($this->installer->isInstalled(), 404);

        return response()
            ->view('install.index', [
                // 仅首访 GET 允许 URL ?token= 引导，页面脚本随即剥离地址栏 token，后续接口仅接受 X-Install-Token 头。
                'install_token' => (string) $request->header('X-Install-Token', (string) $request->query('token', '')),
            ])
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, private')
            ->header('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'")
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'DENY');
    }

    public function requirements(Request $request): JsonResponse
    {
        $this->assertInstallAccess(allowQueryToken: false);

        abort_if($this->installer->isInstalled(), 404);

        return response()->json([
            'code' => 0,
            'data' => [
                'items' => $this->installer->requirements(),
                'passed' => $this->installer->requirementsPassed(),
            ],
        ]);
    }

    public function test(Request $request): JsonResponse
    {
        $this->assertInstallAccess(allowQueryToken: false);

        abort_if($this->installer->isInstalled(), 404);

        $database = $this->installer->testDatabase([
            'host' => (string) $request->input('db_host', ''),
            'port' => (int) $request->input('db_port', 3306),
            'database' => (string) $request->input('db_database', ''),
            'username' => (string) $request->input('db_username', ''),
            'password' => (string) $request->input('db_password', ''),
        ]);

        $redis = $this->installer->testRedis([
            'host' => (string) $request->input('redis_host', ''),
            'port' => (int) $request->input('redis_port', 6379),
            'password' => (string) $request->input('redis_password', ''),
        ]);

        // 失败时对外只返回固定文案，避免未认证探测端口的开放/拒绝差异；
        // 详细异常由 InstallService 内部以 debug 级别记录。
        return response()->json([
            'code' => 0,
            'data' => [
                'database' => $database['ok']
                    ? $database
                    : ['ok' => false, 'message' => '数据库连接失败，请检查配置', 'database_exists' => false, 'database_empty' => false],
                'redis' => $redis['ok']
                    ? $redis
                    : ['ok' => false, 'message' => 'Redis 连接失败，请检查配置'],
            ],
        ]);
    }

    public function run(Request $request): JsonResponse
    {
        $this->assertInstallAccess(allowQueryToken: false);

        abort_if($this->installer->isInstalled(), 404);

        try {
            $payload = $this->installer->validatePayload($request->all());
        } catch (InstallException $exception) {
            return $this->installError($exception->getMessage());
        }

        // 安装包含 schema 导入与迁移，放宽执行时限（FPM 层超时需运维侧放宽）。
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $logs = [];
        try {
            $result = $this->installer->install($payload, static function (string $message) use (&$logs): void {
                $logs[] = $message;
            });
        } catch (InstallException $exception) {
            return $this->installError($exception->getMessage(), $logs);
        } catch (Throwable $exception) {
            report($exception);

            return $this->installError('安装过程中出现未预期错误，请查看服务端日志后重试', $logs);
        }

        return response()->json([
            'code' => 0,
            'data' => [
                'logs' => $logs,
                'admin_username' => $result['admin_username'],
                'admin_email' => $result['admin_email'],
                'admin_url' => $payload['admin_url'],
            ],
        ]);
    }

    /**
     * @param  list<string>  $logs
     */
    private function installError(string $message, array $logs = []): JsonResponse
    {
        // 安装期依赖（DB/Redis/.env）未就绪，ApiResponseBuilder 可能不可用，故手写统一结构。
        return response()->json([
            'code' => 50000,
            'message' => $message,
            'data' => ['logs' => $logs],
        ], 422);
    }

    /**
     * 部署级访问控制：校验安装令牌。
     * 仅首访 GET /install 允许 URL ?token= 引导；后续 JSON 接口强制使用 X-Install-Token 请求头。
     * 未配置 INSTALL_TOKEN 或令牌不匹配一律 404，避免暴露安装入口存在性。
     */
    private function assertInstallAccess(bool $allowQueryToken = false): void
    {
        $expectedToken = trim((string) config('install.token'));
        $headerToken = trim((string) request()->header('X-Install-Token', ''));
        $providedToken = $headerToken !== ''
            ? $headerToken
            : ($allowQueryToken ? trim((string) request()->query('token', '')) : '');

        if ($expectedToken === '' || ! hash_equals($expectedToken, $providedToken)) {
            abort(404);
        }
    }
}
