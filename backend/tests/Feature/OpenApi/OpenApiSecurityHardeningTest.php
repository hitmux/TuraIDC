<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Exceptions\BusinessException;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureAdminAuthenticated;
use App\Http\Middleware\EnsureClientAuthenticated;
use App\Models\AdminUser;
use App\Models\ApiKeyUsageLog;
use App\Models\Role;
use App\Models\SecurityEmailBlock;
use App\Models\Setting;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceSnapshotService;
use App\Services\OpenApi\ApiKeyService;
use App\Services\OpenApi\Documentation\OpenApiRouteScanner;
use App\Services\OpenApi\OpenAutomationAccess;
use App\Services\OpenApi\OpenWebhookTransport;
use App\Services\Security\EmailPolicyService;
use App\Support\AdminPermissions;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class OpenApiSecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '120', 'write_rate_limit' => '120']);
    }

    public function test_webhook_transport_rejects_trailing_dot_ignores_zjmf_allowlist_forbids_proxy_and_empty_secret(): void
    {
        config()->set('services.zjmf_upstream.downstream_allowed_hosts', 'private.example,*.example');

        $transport = new HardeningWebhookTransport;

        // 1. 显式拒绝带尾点的 FQDN，防止 CURLOPT_URL 与 CURLOPT_RESOLVE 失配。
        try {
            $transport->validateEndpoint('https://receiver.example./hook');
            $this->fail('带尾点域名应被拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 基类直调（走 OutboundEndpointPolicy::validate）同样拒绝尾点，且放行测试环境 .test 公网解析。
        $baseTransport = new OpenWebhookTransport;
        $baseTransport->validateEndpoint('https://hook.test/callback');
        try {
            $baseTransport->validateEndpoint('https://hook.test./callback');
            $this->fail('基类路径也应拒绝带尾点域名');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 2. 不继承 services.zjmf_upstream.downstream_allowed_hosts：即使命白名单，解析到私网仍必须拒绝。
        try {
            $transport->validateEndpoint('https://private.example/hook');
            $this->fail('Webhook 不得继承 ZJMF 下游内网白名单');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        // 3. 空密钥或空白密钥拒绝签发与出站。
        foreach (['', '   '] as $emptySecret) {
            try {
                $transport->send('https://receiver.example/hook', '{"ok":true}', 'evt-empty', $emptySecret, false);
                $this->fail('空签名密钥应被拒绝');
            } catch (BusinessException $exception) {
                $this->assertSame(50000, $exception->getErrorCode());
                $this->assertSame(500, $exception->getCode());
                $this->assertSame('Webhook 签名密钥无效', $exception->getMessage());
            }
        }
        $this->assertSame([], $transport->capturedOptions);

        // 4. 合法发送必须显式设置 CURLOPT_PROXY => '' 并固定 CURLOPT_RESOLVE。
        [$status, $sent, $outcome] = $transport->send(
            'https://receiver.example/hook',
            '{"ok":true}',
            'evt-ok',
            'valid-webhook-secret',
            false,
        );
        $this->assertSame(204, $status);
        $this->assertTrue($sent);
        $this->assertSame(OpenWebhookTransport::OUTCOME_DELIVERED, $outcome);
        $this->assertCount(1, $transport->capturedOptions);
        $this->assertSame('', $transport->capturedOptions[0][CURLOPT_PROXY] ?? null);
        $this->assertSame(['receiver.example:443:1.1.1.1'], $transport->capturedOptions[0][CURLOPT_RESOLVE] ?? null);
    }

    public function test_impersonated_session_cannot_mutate_console_webhooks_and_keeps_access_token_context(): void
    {
        /** @var Kernel $kernel */
        $kernel = $this->app->make(HttpKernel::class);
        $priority = $kernel->getMiddlewarePriority();
        $adminIdx = array_search(EnsureAdminAuthenticated::class, $priority, true);
        $clientIdx = array_search(EnsureClientAuthenticated::class, $priority, true);
        $apiKeyIdx = array_search(AuthenticateApiKey::class, $priority, true);
        $this->assertIsInt($adminIdx);
        $this->assertIsInt($clientIdx);
        $this->assertIsInt($apiKeyIdx);
        $this->assertLessThan($apiKeyIdx, $adminIdx);
        $this->assertLessThan($apiKeyIdx, $clientIdx);

        $this->app->instance(OpenWebhookTransport::class, new HardeningWebhookTransport);
        $user = $this->createApprovedUser();
        [$key] = app(ApiKeyService::class)->createForUser($user, '代登录验证密钥', [
            'webhooks' => 'read',
            'webhook_manage' => 'write',
        ]);

        // 签发真实管理员代登录 Sanctum Token，走完整 HTTP 中间件栈验证写拦截。
        $impersonationToken = $user->createToken('admin-login-as:1', ['client:impersonated']);
        $base = "/api/v2/client/developer/keys/{$key->id}";

        $this->withToken($impersonationToken->plainTextToken)
            ->postJson($base.'/webhooks/create', [
                'events' => ['invoice.paid'],
                'endpoint' => 'https://receiver.example/impersonated',
                'confirm' => true,
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 40300)
            ->assertJsonPath('message', '代登录会话禁止执行此操作');
        $this->assertSame(0, DB::table('open_api_webhooks')->where('api_key_id', (int) $key->id)->count());

        // 代登录只读接口仍可访问。
        $this->withToken($impersonationToken->plainTextToken)
            ->getJson($base.'/webhooks')
            ->assertOk();

        // 直接校验 AuthenticateApiKey 的 console 分支不会丢弃原 $loginUser 上的 currentAccessToken()。
        $userWithToken = $user->fresh()->withAccessToken($impersonationToken->accessToken);
        $request = Request::create($base.'/webhooks', 'GET');
        $route = new LaravelRoute('GET', 'api/v2/client/developer/keys/{consoleKey}/webhooks', static fn () => null);
        $route->bind($request);
        $route->setParameter('consoleKey', (string) $key->id);
        $request->setRouteResolver(static fn (): LaravelRoute => $route);
        $request->setUserResolver(static fn (): User => $userWithToken);

        $seenTokenId = null;
        $middleware = app(AuthenticateApiKey::class);
        $middleware->handle($request, static function (Request $nextRequest) use (&$seenTokenId): Response {
            $token = $nextRequest->user()?->currentAccessToken();
            $seenTokenId = is_object($token) && property_exists($token, 'id') ? $token->id : ($token?->getKey());

            return response()->json(['code' => 0]);
        }, 'webhooks', 'read', 'console');

        $this->assertSame($impersonationToken->accessToken->getKey(), $seenTokenId);
    }

    public function test_active_owned_key_and_automation_access_enforce_approval_version_and_email_ban(): void
    {
        $user = $this->createApprovedUser();
        $keys = app(ApiKeyService::class);
        $access = app(OpenAutomationAccess::class);
        [$key] = $keys->createForUser($user, '审批版本守卫密钥', [
            'webhooks' => 'read',
            'webhook_manage' => 'write',
        ]);
        $row = (object) ['user_id' => (int) $user->id, 'api_key_id' => (int) $key->id];

        // 正常已审批且版本匹配：两者均放行，且 activeOwnedKey 预挂载 user 关系。
        $owned = $keys->activeOwnedKey((int) $user->id, (int) $key->id);
        $this->assertTrue($owned->relationLoaded('user'));
        $this->assertSame((int) $user->id, (int) $owned->getRelation('user')->id);
        $this->assertNotNull($access->current($row, 'webhook_manage', 'write'));

        // 1. 审批状态撤销：activeOwnedKey、控制台代理与 OpenAutomationAccess 均拒绝。
        $user->forceFill(['api_access_status' => 'revoked'])->save();
        try {
            $keys->activeOwnedKey((int) $user->id, (int) $key->id);
            $this->fail('未批准状态应被 activeOwnedKey 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }
        $this->assertNull($access->current($row, 'webhook_manage', 'write'));
        Sanctum::actingAs($user->fresh());
        $this->getJson("/api/v2/client/developer/keys/{$key->id}/webhooks")->assertForbidden();

        // 2. api_access_version 失配（重新审批后旧版本密钥）：均拒绝。
        $user->forceFill(['api_access_status' => 'approved', 'api_access_version' => 2])->save();
        try {
            $keys->activeOwnedKey((int) $user->id, (int) $key->id);
            $this->fail('api_access_version 失配应被 activeOwnedKey 拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
            $this->assertSame('API 密钥已撤销，请重新生成', $exception->getMessage());
        }
        $this->assertNull($access->current($row, 'webhook_manage', 'write'));
        Sanctum::actingAs($user->fresh());
        $this->getJson("/api/v2/client/developer/keys/{$key->id}/webhooks")->assertForbidden();

        // 3. 邮箱永久封禁：OpenAutomationAccess::current() 返回 null。
        $user->forceFill(['api_access_version' => 1])->save();
        $this->assertNotNull($access->current($row, 'webhook_manage', 'write'));

        $bannedEmail = strtolower((string) $user->email);
        SecurityEmailBlock::query()->create([
            'match_type' => SecurityEmailBlock::TYPE_EXACT,
            'pattern' => $bannedEmail,
            'pattern_hash' => SecurityEmailBlock::buildHash(SecurityEmailBlock::TYPE_EXACT, $bannedEmail),
            'reason' => '安全测试封禁邮箱',
            'source' => SecurityEmailBlock::SOURCE_MANUAL,
            'status' => 1,
        ]);
        app(EmailPolicyService::class)->invalidateDynamicCache();

        $this->assertNull($access->current($row, 'webhook_manage', 'write'));
    }

    public function test_audit_open_api_caps_429_database_writes_per_ip_per_minute_without_altering_response(): void
    {
        Setting::setValues('open_api', ['enabled' => '1', 'rate_limit' => '1']);
        $ip = '198.51.100.77';

        // 首请求耗尽配额（返回 401）。
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/v2/open/products')
            ->assertStatus(401);

        // 连续触发 25 次 429：每次响应保持 429 + Retry-After + X-Request-Id，但仅落库 20 条样本。
        for ($i = 1; $i <= 25; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->withHeader('X-Request-Id', "cap-429-{$i}")
                ->getJson('/api/v2/open/products')
                ->assertStatus(429)
                ->assertHeader('Retry-After')
                ->assertHeader('X-Request-Id', "cap-429-{$i}")
                ->assertJsonPath('code', 42900);
        }

        $count = ApiKeyUsageLog::query()
            ->where('ip', $ip)
            ->where('status_code', 429)
            ->count();
        $this->assertSame(20, $count);
    }

    public function test_admin_save_open_api_config_accepts_boolean_false_for_debug_enabled(): void
    {
        $admin = $this->createAdminWithPermissions([AdminPermissions::OPEN_API_MANAGE]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v2/admin/open-api/config', ['debug_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.debug_enabled', 1);

        $this->putJson('/api/v2/admin/open-api/config', ['debug_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.debug_enabled', 0);
    }

    public function test_route_scanner_parses_dual_domain_scope(): void
    {
        $operations = app(OpenApiRouteScanner::class)->scan();
        $renew = collect($operations)->first(static fn (array $op): bool => $op['method'] === 'POST' && $op['path'] === '/api/v2/open/services/{service}/renew');
        $this->assertNotNull($renew);
        $this->assertSame('services:write,orders:write', $renew['scope']);
    }

    public function test_snapshot_policy_treats_instance_status_guard_as_retryable(): void
    {
        // 快照策略遇到 ServiceSnapshotService 的「当前实例状态不支持该操作」守卫时，
        // 应释放幂等 key 并返回 400（而非 502 锁死幂等），恢复后同 key 可重试成功。
        $user = $this->createApprovedUser();
        [, $plain] = app(ApiKeyService::class)->createForUser($user, '快照重试密钥', [
            'snapshot_policy_manage' => 'write',
        ]);

        $attempt = 0;
        $mockSnapshots = Mockery::mock(ServiceSnapshotService::class);
        $mockSnapshots->shouldReceive('changeSnapshotPolicyForUser')
            ->twice()
            ->andReturnUsing(static function () use (&$attempt): array {
                $attempt++;
                if ($attempt === 1) {
                    throw new BusinessException('当前实例状态不支持该操作', 42200);
                }

                return ['message' => '快照策略操作成功'];
            });
        $this->app->instance(ServiceSnapshotService::class, $mockSnapshots);

        $payload = [
            'confirm' => true,
            'confirm_service_id' => 123,
            'idempotency_key' => str_repeat('z', 32),
            'name' => '每日快照',
            'weekdays' => [1],
            'hours' => [2],
            'keep_days' => 7,
            'overwrite' => false,
        ];

        $this->withToken($plain)
            ->postJson('/api/v2/open/services/123/snapshot-policies/create', $payload)
            ->assertStatus(400)
            ->assertJsonPath('message', '当前实例或上游暂不支持自动快照策略');

        $this->withToken($plain)
            ->postJson('/api/v2/open/services/123/snapshot-policies/create', $payload)
            ->assertOk()
            ->assertJsonPath('data.action', 'create');
    }

    private function createApprovedUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->forceCreate([
            'api_access_status' => 'approved',
            'api_access_version' => 1,
            'email' => "open-hardening-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Hardening User',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdminWithPermissions(array $permissions): AdminUser
    {
        $suffix = Str::lower(Str::random(6));
        $role = Role::query()->create([
            'name' => 'open_api_hardening_'.$suffix,
            'display_name' => 'OpenAPI Hardening Admin',
            'permissions' => $permissions,
            'status' => 1,
        ]);

        return AdminUser::query()->create([
            'username' => 'oa_admin_'.$suffix,
            'nickname' => 'OpenAPI Admin',
            'password' => Hash::make(Str::random(24)),
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}

final class HardeningWebhookTransport extends OpenWebhookTransport
{
    /** @var list<array<int, mixed>> */
    public array $capturedOptions = [];

    protected function resolveCallbackAddresses(string $host): array
    {
        if ($host === 'private.example') {
            return ['1.1.1.1', '127.0.0.1'];
        }

        return ['1.1.1.1'];
    }

    protected function post(string $url, string $body, array $headers, array $options): array
    {
        $this->capturedOptions[] = $options;

        return [204, ''];
    }
}
