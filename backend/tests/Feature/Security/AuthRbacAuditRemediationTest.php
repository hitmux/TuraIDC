<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Http\Middleware\BrowserAwareStatefulRequests;
use App\Http\Middleware\BrowserSessionTransport;
use App\Models\AdminUser;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\Admin\Rbac\AdminRoleService;
use App\Services\Admin\Rbac\AdminStaffService;
use App\Services\Auth\AuthService;
use App\Services\Auth\BrowserSessionService;
use App\Services\Auth\GeeTestService;
use App\Services\Auth\VerificationService;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Services\Integrations\Plugins\IntegrationDriverBindingResolver;
use App\Services\OpenApi\ApiKeyService;
use App\Services\Provisioning\ProvisionService;
use App\Services\System\NotificationService;
use App\Services\System\SmsService;
use App\Services\Verification\Contracts\ProvidesVerificationFeeConfig;
use App\Services\Verification\Contracts\VerificationDriver;
use App\Services\Verification\Data\VerificationFeeConfig;
use App\Services\Verification\Data\VerificationInitializeRequest;
use App\Services\Verification\Data\VerificationInitializeResult;
use App\Services\Verification\Data\VerificationScanUrlResult;
use App\Services\Verification\Data\VerificationStatusResult;
use App\Services\Verification\VerificationDriverManager;
use App\Services\ZjmfUpstream\DcimService;
use App\Services\ZjmfUpstream\PushService;
use App\Services\ZjmfUpstream\UpstreamProvisionService;
use App\Services\ZjmfUpstream\ZjmfSyncSignature;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * Auth / BrowserSession / RBAC / ZJMF Upstream / Open API / Verification 安全与缺陷修复回归测试。
 */
class AuthRbacAuditRemediationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://api.example.test',
            'app.frontend_url' => 'https://www.example.test',
            'app.client_console_url' => 'https://console.example.test',
            'app.admin_url' => 'https://admin.example.test',
            'sanctum.expiration' => 1440,
        ]);
    }

    public function test_bug_h1_stale_cookie_is_cleared_on_show_and_401_and_does_not_block_login_or_code_entry(): void
    {
        $this->mock(GeeTestService::class)->shouldReceive('isEnabled')->andReturnFalse();
        $this->mock(SmsService::class)->shouldReceive('sendVerifyCode')->andReturnNull();

        $user = $this->createClientUser();
        $sessions = app(BrowserSessionService::class);
        $expiredPat = $user->createToken('expired-client', ['*'], now()->subMinute());
        $staleCookie = $sessions->cookie(Request::create('https://api.example.test'), 'client', $expiredPat->plainTextToken);
        $staleCookies = [$staleCookie->getName() => $staleCookie->getValue()];

        // 1. show() 检测到携带的过期 Cookie 无效时主动下发过期 Set-Cookie 清理
        $showResp = $this->browserCall('GET', 'client', '/auth/browser-session', $staleCookies)
            ->assertOk()
            ->assertJsonPath('data.authenticated', false);
        $this->assertLessThan(time(), $this->findSessionCookie($showResp, 'client')->getExpiresTime());

        // 2. 匿名登录入口带残留过期 Cookie 且无 CSRF 头时，绝不得被 419 拦截，且登录成功签发新 Cookie
        $loginResp = $this->browserCall('POST', 'client', '/login', $staleCookies, [], [
            'account' => $user->email,
            'password' => 'Temp@123456',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.browser_session.authenticated', true);
        $this->assertGreaterThan(time(), $this->findSessionCookie($loginResp, 'client')->getExpiresTime());

        // 3. 受保护接口带失效 Cookie 返回 401 时同步过期清除 Cookie
        $infoResp = $this->browserCall('GET', 'client', '/auth/info', $staleCookies)
            ->assertStatus(401);
        $this->assertLessThan(time(), $this->findSessionCookie($infoResp, 'client')->getExpiresTime());

        // 4. 发码入口带残留坏 Cookie 且无 CSRF 时降级为匿名请求而非 419
        $this->browserCall('POST', 'client', '/auth/phone-code', $staleCookies, [], [
            'phone' => $user->phone,
            'purpose' => 'login',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 5. 管理员匿名登录入口同样不受残留过期管理员 Cookie 的 419 阻塞
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $expiredAdminPat = $admin->createToken('expired-admin', ['*'], now()->subMinute());
        $staleAdminCookie = $sessions->cookie(Request::create('https://api.example.test'), 'admin', $expiredAdminPat->plainTextToken);
        $this->browserCall('POST', 'admin', '/login', [$staleAdminCookie->getName() => $staleAdminCookie->getValue()], [], [
            'username' => $admin->username,
            'password' => 'Temp@123456',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.browser_session.authenticated', true);

        // 6. BrowserSessionService::cookie() 按更短的 PAT expires_at 封顶（如 2 小时 admin-login-as）
        $shortExpiry = now()->addHours(2)->startOfSecond();
        $shortPat = $user->createToken('admin-login-as', ['*'], $shortExpiry);
        $cappedCookie = $sessions->cookie(Request::create('https://api.example.test'), 'client', $shortPat->plainTextToken);
        $this->assertSame($shortExpiry->getTimestamp(), $cappedCookie->getExpiresTime());
    }

    public function test_bug_h2_bound_phone_and_email_code_resolve_sanctum_user_and_reject_mismatched_target(): void
    {
        $this->mock(GeeTestService::class)->shouldReceive('isEnabled')->andReturnFalse();
        $this->mock(SmsService::class)->shouldReceive('sendVerifyCode')->once()->andReturnNull();
        $this->mock(NotificationService::class)->shouldReceive('sendEmailCode')->once()->andReturnNull();

        $user = $this->createClientUser();
        $token = $user->createToken('client-token')->plainTextToken;

        // 绑定手机验证：公共路由必须从 sanctum guard 解析已登录用户
        $this->withToken($token)->postJson('/api/v2/client/auth/phone-code', [
            'phone' => $user->phone,
            'purpose' => 'verify_bound_phone',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 目标手机号与当前绑定不一致必须拒绝
        $this->withToken($token)->postJson('/api/v2/client/auth/phone-code', [
            'phone' => '13900009999',
            'purpose' => 'verify_bound_phone',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 绑定邮箱验证：公共路由必须从 sanctum guard 解析已登录用户
        $this->withToken($token)->postJson('/api/v2/client/auth/email-code', [
            'email' => $user->email,
            'purpose' => 'verify_bound_email',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 禁用账号的 PAT 不得通过 verify_bound_phone
        $disabledUser = $this->createClientUser(['status' => 0]);
        $disabledToken = $disabledUser->createToken('disabled-token')->plainTextToken;
        $this->withToken($disabledToken)->postJson('/api/v2/client/auth/phone-code', [
            'phone' => $disabledUser->phone,
            'purpose' => 'verify_bound_phone',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_low_update_alipay_account_guards_non_bcrypt_legacy_password_hash(): void
    {
        $user = $this->createClientUser();
        DB::table('users')->where('id', (int) $user->id)->update(['password' => '###'.md5('legacy-secret')]);
        $user->refresh();

        Sanctum::actingAs($user);

        $this->putJson('/api/v2/client/auth/alipay-account', [
            'real_name' => '张三',
            'account' => $user->phone,
            'password' => 'legacy-secret',
            'code' => '123456',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonPath('message', '登录密码错误');
    }

    public function test_sec_h1_staff_service_enforces_permission_subset_and_revokes_tokens_on_update(): void
    {
        $staffService = app(AdminStaffService::class);
        $operator = $this->createAdmin([AdminPermissions::STAFF_MANAGE, AdminPermissions::TICKET_LIST]);
        $superAdmin = $this->createAdmin([AdminPermissions::ALL]);
        $higherRole = $this->createRole([AdminPermissions::FINANCE_WITHDRAW]);
        $higherStaff = $this->createAdmin([AdminPermissions::FINANCE_WITHDRAW]);
        $managedRole = $this->createRole([AdminPermissions::TICKET_LIST]);
        $otherManagedRole = $this->createRole([]);
        $managedStaff = $this->createStaff($managedRole);

        // 1. 禁止创建包含未持有权限角色的员工
        try {
            $staffService->create([
                'username' => 'esc-'.bin2hex(random_bytes(4)),
                'password' => 'Temp@123456',
                'role_id' => (int) $higherRole->id,
                'status' => 1,
            ], $operator);
            $this->fail('非超管不应能够指派包含未持有权限的角色');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        // 2. 禁止修改或停用超管或权限超出自身的员工
        foreach ([$superAdmin, $higherStaff] as $target) {
            try {
                $staffService->update($target, [
                    'nickname' => 'Hijacked',
                    'role_id' => (int) $managedRole->id,
                    'status' => 0,
                ], $operator);
                $this->fail('非超管不应能够修改权限超出自身的员工');
            } catch (BusinessException $exception) {
                $this->assertSame(40300, $exception->getErrorCode());
            }

            try {
                $staffService->toggleStatus($target, $operator);
                $this->fail('非超管不应能够停用权限超出自身的员工');
            } catch (BusinessException $exception) {
                $this->assertSame(40300, $exception->getErrorCode());
            }
        }

        // 3. 修改角色时吊销既有令牌
        $tokenBeforeRoleChange = $managedStaff->createToken('admin-token')->plainTextToken;
        $staffService->update($managedStaff, [
            'nickname' => 'Role Changed',
            'role_id' => (int) $otherManagedRole->id,
            'status' => 1,
        ], $operator);
        $this->assertNull(PersonalAccessToken::findToken($tokenBeforeRoleChange));

        // 4. 通过 update() 停用账号时吊销既有令牌
        $managedStaff->refresh();
        $tokenBeforeDisable = $managedStaff->createToken('admin-token')->plainTextToken;
        $staffService->update($managedStaff, [
            'nickname' => 'Disabled Via Update',
            'role_id' => (int) $otherManagedRole->id,
            'status' => 0,
        ], $operator);
        $this->assertNull(PersonalAccessToken::findToken($tokenBeforeDisable));
    }

    public function test_sec_m3_role_service_blocks_non_superadmin_updating_or_deleting_higher_role(): void
    {
        $roleService = app(AdminRoleService::class);
        $operator = $this->createAdmin([AdminPermissions::ROLE_MANAGE, AdminPermissions::USER_LIST]);
        $higherRole = $this->createRole([AdminPermissions::USER_LIST, AdminPermissions::FINANCE_WITHDRAW]);

        try {
            $roleService->update($higherRole, [
                'name' => $higherRole->name,
                'label' => 'Downgraded',
                'permissions' => [AdminPermissions::USER_LIST],
            ], $operator);
            $this->fail('非超管不应能够修改包含自身未持有权限的角色');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        try {
            $roleService->delete($higherRole, $operator);
            $this->fail('非超管不应能够删除包含自身未持有权限的角色');
        } catch (BusinessException $exception) {
            $this->assertSame(40300, $exception->getErrorCode());
        }

        $this->assertDatabaseHas('roles', ['id' => (int) $higherRole->id]);
    }

    public function test_sec_m2_admin_login_and_password_updates_revoke_tokens_cleanly(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $superAdmin = $this->createAdmin([AdminPermissions::ALL]);

        $login = app(AuthService::class)->adminLogin($admin->username, 'Temp@123456', '127.0.0.1');
        $firstToken = (string) ($login['token'] ?? '');
        $this->assertNotNull(PersonalAccessToken::findToken($firstToken));

        // 改密（保留当前会话令牌，吊销其他会话令牌）
        $secondLogin = app(AuthService::class)->adminLogin($admin->username, 'Temp@123456', '127.0.0.1');
        $secondToken = (string) ($secondLogin['token'] ?? '');
        $secondPat = PersonalAccessToken::findToken($secondToken);
        $this->assertNotNull($secondPat);
        $admin->withAccessToken($secondPat);

        app(AdminStaffService::class)->updateOwnPassword($admin, 'Temp@123456', 'NewPass@123456', '127.0.0.1');
        $this->assertNull(PersonalAccessToken::findToken($firstToken));
        $this->assertNotNull(PersonalAccessToken::findToken($secondToken));

        // 超管重置密码吊销全部令牌，旧密码无法再登录
        app(AdminStaffService::class)->resetPassword($admin->fresh(), 'ResetPass@123', $superAdmin, '127.0.0.1');
        $this->assertNull(PersonalAccessToken::findToken($secondToken));

        try {
            app(AuthService::class)->adminLogin($admin->username, 'NewPass@123456', '127.0.0.1');
            $this->fail('重置密码后旧密码不得再登录');
        } catch (BusinessException $exception) {
            $this->assertSame(40100, $exception->getErrorCode());
        }
    }

    public function test_sec_h5_and_h3_upstream_provision_create_allowlist_and_suspension_provenance(): void
    {
        $user = $this->createClientUser();
        $product = Product::query()->create([
            'name' => 'Audit Provision Product',
            'product_type' => 'server',
            'pricing' => ['monthly' => '20.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        // 1. 未支付账单与未支付订单必须被 create 白名单拒绝，且绝不调用 ProvisionService
        $order = Order::query()->create([
            'order_no' => 'ORD'.strtoupper(bin2hex(random_bytes(5))),
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => OrderStatus::PENDING,
        ]);
        $invoice = Invoice::query()->create([
            'invoice_no' => 'INV'.strtoupper(bin2hex(random_bytes(5))),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'product_id' => (int) $product->id,
            'type' => 'normal',
            'amount' => '20.00',
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
            'billing_cycle' => 'monthly',
            'due_date' => now()->addDay(),
        ]);
        $pendingService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'name' => 'Pending Unpaid Service',
            'domain' => 'unpaid-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::PENDING,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
        ]);

        $neverCalledProvision = $this->createMock(ProvisionService::class);
        $neverCalledProvision->expects($this->never())->method('processPaidInvoice');
        $neverCalledProvision->expects($this->never())->method('processPaidOrder');
        $provisionApi = new UpstreamProvisionService($neverCalledProvision, $this->createMock(ServicePowerService::class));

        $this->assertSame(400, $provisionApi->execute($user, ['id' => (int) $pendingService->id, 'func' => 'create'])['status']);

        // 逾期账单同样拒绝
        $invoice->forceFill(['status' => InvoiceStatus::OVERDUE])->save();
        $this->assertSame(400, $provisionApi->execute($user, ['id' => (int) $pendingService->id, 'func' => 'create'])['status']);

        // 账单已付但订单未付仍拒绝
        $invoice->forceFill(['status' => InvoiceStatus::PAID])->save();
        $this->assertSame(400, $provisionApi->execute($user, ['id' => (int) $pendingService->id, 'func' => 'create'])['status']);

        // 账单与订单均已支付才放行开通
        $order->forceFill(['status' => OrderStatus::PAID])->save();
        $calledProvision = $this->createMock(ProvisionService::class);
        $calledProvision->expects($this->once())->method('processPaidInvoice');
        $paidApi = new UpstreamProvisionService($calledProvision, $this->createMock(ServicePowerService::class));
        $this->assertSame(200, $paidApi->execute($user, ['id' => (int) $pendingService->id, 'func' => 'create'])['status']);

        // 2. SEC-H3：上游 suspend 写入 downstream 来源且允许 unsuspend；admin 或未知来源一律拒绝
        $activeService = Service::query()->create([
            'user_id' => (int) $user->id,
            'product_id' => (int) $product->id,
            'name' => 'Active Service',
            'domain' => 'active-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '20.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => [],
            'expires_at' => now()->addMonth(),
        ]);

        $this->assertSame(200, $provisionApi->execute($user, ['id' => (int) $activeService->id, 'func' => 'suspend', 'reason' => '下游欠费'])['status']);
        $this->assertSame('downstream', $activeService->fresh()->provision_data['suspended_origin'] ?? null);

        $this->assertSame(200, $provisionApi->execute($user, ['id' => (int) $activeService->id, 'func' => 'unsuspend'])['status']);
        $this->assertSame(ServiceStatus::ACTIVE, (int) $activeService->fresh()->status);
        $this->assertArrayNotHasKey('suspended_origin', $activeService->fresh()->provision_data);

        // 管理员暂停或无来源标记时拒绝下游 unsuspend
        $activeService->forceFill([
            'status' => ServiceStatus::SUSPENDED,
            'suspended_reason' => '违规风控停机',
            'provision_data' => ['suspended_origin' => 'admin'],
        ])->save();
        $this->assertSame(400, $provisionApi->execute($user, ['id' => (int) $activeService->id, 'func' => 'unsuspend'])['status']);
        $this->assertSame(ServiceStatus::SUSPENDED, (int) $activeService->fresh()->status);

        $activeService->forceFill(['provision_data' => []])->save();
        $this->assertSame(400, $provisionApi->execute($user, ['id' => (int) $activeService->id, 'func' => 'unsuspend'])['status']);
    }

    public function test_sec_m1_verification_checks_balance_before_external_call_and_refunds_on_failure_with_throttled_routes(): void
    {
        // 1. 路由限流校验
        $initRoute = Route::getRoutes()->match(Request::create('/api/v2/client/verification/init', 'POST'));
        $restartRoute = Route::getRoutes()->match(Request::create('/api/v2/client/verification/restart', 'POST'));
        $this->assertContains('throttle:5,1,client-verification-init', $initRoute->gatherMiddleware());
        $this->assertContains('throttle:5,1,client-verification-restart', $restartRoute->gatherMiddleware());

        // 2. 余额不足时必须在调用外部付费驱动之前被拦截（driver.initialize 调用次数为 0）
        $zeroUser = $this->createClientUser();
        $zeroUser->forceFill(['balance' => '0.00'])->save();
        $calls = 0;
        $service = $this->makeVerificationService(freeAttempts: 0, retryFee: 5.0, providerStatus: 200, callCounter: $calls);

        try {
            $service->initVerification($zeroUser, '张三', '320505199001010012');
            $this->fail('零余额时必须拒绝发起实名认证');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('余额不足', $exception->getMessage());
        }
        $this->assertSame(0, $calls, '余额不足时不得调用外部付费实名接口');

        // 3. 外部通道失败时自动原额退回预扣费用
        $fundedUser = $this->createClientUser();
        $fundedUser->forceFill(['balance' => '10.00'])->save();
        $failCalls = 0;
        $failingService = $this->makeVerificationService(freeAttempts: 0, retryFee: 5.0, providerStatus: 400, callCounter: $failCalls);

        try {
            $failingService->initVerification($fundedUser, '张三', '320505199001010012');
            $this->fail('外部实名初始化失败应抛出异常');
        } catch (BusinessException) {
            // expected
        }
        $this->assertSame(1, $failCalls);
        $this->assertSame('10.00', (string) $fundedUser->fresh()->balance, '外部通道失败后应退回已预扣的实名认证费用');

        $transactions = DB::table('account_transactions')
            ->where('user_id', $fundedUser->id)
            ->where('source_type', 'verification')
            ->where('source_id', $fundedUser->id)
            ->orderBy('id')
            ->get(['origin_type', 'origin_id', 'trace_id']);

        $this->assertSame(['verification', 'verification_refund'], $transactions->pluck('origin_type')->all());
        $this->assertSame([$fundedUser->id, $fundedUser->id], $transactions->pluck('origin_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotEmpty($transactions[0]->trace_id);
        $this->assertSame($transactions[0]->trace_id, $transactions[1]->trace_id);
    }

    public function test_sec_m15_push_ticket_reply_sync_scopes_to_user_and_rejects_legacy_md5(): void
    {
        $owner = $this->createClientUser();
        $other = $this->createClientUser();

        $ownerToken = 'owner-secret-token-'.bin2hex(random_bytes(8));
        $otherToken = 'other-secret-token-'.bin2hex(random_bytes(8));

        ZjmfUpstreamBinding::query()->create([
            'user_id' => (int) $owner->id,
            'service_id' => 990001,
            'downstream_url' => 'https://owner-down.example.test',
            'downstream_token' => $ownerToken,
            'downstream_id' => 101,
        ]);
        ZjmfUpstreamBinding::query()->create([
            'user_id' => (int) $other->id,
            'service_id' => 990002,
            'downstream_url' => 'https://other-down.example.test',
            'downstream_token' => $otherToken,
            'downstream_id' => 102,
        ]);

        $push = app(PushService::class);

        // 1. 拒绝旧版仅覆盖 id/rand_str 的弱 MD5 签名
        $legacy = array_merge(['id' => 990001, 'content' => 'tampered'], ZjmfSyncSignature::signLegacy(['id' => 990001], $ownerToken));
        $this->assertSame(400, $push->ticketReplySync($owner, $legacy)['status']);

        // 2. 拒绝使用其他租户绑定凭据签名的 v2 请求
        $crossTenantBase = ['id' => 990001, 'content' => 'cross-tenant'];
        $crossTenantSigned = array_merge($crossTenantBase, ZjmfSyncSignature::signV2($crossTenantBase, $otherToken));
        $this->assertSame(400, $push->ticketReplySync($owner, $crossTenantSigned)['status']);

        // 3. 本租户合法 v2 签名放行，且同一 nonce 重放被拒
        $validBase = ['id' => 990001, 'content' => 'legit-reply'];
        $validSigned = array_merge($validBase, ZjmfSyncSignature::signV2($validBase, $ownerToken));
        $this->assertSame(200, $push->ticketReplySync($owner, $validSigned)['status']);
        $this->assertSame(400, $push->ticketReplySync($owner, $validSigned)['status']);
    }

    public function test_bug_m6_upstream_api_enable_validates_policy_fields(): void
    {
        $user = $this->createClientUser(['api_access_status' => 'approved', 'api_access_version' => 1]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v2/client/upstream-api/enable', [
            'expires_at' => 'not-a-valid-date',
            'ip_allowlist' => '1.2.3.4',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200)
            ->assertJsonStructure(['data' => ['errors' => ['expires_at', 'ip_allowlist']]]);
    }

    public function test_sec_m14_client_cannot_reenable_admin_disabled_key_or_bypass_approval_or_global_switch(): void
    {
        Setting::setValues('open_api', ['enabled' => '1']);

        $user = $this->createClientUser(['api_access_status' => 'approved', 'api_access_version' => 1]);
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        [$key] = app(ApiKeyService::class)->createForUser($user, 'SEC-M14 Key', ['products' => 'read']);

        // 管理员停用密钥
        Sanctum::actingAs($admin);
        $this->patchJson('/api/v2/admin/open-api/keys/'.$key->id.'/status', ['status' => 'disabled'])
            ->assertOk()
            ->assertJsonPath('data.key.status', 'disabled')
            ->assertJsonPath('data.key.disabled_by_admin', true);

        // 管理端按 status=disabled 筛选仍可查到被管理员停用的密钥
        $this->getJson('/api/v2/admin/open-api/keys?status=disabled&keyword='.$key->key_prefix)
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        // 客户端直接尝试重新启用 -> 403
        Sanctum::actingAs($user);
        $this->putJson('/api/v2/client/api-keys/'.$key->id.'/status', ['status' => 'enabled'])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        // 客户端先发 disabled 再发 enabled 企图抹除管理员停用标记 -> 仍被拒 403
        $this->putJson('/api/v2/client/api-keys/'.$key->id.'/status', ['status' => 'disabled'])->assertOk();
        $this->putJson('/api/v2/client/api-keys/'.$key->id.'/status', ['status' => 'enabled'])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        // 管理员重新启用后恢复可用
        Sanctum::actingAs($admin);
        $this->patchJson('/api/v2/admin/open-api/keys/'.$key->id.'/status', ['status' => 'enabled'])
            ->assertOk()
            ->assertJsonPath('data.key.status', 'enabled')
            ->assertJsonPath('data.key.disabled_by_admin', false);

        // 客户端自行停用后，若全局开关关闭或审批撤销，客户端不得重新启用
        Sanctum::actingAs($user);
        $this->putJson('/api/v2/client/api-keys/'.$key->id.'/status', ['status' => 'disabled'])->assertOk();

        Setting::setValues('open_api', ['enabled' => '0']);
        $this->putJson('/api/v2/client/api-keys/'.$key->id.'/status', ['status' => 'enabled'])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);

        Setting::setValues('open_api', ['enabled' => '1']);
        $user->forceFill(['api_access_status' => 'revoked'])->save();
        Sanctum::actingAs($user->fresh());
        $this->putJson('/api/v2/client/api-keys/'.$key->id.'/status', ['status' => 'enabled'])
            ->assertForbidden()
            ->assertJsonPath('code', 40300);
    }

    public function test_low_dcim_batch_power_status_caps_and_deduplicates_ids_and_health_excludes_browser_middlewares(): void
    {
        $user = $this->createClientUser();
        $power = $this->createMock(ServicePowerService::class);
        $invokedIds = [];
        $power->method('getModuleStatusForUser')
            ->willReturnCallback(function (User $u, int $serviceId) use (&$invokedIds): array {
                $invokedIds[] = $serviceId;

                return ['status' => 'on'];
            });

        $dcim = new DcimService($power, $this->createMock(ServiceVncService::class));
        $inputIds = array_merge([0, -5, 1, 1, 2, 2], range(1, 70));
        $result = $dcim->refreshAllPowerStatus($user, $inputIds);

        $this->assertSame(200, $result['status']);
        $this->assertCount(DcimService::MAX_BATCH_POWER_STATUS_IDS, $result['data']);
        $this->assertCount(DcimService::MAX_BATCH_POWER_STATUS_IDS, $invokedIds);
        $this->assertSame(range(1, 50), $invokedIds);

        // /api/health 与 /api/ready 必须排除 BrowserAwareStatefulRequests 与 BrowserSessionTransport
        foreach (['/api/health', '/api/ready'] as $path) {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
            $excluded = $route->excludedMiddleware();
            $this->assertContains(BrowserAwareStatefulRequests::class, $excluded, "{$path} 应排除 BrowserAwareStatefulRequests");
            $this->assertContains(BrowserSessionTransport::class, $excluded, "{$path} 应排除 BrowserSessionTransport");
        }
    }

    private function browserCall(string $method, string $role, string $path, array $cookies = [], array $headers = [], array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->call($method, '/api/v2/'.$role.$path, [], $cookies, [], array_merge([
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BROWSER_SESSION' => 'v1',
            'HTTP_ORIGIN' => $role === 'admin' ? 'https://admin.example.test' : 'https://console.example.test',
        ], $headers), json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function findSessionCookie(TestResponse $response, string $role): Cookie
    {
        $name = app(BrowserSessionService::class)->cookieName($role);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }
        $this->fail('未找到角色会话 Cookie：'.$name);
    }

    private function createClientUser(array $overrides = []): User
    {
        $suffix = bin2hex(random_bytes(4));

        return User::query()->forceCreate(array_merge([
            'email' => 'audit-client-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => 'Audit Client',
            'status' => 1,
            'login_notify' => 0,
            'login_email_alert' => 0,
        ], $overrides));
    }

    /**
     * @param  string[]  $permissions
     */
    private function createRole(array $permissions): Role
    {
        $suffix = bin2hex(random_bytes(4));

        return Role::query()->create([
            'name' => 'audit-role-'.$suffix,
            'label' => 'Audit Role '.$suffix,
            'permissions' => $permissions,
        ]);
    }

    private function createStaff(Role $role): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));

        return AdminUser::query()->create([
            'username' => 'audit-staff-'.$suffix,
            'password' => 'Temp@123456',
            'nickname' => 'Audit Staff',
            'email' => 'audit-staff-'.$suffix.'@example.test',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }

    /**
     * @param  string[]  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        return $this->createStaff($this->createRole($permissions));
    }

    private function makeVerificationService(int $freeAttempts, float $retryFee, int $providerStatus, int &$callCounter): VerificationService
    {
        $resolver = new class extends IntegrationDriverBindingResolver
        {
            public function verificationDriverCandidates(): array
            {
                return ['audit-verification-driver'];
            }

            public function verificationContext(?string $driverKey = null): array
            {
                return ['plugin_id' => null, 'driver_key' => $driverKey ?: 'audit-verification-driver'];
            }
        };

        $driver = new class($freeAttempts, $retryFee, $providerStatus, $callCounter) implements ProvidesVerificationFeeConfig, VerificationDriver
        {
            public function __construct(
                private readonly int $freeAttempts,
                private readonly float $retryFee,
                private readonly int $providerStatus,
                private int &$callCounter,
            ) {}

            public function key(): string
            {
                return 'audit-verification-driver';
            }

            public function label(): string
            {
                return '审计回归驱动';
            }

            public function initialize(VerificationInitializeRequest $request): VerificationInitializeResult
            {
                $this->callCounter++;

                return new VerificationInitializeResult(
                    $this->providerStatus,
                    $this->providerStatus === 200 ? '初始化成功' : '通道初始化失败',
                    $this->providerStatus === 200 ? 'audit-certify-'.bin2hex(random_bytes(4)) : ''
                );
            }

            public function generateScanUrl(string $certifyId): VerificationScanUrlResult
            {
                return new VerificationScanUrlResult(200, '获取成功', 'https://example.test/verify');
            }

            public function queryStatus(string $certifyId): VerificationStatusResult
            {
                return new VerificationStatusResult(4, '等待认证');
            }

            public function feeConfig(): VerificationFeeConfig
            {
                return new VerificationFeeConfig(
                    freeAttempts: $this->freeAttempts,
                    retryFee: $this->retryFee,
                    chargeEnabled: true,
                    amount: $this->retryFee,
                );
            }
        };

        return new VerificationService(
            new VerificationDriverManager([$driver], $resolver),
            null,
            $resolver,
        );
    }
}
