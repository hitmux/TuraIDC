<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

require_once __DIR__.'/../../../plugins/addons/ai_assistant/tests/Support/FakeAiProvider.php';
require_once __DIR__.'/../../../plugins/addons/zjmf_bridge/tests/Support/InstallsZjmfBridgeAddon.php';

use App\Contracts\Integrations\Plugins\PluginLifecycleInterface;
use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\IntegrationPlugin;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\ServicePowerService;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginLifecycleRunner;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\Integrations\Plugins\PluginProviderRegistry;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Services\Mail\MailDeliveryClassifier;
use App\Services\Mail\MailDeliveryException;
use App\Services\Mail\SmtpMailTransport;
use App\Services\ProductCatalog\ProductV2QueryService;
use App\Services\Site\SiteProductQuoteService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeAiProvider;
use Tests\Support\InstallsZjmfBridgeAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AiAssistant\Http\Requests\Admin\UpdateAiSettingsRequest;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiConversation;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiMessage;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiUsageDaily;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiChatService;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiConfig;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiConversationService;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiQuotaService;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\AiProviderManager;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\Data\AiChatMessage;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\Data\AiChatRequest;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\Data\AiUsage;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\Drivers\ChatCompletionsDriver;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\AiTool;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\AiToolContext;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\Catalog\QuotePriceTool;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Tools\Service\ResetServicePasswordTool;
use TuraIDC\Plugins\Addons\ZjmfBridge\Logic\ZjmfBridge;
use TuraIDC\Plugins\Addons\ZjmfBridge\Services\ZjmfTokenService;
use TuraIDC\Plugins\Captcha\Corptcha\Lib\CorptchaCaptchaService;
use TuraIDC\Plugins\Captcha\Vaptcha\Lib\VaptchaCaptchaService;
use TuraIDC\Plugins\Certification\AlipayCertify\Logic\AlipayCertifyClient;
use TuraIDC\Plugins\Certification\BaiduFace\Logic\BaiduFaceClient;
use TuraIDC\Plugins\Certification\LeafFace\Logic\LeafFaceClient;
use TuraIDC\Plugins\Mail\MultiSmtpRoundRobin\Lib\MultiSmtpRoundRobinService;
use TuraIDC\Plugins\Servers\KangHostx\Lib\KangHostxClient;
use TuraIDC\Plugins\Servers\RainyunRcs\Lib\RainyunClient;
use TuraIDC\Plugins\Servers\TuraOpenApi\Lib\TuraOpenApiClient;
use TuraIDC\Plugins\Sms\AliyunSms\Lib\AliyunSmsApiClient;

/**
 * 插件安全与 AI 助手审计修复回归测试（SEC-H9/H10/H11, SEC-M11/M12/M13/M16, BUG-H7/H8, BUG-M4 及原生 Nginx/部署加固）。
 */
class PluginsAiAuditRemediationTest extends TestCase
{
    use InstallsZjmfBridgeAddon;

    private FakeAiProvider $fakeAi;

    private User $user;

    public static bool $externalCacheClearHookCalled = false;

    public static function externalCacheClearSpy(array $config): void
    {
        self::$externalCacheClearHookCalled = true;
    }

    protected function setUp(): void
    {
        parent::setUp();

        self::$externalCacheClearHookCalled = false;
        $this->ensureAiAssistantPluginActive();

        foreach (['ai_tool_invocations', 'ai_messages', 'ai_conversations', 'ai_usage_daily'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }

        $this->fakeAi = new FakeAiProvider;
        $this->app->bind(AiProviderManager::class, function () {
            $manager = new AiProviderManager($this->app->make(AiConfig::class));
            $manager->use($this->fakeAi);

            return $manager;
        });

        Setting::setValue('ai', 'enabled', 1);
        Setting::setValue('ai', 'base_url', 'https://gateway.example.test');
        Setting::setValue('ai', 'provider_api_key', 'test-key');
        Setting::setValue('ai', 'model', 'test-model');
        Setting::setValue('ai', 'console_enabled', 1);
        Setting::setValue('ai', 'site_enabled', 1);
        Setting::setValue('ai', 'admin_enabled', 0);
        Setting::setValue('ai', 'max_permission_mode', 'auto_approve');
        Setting::setValue('ai', 'default_permission_mode', 'confirm');
        Setting::setValue('ai', 'enabled_tools', '');
        Setting::setValue('ai', 'redact_pii', 1);
        Setting::setValue('ai', 'user_daily_messages', 100);
        Setting::setValue('ai', 'user_daily_tokens', 1000000);

        $this->user = User::factory()->create([
            'email' => 'secret-user-'.bin2hex(random_bytes(4)).'@example.com',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->user) && $this->user->exists) {
            $this->user->delete();
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ SEC-H9

    public function test_sec_h9_update_ai_settings_rejects_malformed_or_dangerous_base_url(): void
    {
        $rules = (new UpdateAiSettingsRequest)->rules();

        $invalidUrls = [
            'ftp://gateway.example.test',
            'file:///etc/passwd',
            'https://user:pass@gateway.example.test/v1',
            'https://gateway.example.test/v1?foo=bar',
            'https://gateway.example.test/v1?',
            'https://gateway.example.test/v1#frag',
            'not-a-url',
        ];

        foreach ($invalidUrls as $url) {
            $validator = Validator::make(['base_url' => $url], $rules);
            $this->assertTrue($validator->fails(), "应当拒绝不合法的 base_url: {$url}");
        }

        $validValidator = Validator::make(['base_url' => 'https://gateway.example.test/v1'], $rules);
        $this->assertFalse($validValidator->fails());
    }

    public function test_sec_h9_ai_gateway_blocks_private_ip_ssrf_for_sync_and_stream(): void
    {
        Http::fake();

        $driver = new ChatCompletionsDriver('http://127.0.0.1:8080', 'secret');
        $request = new AiChatRequest(
            model: 'gpt-test',
            messages: [AiChatMessage::user('hello')],
            tools: [],
            temperature: 0.1,
            maxTokens: 32,
            timeoutSeconds: 5,
            stream: false,
        );

        try {
            $driver->chat($request);
            $this->fail('同步请求必须拒绝内网地址');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        try {
            $driver->chat($request, static function (string $delta): void {});
            $this->fail('流式请求必须拒绝内网地址');
        } catch (BusinessException $exception) {
            $this->assertSame(42200, $exception->getErrorCode());
        }

        Http::assertNothingSent();
    }

    public function test_sec_h9_nine_plugin_clients_block_private_ip_ssrf(): void
    {
        $this->loadPlugins([
            ['upstream', 'tura_open_api'],
            ['upstream', 'kanghostx'],
            ['upstream', 'rainyun_rcs'],
            ['verification', 'leaf_face'],
            ['verification', 'baidu_face'],
            ['verification', 'alipay_certify'],
            ['captcha', 'corptcha'],
            ['captcha', 'vaptcha'],
            ['sms', 'aliyun_sms'],
        ]);

        Http::fake();

        $privateSupplier = (new Supplier)->forceFill([
            'id' => 1,
            'api_url' => 'http://127.0.0.1:8888',
            'api_key' => 'k',
        ]);

        // 1. TuraOpenApiClient
        try {
            (new TuraOpenApiClient)->get($privateSupplier, '/api/v2/open/products');
            $this->fail('TuraOpenApiClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 2. KangHostxClient
        try {
            (new KangHostxClient)->info($privateSupplier);
            $this->fail('KangHostxClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 3. RainyunClient
        try {
            (new RainyunClient)->request($privateSupplier, 'GET', '/user/');
            $this->fail('RainyunClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 4. LeafFaceClient
        try {
            (new LeafFaceClient([
                'api_base_url' => 'http://169.254.169.254',
                'app_id' => 'app',
                'app_secret' => 'sec',
            ]))->queryStatus('TASK-1');
            $this->fail('LeafFaceClient 必须拒绝内网/元数据地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 5. BaiduFaceClient
        try {
            (new BaiduFaceClient([
                'api_key' => 'ak',
                'secret_key' => 'sk',
                'oauth_endpoint' => 'http://127.0.0.1/oauth',
                'h5_result_endpoint' => 'http://127.0.0.1/result',
            ]))->queryStatus('VT-1');
            $this->fail('BaiduFaceClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 6. AlipayCertifyClient
        $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($keyPair, $privatePem);
        $publicPem = (string) (openssl_pkey_get_details($keyPair)['key'] ?? '');
        try {
            (new AlipayCertifyClient([
                'app_id' => '20210001',
                'private_key' => (string) $privatePem,
                'alipay_public_key' => $publicPem,
                'gateway_url' => 'http://127.0.0.1/gateway.do',
            ]))->queryStatus('CERT-1');
            $this->fail('AlipayCertifyClient 必须拒绝内网地址');
        } catch (BusinessException $e) {
            $this->assertSame(42200, $e->getErrorCode());
        }

        // 7. CorptchaCaptchaService (fail-closed)
        $corptchaResult = (new CorptchaCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok-1'],
            'config' => [
                'site_key' => 'site-k',
                'secret' => 'sec-k',
                'api_base_url' => 'http://127.0.0.1:9000',
                'purpose' => 'login',
            ],
        ]);
        $this->assertFalse($corptchaResult['success']);

        // 8. VaptchaCaptchaService (fail-closed)
        $vaptchaResult = (new VaptchaCaptchaService)->execute([
            'action' => 'captcha.verify',
            'payload' => ['token' => 'tok-1', 'knock' => 'k-1', '_client_ip' => '1.1.1.1'],
            'config' => [
                'vid' => 'vid-1',
                'vkey' => 'vkey-1',
                'verify_endpoint' => 'http://127.0.0.1:9001/verify',
            ],
        ]);
        $this->assertFalse($vaptchaResult['success']);

        // 9. AliyunSmsApiClient (fail-closed)
        $smsResult = (new AliyunSmsApiClient([
            'access_key' => 'ak',
            'secret_key' => 'sk',
            'sign_name' => 'TestSign',
            'template_code' => 'SMS_001',
            'endpoint' => '127.0.0.1',
        ]))->sendVerifyCode('13800138000', '123456');
        $this->assertFalse($smsResult['success']);

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ SEC-H10

    public function test_sec_h10_disabled_tools_and_live_policy_enforced_at_dispatch_and_confirm(): void
    {
        // dispatch() 必须拒绝未在 enabled_tools 白名单中的工具
        Setting::setValue('ai', 'enabled_tools', json_encode(['get_balance']));
        $this->fakeAi->pushToolCall('power_action', ['service_id' => 1, 'action' => 'reboot']);
        $this->fakeAi->pushText('该工具未启用');

        $resp = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '重启'])
            ->assertOk();

        $this->assertSame('failed', $resp->json('data.tool_runs.0.status'));
        $this->assertSame([], $resp->json('data.pending_actions'));

        // 先放开 power_action 创建待确认动作，再逐一验证 confirm 时的实时策略复检
        Setting::setValue('ai', 'enabled_tools', json_encode(['power_action']));
        $this->fakeAi->pushToolCall('power_action', ['service_id' => 1, 'action' => 'reboot']);
        $this->fakeAi->pushText('请确认');
        $created = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '重启'])
            ->assertOk();
        $action = $created->json('data.pending_actions.0');
        $conversationId = (int) $created->json('data.conversation_id');

        // 1) 工具从白名单移除后禁止确认
        Setting::setValue('ai', 'enabled_tools', json_encode(['get_balance']));
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', ['confirm_token' => $action['confirm_token']])
            ->assertStatus(403);

        // 2) AI 全局开关关闭后禁止确认
        Setting::setValue('ai', 'enabled_tools', json_encode(['power_action']));
        Setting::setValue('ai', 'enabled', 0);
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', ['confirm_token' => $action['confirm_token']])
            ->assertStatus(422);
        Setting::setValue('ai', 'enabled', 1);

        // 3) 渠道开关关闭后禁止确认
        Setting::setValue('ai', 'console_enabled', 0);
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', ['confirm_token' => $action['confirm_token']])
            ->assertStatus(422);
        Setting::setValue('ai', 'console_enabled', 1);

        // 4) 站点 max_permission_mode 降为 read_only 后禁止确认
        Setting::setValue('ai', 'max_permission_mode', 'read_only');
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', ['confirm_token' => $action['confirm_token']])
            ->assertStatus(403);
        Setting::setValue('ai', 'max_permission_mode', 'auto_approve');

        // 5) 对话软删除后禁止确认
        AiConversation::query()->whereKey($conversationId)->update(['status' => AiConversation::STATUS_DELETED]);
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', ['confirm_token' => $action['confirm_token']])
            ->assertStatus(404);
    }

    // ------------------------------------------------------------------ SEC-H11

    public function test_sec_h11_reset_password_is_dangerous_never_persists_plaintext_and_admin_view_is_sanitized(): void
    {
        $tool = app(ResetServicePasswordTool::class);
        $this->assertSame(AiTool::RISK_DANGEROUS, $tool->risk());

        $capturedPassword = null;
        $powerMock = $this->createMock(ServicePowerService::class);
        $powerMock->expects($this->once())
            ->method('resetPasswordForUser')
            ->willReturnCallback(function ($user, int $serviceId, array $payload) use (&$capturedPassword): array {
                $capturedPassword = $payload['password'] ?? null;

                return ['status' => 'ok'];
            });
        $this->app->instance(ServicePowerService::class, $powerMock);

        $plainPassword = 'UltraSecretPassword!987';
        $this->fakeAi->pushToolCall('reset_service_password', [
            'service_id' => 42,
            'password' => $plainPassword,
        ]);
        $this->fakeAi->pushText('请确认重置密码');

        // 即使处于 auto_approve 模式，dangerous 工具也必须生成待确认卡片
        $resp = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', [
                'message' => '帮我重置密码',
                'permission_mode' => 'auto_approve',
            ])
            ->assertOk();

        $pending = $resp->json('data.pending_actions.0');
        $this->assertSame('dangerous', $pending['risk']);

        // 待确认期间数据库中不得包含明文密码
        $rawPendingRow = (string) DB::table('ai_tool_invocations')->where('id', $pending['id'])->value('arguments');
        $this->assertStringNotContainsString($plainPassword, $rawPendingRow);

        // 管理端 showConversation 在待确认期间也不得暴露明文密码或 __encrypted_secrets
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'ai-viewer-'.$suffix,
            'label' => 'AI Viewer',
            'permissions' => [AdminPermissions::AI_VIEW],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'ai-viewer-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'AI Viewer',
            'email' => 'ai-viewer-'.$suffix.'@example.com',
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);
        $adminResp = $this->getJson('/api/v2/admin/ai/conversations/'.$resp->json('data.conversation_id'))->assertOk();
        $adminJson = json_encode($adminResp->json('data.invocations'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString($plainPassword, (string) $adminJson);
        $this->assertStringNotContainsString('__encrypted_secrets', (string) $adminJson);

        // 用户确认执行后：真实密码传入业务服务，同时数据库中密文被清除、无明文残留
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v2/client/ai/actions/'.$pending['id'].'/confirm', [
            'confirm_token' => $pending['confirm_token'],
        ])->assertOk()->assertJsonPath('data.status', 'done');

        $this->assertSame($plainPassword, $capturedPassword);
        $rawDoneRow = (string) DB::table('ai_tool_invocations')->where('id', $pending['id'])->value('arguments');
        $this->assertStringNotContainsString($plainPassword, $rawDoneRow);
        $this->assertStringNotContainsString('__encrypted_secrets', $rawDoneRow);
    }

    // ------------------------------------------------------------------ BUG-H7

    public function test_bug_h7_quote_price_tool_returns_quote_token(): void
    {
        $product = (new Product)->forceFill([
            'id' => 101,
            'name' => '2核2G',
            'custom_display_name' => '2核2G',
            'product_type' => 'cloud',
        ]);

        $productsMock = $this->createMock(ProductV2QueryService::class);
        $productsMock->method('findSiteProduct')->with(101)->willReturn($product);

        $quotesMock = $this->createMock(SiteProductQuoteService::class);
        $quotesMock->method('quoteForUser')->willReturn([
            'total_amount' => '99.00',
            'original_total_amount' => '120.00',
            'discount_amount' => '21.00',
            'agent_discount_amount' => '0.00',
            'items' => [],
            'quote_token' => 'qt-signed-token-xyz',
            'quote_expires_at' => '2026-11-28 12:00:00',
        ]);

        $tool = new QuotePriceTool($productsMock, $quotesMock);
        $conversation = AiConversation::query()->create([
            'user_id' => $this->user->id,
            'channel' => 'console',
            'permission_mode' => 'confirm',
        ]);
        $context = new AiToolContext($this->user, $conversation, 'console', 'confirm', 'trace-1');

        $result = $tool->run($context, ['product_id' => 101, 'billing_cycle' => 'monthly']);

        $this->assertSame('qt-signed-token-xyz', $result['data']['quote_token'] ?? null);
    }

    // ------------------------------------------------------------------ SEC-M11

    public function test_sec_m11_redacts_pii_outbound_while_preserving_db_audit_originals(): void
    {
        Setting::setValue('ai', 'redact_pii', 1);

        $conversation = AiConversation::query()->create([
            'user_id' => $this->user->id,
            'channel' => 'console',
            'permission_mode' => 'confirm',
        ]);
        // 历史消息包含 PII
        app(AiConversationService::class)->appendMessage(
            $conversation,
            AiMessage::ROLE_USER,
            '上次我的手机是 13812345678，身份证 110101199001011234',
        );

        $this->fakeAi->pushText('收到');
        app(AiChatService::class)->run(
            $this->user,
            $conversation,
            '本次联系邮箱 bob.real@example.com 电话 13987654321',
        );

        $sentRequest = $this->fakeAi->requests[0];
        $outboundSerialized = json_encode(array_map(
            static fn (AiChatMessage $m): array => ['role' => $m->role, 'content' => $m->content],
            $sentRequest->messages,
        ), JSON_UNESCAPED_UNICODE);

        // 出站系统提示、历史消息和当前用户输入均已脱敏
        $this->assertStringNotContainsString((string) $this->user->email, (string) $outboundSerialized);
        $this->assertStringNotContainsString('13812345678', (string) $outboundSerialized);
        $this->assertStringNotContainsString('110101199001011234', (string) $outboundSerialized);
        $this->assertStringNotContainsString('bob.real@example.com', (string) $outboundSerialized);
        $this->assertStringNotContainsString('13987654321', (string) $outboundSerialized);

        // 数据库审计原文完整保留
        $latestDbUserMsg = AiMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('role', AiMessage::ROLE_USER)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertStringContainsString('bob.real@example.com', (string) $latestDbUserMsg->content);
        $this->assertStringContainsString('13987654321', (string) $latestDbUserMsg->content);
    }

    // ------------------------------------------------------------------ BUG-M4

    public function test_bug_m4_atomic_quota_reservation_and_conversation_usage_increments(): void
    {
        Setting::setValue('ai', 'user_daily_messages', 1);
        Setting::setValue('ai', 'user_daily_tokens', 0);

        $quota = app(AiQuotaService::class);
        $day = $quota->reserveWithinQuota($this->user);
        $this->assertNotNull($day);

        // 并发第二次预占必须立即触发 42900，而不是放行超发
        try {
            $quota->reserveWithinQuota($this->user);
            $this->fail('超限预占必须拒绝');
        } catch (BusinessException $exception) {
            $this->assertSame(42900, $exception->getErrorCode());
        }

        // 释放预占后可重新预占，并原子累加 token
        $quota->releaseReservedMessage($this->user, $day);
        $day2 = $quota->reserveWithinQuota($this->user);
        $quota->record($this->user, new AiUsage(100, 50), 0, $day2);
        $quota->record($this->user, new AiUsage(200, 75), 1, $day2);

        $row = AiUsageDaily::query()->where('day', $day2)->where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame(2, (int) $row->messages);
        $this->assertSame(300, (int) $row->prompt_tokens);
        $this->assertSame(125, (int) $row->completion_tokens);

        // 两个过期内存快照并发调用 recordUsage 不得丢增量
        $conversation = AiConversation::query()->create([
            'user_id' => $this->user->id,
            'channel' => 'console',
            'permission_mode' => 'confirm',
        ]);
        $staleA = AiConversation::query()->findOrFail($conversation->id);
        $staleB = AiConversation::query()->findOrFail($conversation->id);

        $convService = app(AiConversationService::class);
        $convService->recordUsage($staleA, new AiUsage(10, 20), 3);
        $convService->recordUsage($staleB, new AiUsage(30, 40), 7);

        $fresh = $conversation->fresh();
        $this->assertSame(40, (int) $fresh->prompt_tokens);
        $this->assertSame(60, (int) $fresh->completion_tokens);
        $this->assertSame(10, (int) $fresh->cost_cents);
    }

    // ------------------------------------------------------------------ BUG-H8

    public function test_bug_h8_mail_delivery_exception_preserved_and_invalid_recipient_does_not_cooldown_smtp(): void
    {
        $this->loadPlugins([['mail', 'multi_smtp_round_robin']]);

        // 1) MultiSmtpRoundRobinService：非法收件人在进入循环前即抛永久失败，不触发账号冷却
        Cache::flush();
        $configRepo = $this->createMock(PluginConfigRepository::class);
        $configRepo->method('resolvedConfigByDomainAndSlug')->willReturn([
            'accounts' => [
                ['host' => 'smtp1.example.test', 'port' => 465, 'username' => 'a@example.com', 'password' => 'p', 'enabled' => true],
            ],
            'cooldown_seconds' => 60,
        ]);
        $transport = $this->createMock(SmtpMailTransport::class);
        $transport->expects($this->never())->method('sendHtml');

        $service = new MultiSmtpRoundRobinService($configRepo, $transport);
        try {
            $service->sendHtml("bad-email\r\nBcc:evil@example.com", 'subj', '<p>hi</p>');
            $this->fail('非法收件人必须抛出永久 MailDeliveryException');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
            $this->assertSame(MailDeliveryClassifier::REASON_INVALID_RECIPIENT, $exception->failureReason);
        }
        $this->assertNull(Cache::get('plugin:mail:multi_smtp_round_robin:cooldown:0'));

        // 2) 循环内 transport 抛出永久 MailDeliveryException 时立即重抛，不冷却健康账号
        $transportPermanent = $this->createMock(SmtpMailTransport::class);
        $transportPermanent->expects($this->once())
            ->method('sendHtml')
            ->willThrowException(MailDeliveryException::permanent('收件人被永久拒收', MailDeliveryClassifier::REASON_INVALID_RECIPIENT));

        $service2 = new MultiSmtpRoundRobinService($configRepo, $transportPermanent);
        try {
            $service2->sendHtml('valid@example.com', 'subj', '<p>hi</p>');
            $this->fail('不可重试异常必须立即重抛');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
        }
        $this->assertNull(Cache::get('plugin:mail:multi_smtp_round_robin:cooldown:0'));

        // 3) PluginRuntimeRegistry::execute() 必须原样重抛 MailDeliveryException 而非包成 BusinessException
        $scanner = app(PluginScanner::class);
        $installer = app(PluginInstaller::class);
        $plugin = $installer->install('mail', 'multi_smtp_round_robin');
        $originalStatus = (int) $plugin->status;
        $plugin->forceFill(['status' => IntegrationPlugin::STATUS_ENABLED])->save();
        Cache::forget('plugin_record_mail_'.md5('multi_smtp_round_robin'));

        $manifest = $scanner->requireManifest('mail', 'multi_smtp_round_robin');
        $this->app->bind($manifest->entryClass, fn (): object => new class
        {
            public function execute(array $request): array
            {
                throw MailDeliveryException::permanent('收件人非法', MailDeliveryClassifier::REASON_INVALID_RECIPIENT);
            }
        });

        try {
            app(PluginRuntimeRegistry::class)->execute('mail', 'multi_smtp_round_robin', 'mail.send_html', []);
            $this->fail('PluginRuntimeRegistry 必须原样透传 MailDeliveryException');
        } catch (MailDeliveryException $exception) {
            $this->assertFalse($exception->isRetryable());
            $this->assertSame(MailDeliveryClassifier::REASON_INVALID_RECIPIENT, $exception->failureReason);
        } finally {
            $plugin->forceFill(['status' => $originalStatus])->save();
            Cache::forget('plugin_record_mail_'.md5('multi_smtp_round_robin'));
        }
    }

    // ------------------------------------------------------------------ SEC-M12

    public function test_sec_m12_plugin_directory_containment_for_cache_clear_lifecycle_and_hooks(): void
    {
        $tempDir = sys_get_temp_dir().'/turaidc_sec_m12_'.bin2hex(random_bytes(6));
        mkdir($tempDir, 0777, true);

        try {
            // 1) PluginConfigRepository 拒绝越界目录的 config_saved_cache_clear 钩子
            $manifest = new PluginManifest(
                domain: PluginDomain::VERIFICATION,
                slug: 'fake_plugin',
                key: 'fake_plugin',
                name: 'Fake',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: null,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [
                    'config_saved_cache_clear' => [
                        'class' => self::class,
                        'method' => 'externalCacheClearSpy',
                    ],
                ],
            );

            $repo = app(PluginConfigRepository::class);
            $method = new \ReflectionMethod($repo, 'clearConfigSavedRuntimeCaches');
            $method->invoke($repo, $manifest, [], []);
            $this->assertFalse(self::$externalCacheClearHookCalled, '越界目录的 cache clear 类不得被调用');

            // 2) PluginLifecycleRunner 支持 plugin.json 并拒绝目录外 lifecycle 类
            file_put_contents($tempDir.'/plugin.json', (string) json_encode([
                'info' => [
                    'lifecycle' => OutsideLifecycleStub::class,
                ],
            ]));

            $runner = app(PluginLifecycleRunner::class);
            try {
                $runner->resolve($manifest);
                $this->fail('plugin.json 指向插件目录外的 lifecycle 类必须被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('插件目录内', $exception->getMessage());
            }

            // 3) PluginInstaller::assertScheduleDeclarationsValid() 拒绝裸 callable（如全局函数或闭包）
            $installer = app(PluginInstaller::class);
            $scheduleValidator = new \ReflectionMethod($installer, 'assertScheduleDeclarationsValid');

            $hookManifest = new PluginManifest(
                domain: PluginDomain::ADDONS,
                slug: 'fake_hook_plugin',
                key: 'fake_hook_plugin',
                name: 'Fake Hook',
                version: '1.0.0',
                entryClass: self::class,
                providerClass: null,
                capabilities: [],
                configSchema: [],
                basePath: $tempDir,
                extra: [
                    'schedule_hooks' => [
                        'hourly' => [
                            static fn (): null => null,
                        ],
                    ],
                ],
            );

            try {
                $scheduleValidator->invoke($installer, $hookManifest);
                $this->fail('schedule_hooks 中的裸闭包/callable 必须被拒绝');
            } catch (BusinessException $exception) {
                $this->assertSame(42200, $exception->getErrorCode());
            }
        } finally {
            @unlink($tempDir.'/plugin.json');
            @rmdir($tempDir);
        }
    }

    // ------------------------------------------------------------------ SEC-M13

    public function test_sec_m13_zjmf_bridge_enforces_write_enabled_and_throttles_api_login(): void
    {
        config([
            'zjmf_bridge.enabled' => true,
            'zjmf_bridge.write_enabled' => false,
            'zjmf_bridge.secret' => 'zjmf-test-secret',
            'zjmf_bridge.token_ttl' => 7200,
        ]);
        $this->installZjmfBridgeAddon();

        // 1) POST /zjmf_api_login 路由必须挂载 throttle:30,1 中间件
        Route::getRoutes()->refreshNameLookups();
        $apiLoginRoute = Route::getRoutes()->getByName('zjmf.v1.auth.api_login');
        $this->assertNotNull($apiLoginRoute);
        $this->assertContains('throttle:30,1', $apiLoginRoute->gatherMiddleware());

        // 2) write_enabled=false 时，签发的 clientScopes 不含任何 *.write scope
        $bridge = app(ZjmfBridge::class);
        $scopesMethod = new \ReflectionMethod($bridge, 'clientScopes');
        $readOnlyScopes = $scopesMethod->invoke($bridge);
        foreach (['finance.write', 'payment.write', 'service.write', 'ticket.write'] as $writeScope) {
            $this->assertNotContains($writeScope, $readOnlyScopes);
        }

        // 3) write_enabled=false 时，即使持有写 scope 令牌调用写接口也必须被拒绝（403）
        $user = User::query()->forceCreate([
            'api_access_status' => 'approved',
            'api_access_version' => 1,
            'email' => 'zjmf-ro-'.bin2hex(random_bytes(4)).'@example.com',
            'phone' => '136'.random_int(10000000, 99999999),
            'password' => 'Secret123!',
            'nickname' => 'ZJMF RO',
            'status' => 1,
        ]);

        try {
            $jwt = app(ZjmfTokenService::class)->issue([
                'sub' => 'client:'.(int) $user->id,
                'uid' => (int) $user->id,
                'api_version' => 1,
                'credential_kind' => 'password',
                'credential' => hash('sha256', (string) $user->password),
                'scope' => ['finance.write', 'payment.write', 'ticket.write'],
            ], 3600);

            $this->withHeaders(['Authorization' => 'JWT '.$jwt])
                ->postJson('/zjmf/v1/tickets', ['subject' => 'test', 'content' => 'body'])
                ->assertStatus(403)
                ->assertJsonPath('status', 403);
        } finally {
            $user->delete();
        }
    }

    // ------------------------------------------------------------------ SEC-M16

    public function test_sec_m16_corptcha_ignores_client_supplied_purpose(): void
    {
        $this->loadPlugins([['captcha', 'corptcha']]);

        Http::fake([
            'https://corptcha.example.test/v1/verify' => Http::response(['success' => true], 200),
        ]);

        $service = new CorptchaCaptchaService;
        $result = $service->execute([
            'action' => 'captcha.verify',
            'payload' => [
                'token' => 'tok-123',
                'purpose' => 'attacker_forged_purpose',
            ],
            'config' => [
                'site_key' => 'site-key',
                'secret' => 'site-secret',
                'api_base_url' => 'https://corptcha.example.test',
                'purpose' => 'register',
            ],
        ]);

        $this->assertTrue($result['success']);
        Http::assertSent(static fn ($request): bool => $request['purpose'] === 'register');
    }

    public function test_native_deploy_configs_enforce_security_headers_upload_isolation_and_env_escaping(): void
    {
        $frontendCsp = (string) file_get_contents(base_path('../deploy/nginx/frontend-csp.conf'));
        $this->assertSame(3, substr_count($frontendCsp, 'add_header Content-Security-Policy'));
        $this->assertSame(3, substr_count($frontendCsp, 'add_header X-Frame-Options "SAMEORIGIN" always;'));
        $this->assertSame(3, substr_count($frontendCsp, 'add_header X-Content-Type-Options "nosniff" always;'));

        $backendNginx = (string) file_get_contents(base_path('../deploy/nginx/backend-api.conf.example'));
        $this->assertStringContainsString('location ^~ /media/', $backendNginx);
        $this->assertStringContainsString('location ^~ /uploads/', $backendNginx);
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'location ~ /\. { deny all; }'));
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }'));
        $this->assertGreaterThanOrEqual(2, substr_count($backendNginx, 'try_files $uri =404;'));
        $this->assertGreaterThanOrEqual(3, substr_count($backendNginx, 'add_header X-Content-Type-Options "nosniff" always;'));
        $this->assertGreaterThanOrEqual(3, substr_count($backendNginx, 'add_header X-Frame-Options "SAMEORIGIN" always;'));
        $this->assertGreaterThanOrEqual(3, substr_count($backendNginx, 'add_header Referrer-Policy "strict-origin-when-cross-origin" always;'));
        $this->assertStringContainsString('fastcgi_param HTTP_PROXY       "";', $backendNginx);
        $this->assertStringContainsString('location ~ /\.(?!well-known).* {', $backendNginx);

        $edgeNginx = (string) file_get_contents(base_path('../deploy/security/nginx-turaidc-edge.conf.example'));
        $this->assertStringContainsString('set_real_ip_from', $edgeNginx);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-For   $remote_addr;', $edgeNginx);
        $this->assertStringNotContainsString('$proxy_add_x_forwarded_for', $edgeNginx);
        $this->assertStringContainsString('proxy_set_header CF-Connecting-IP  "";', $edgeNginx);
        $this->assertStringContainsString('if ($http_proxy != "") { return 400; }', $edgeNginx);

        $installService = (string) file_get_contents(app_path('Services/Install/InstallService.php'));
        $this->assertStringContainsString('formatEnvValue(', $installService);
        $this->assertStringContainsString('/\A[a-zA-Z0-9_]+\z/', $installService);

        $backupScript = (string) file_get_contents(base_path('scripts/backup_mysql.sh'));
        $this->assertStringContainsString('umask 077', $backupScript);
        $this->assertStringContainsString('--defaults-extra-file=$DEFAULTS_FILE', $backupScript);
        $this->assertStringContainsString('chmod 600 "$DEFAULTS_FILE"', $backupScript);
        $this->assertStringContainsString('chmod 600 "$TMP_BACKUP_FILE"', $backupScript);
        $this->assertStringContainsString('trap cleanup EXIT INT TERM', $backupScript);
        $this->assertStringContainsString('rm -f "$DEFAULTS_FILE"', $backupScript);
        $this->assertStringContainsString('rm -f "$TMP_BACKUP_FILE"', $backupScript);
        $this->assertStringContainsString('gzip -t "$TMP_BACKUP_FILE"', $backupScript);
        $this->assertStringContainsString('Dotenv\\Dotenv::parse', $backupScript);
    }

    private function ensureAiAssistantPluginActive(): void
    {
        $scanner = $this->app->make(PluginScanner::class);
        $installer = $this->app->make(PluginInstaller::class);

        $manifest = $scanner->requireManifest(PluginDomain::ADDONS, 'ai_assistant');
        $plugin = $installer->install(PluginDomain::ADDONS, 'ai_assistant');
        if ((int) $plugin->status !== IntegrationPlugin::STATUS_ENABLED) {
            $installer->enable($plugin);
        }

        $this->app->make(PluginProviderRegistry::class)->activate($manifest);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $plugins
     */
    private function loadPlugins(array $plugins): void
    {
        $scanner = app(PluginScanner::class);
        $loader = app(PluginFileLoader::class);
        foreach ($plugins as [$domain, $slug]) {
            $loader->ensureLoaded($scanner->requireManifest($domain, $slug));
        }
    }
}

final class OutsideLifecycleStub implements PluginLifecycleInterface
{
    public function install(array $context = []): void {}

    public function enable(array $context = []): void {}

    public function disable(array $context = []): void {}

    public function uninstall(array $context = []): void {}

    public function upgrade(string $fromVersion, string $toVersion, array $context = []): void {}
}
