<?php

declare(strict_types=1);

namespace Tests\Feature;

require_once __DIR__.'/../Support/FakeAiProvider.php';

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\IntegrationPlugin;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Automation\Heartbeat\Contracts\ScheduledTask;
use App\Services\Automation\Heartbeat\Providers\PluginScheduledTaskProvider;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Services\Integrations\Plugins\PluginProviderRegistry;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeAiProvider;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiConversation;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiToolInvocation;
use TuraIDC\Plugins\Addons\AiAssistant\Models\AiUsageDaily;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiChatService;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiConfig;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiConversationPruner;
use TuraIDC\Plugins\Addons\AiAssistant\Services\AiToolExecutor;
use TuraIDC\Plugins\Addons\AiAssistant\Services\Integrations\AiProviderManager;

/**
 * AI 助手端到端：权限档位、确认协议、越权、额度。
 *
 * 全部走 FakeAiProvider，不产生任何真实网关调用。
 *
 * 注意：这里**不用** RefreshDatabase。测试库是全量用例共享的既有基线库，
 * 用 RefreshDatabase 会把共享库重建，导致后续依赖基线数据的用例顺序性失败。
 * 只清 AI 自己的四张表即可保证断言确定性；测试库首次使用前先执行一次
 * `DB_DATABASE=<测试库> php artisan migrate` 把四张表建出来。
 *
 * 路由由 ai_assistant 插件 provider 注册：setUp 里补一次 install/enable + 显式激活，
 * 保证在“插件尚未在库里启用”的干净测试库上也能跑通；三步都是幂等的。
 */
class AiAssistantTest extends TestCase
{
    private FakeAiProvider $fake;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureAiAssistantPluginActive();

        foreach (['ai_tool_invocations', 'ai_messages', 'ai_conversations', 'ai_usage_daily'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }

        $this->fake = new FakeAiProvider;
        $this->app->bind(AiProviderManager::class, function () {
            $manager = new AiProviderManager($this->app->make(AiConfig::class));
            $manager->use($this->fake);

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
        Setting::setValue('ai', 'user_daily_messages', 100);
        Setting::setValue('ai', 'user_daily_tokens', 1000000);

        $this->user = User::factory()->create();
    }

    public function test_bootstrap_requires_authentication(): void
    {
        $this->getJson('/api/v2/client/ai/bootstrap')->assertStatus(401);
    }

    public function test_bootstrap_reports_disabled_channels_and_quota(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v2/client/ai/bootstrap?channel=console')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertTrue($response->json('data.enabled'));
        $this->assertSame('confirm', $response->json('data.permission_mode'));
        $this->assertContains('auto_approve', $response->json('data.allowed_permission_modes'));
        $this->assertSame('test-model', $response->json('data.model_label'));
        $this->assertNotEmpty($response->json('data.tools'));
    }

    public function test_channel_switch_disables_site_when_off(): void
    {
        Setting::setValue('ai', 'site_enabled', 0);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', [
                'message' => '你好',
                'channel' => 'site',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);
    }

    public function test_read_tool_executes_immediately_and_answers(): void
    {
        $this->fake->pushToolCall('get_balance');
        $this->fake->pushText('你的余额是 0.00 元');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '我余额多少'])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertSame('你的余额是 0.00 元', $response->json('data.content'));
        $this->assertCount(1, $response->json('data.tool_runs'));
        $this->assertSame('done', $response->json('data.tool_runs.0.status'));
        $this->assertSame([], $response->json('data.pending_actions'));
    }

    public function test_write_tool_waits_for_confirmation_in_confirm_mode(): void
    {
        $this->fake->pushToolCall('power_action', ['service_id' => 1, 'action' => 'reboot']);
        $this->fake->pushText('请确认重启动作');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '帮我重启实例 1'])
            ->assertOk();

        $pending = $response->json('data.pending_actions');
        $this->assertCount(1, $pending);
        $this->assertSame('power_action', $pending[0]['tool']);
        $this->assertSame('write', $pending[0]['risk']);
        $this->assertNotEmpty($pending[0]['confirm_token']);
        // 确认卡片必须把参数摘要摊开给用户看，否则用户不知道要确认什么
        $this->assertStringContainsString('reboot', (string) $pending[0]['arguments_summary']);

        $invocation = AiToolInvocation::query()->findOrFail($pending[0]['id']);
        $this->assertSame(AiToolInvocation::STATUS_PENDING, $invocation->status);
    }

    public function test_read_only_mode_rejects_write_tools(): void
    {
        $this->fake->pushToolCall('power_action', ['service_id' => 1, 'action' => 'off']);
        $this->fake->pushText('当前为仅可查看模式');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', [
                'message' => '关机',
                'permission_mode' => 'read_only',
            ])
            ->assertOk();

        $this->assertSame('rejected', $response->json('data.tool_runs.0.status'));
        $this->assertSame([], $response->json('data.pending_actions'));
    }

    public function test_auto_approve_executes_write_tool_but_still_holds_dangerous(): void
    {
        // 自动审批档位下普通写工具直接执行，不再产生待确认动作
        $this->fake->pushToolCall('power_action', ['service_id' => 1, 'action' => 'reboot']);
        $this->fake->pushText('已执行重启');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', [
                'message' => '重启实例 1',
                'permission_mode' => 'auto_approve',
            ])
            ->assertOk();

        $this->assertSame([], $response->json('data.pending_actions'));
        $this->assertNotSame('pending', $response->json('data.tool_runs.0.status'));

        // 高危工具即使自动审批也必须确认
        $this->fake->pushToolCall('reinstall_service', ['service_id' => 9, 'os_id' => 'ubuntu-22']);
        $this->fake->pushText('重装需要你确认');

        $dangerous = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', [
                'message' => '重装系统',
                'permission_mode' => 'auto_approve',
            ])
            ->assertOk();

        $this->assertCount(1, $dangerous->json('data.pending_actions'));
        $this->assertSame('dangerous', $dangerous->json('data.pending_actions.0.risk'));
    }

    public function test_confirm_rejects_forged_token_and_accepts_real_one(): void
    {
        // 用电源动作验证确认协议：伪造令牌拒绝、真令牌放行、重复确认幂等拒绝
        $this->fake->pushToolCall('power_action', ['service_id' => 999999, 'action' => 'on']);
        $this->fake->pushText('请确认开机');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '开机'])
            ->assertOk();

        $action = $response->json('data.pending_actions.0');

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', [
                'confirm_token' => 'forged-token',
            ])
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $confirmed = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', [
                'confirm_token' => $action['confirm_token'],
            ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        // 实例不存在时工具会失败，但协议本身必须走完（状态不再是 pending）
        $this->assertContains($confirmed->json('data.status'), ['done', 'failed']);

        $invocation = AiToolInvocation::query()->findOrFail($action['id']);
        $this->assertContains($invocation->status, [AiToolInvocation::STATUS_CONFIRMED, AiToolInvocation::STATUS_FAILED]);

        // 重复确认必须被拒（已处理）
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', [
                'confirm_token' => $action['confirm_token'],
            ])
            ->assertStatus(409);
    }

    public function test_confirm_claim_is_atomic_and_processing_invocation_cannot_run_again(): void
    {
        $this->fake->pushToolCall('power_action', ['service_id' => 999999, 'action' => 'on']);
        $this->fake->pushText('请确认');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '开机'])
            ->assertOk();
        $action = $response->json('data.pending_actions.0');

        AiToolInvocation::query()->whereKey($action['id'])->update([
            'status' => AiToolInvocation::STATUS_PROCESSING,
            'processing_started_at' => now(),
            'lease_expires_at' => now()->addMinutes(5),
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', [
                'confirm_token' => $action['confirm_token'],
            ])
            ->assertStatus(409);

        $this->assertSame(
            AiToolInvocation::STATUS_PROCESSING,
            AiToolInvocation::query()->findOrFail($action['id'])->status,
        );
    }

    public function test_two_pending_snapshots_only_execute_one_external_action(): void
    {
        $secondSnapshot = null;
        $confirmToken = '';
        $effects = 0;
        $console = $this->createMock(ClientServiceConsoleService::class);
        $console->expects($this->once())->method('powerActionForUser')
            ->willReturnCallback(function () use (&$secondSnapshot, &$confirmToken, &$effects): array {
                $effects++;
                // 第二个请求已读取 pending，首个请求的外部调用尚未返回。
                try {
                    app(AiToolExecutor::class)->confirm($secondSnapshot, $confirmToken);
                    $this->fail('第二个 pending 快照不得再次执行工具');
                } catch (BusinessException $exception) {
                    $this->assertSame(40900, $exception->getErrorCode());
                }

                return ['status' => 'queued'];
            });
        $this->app->instance(ClientServiceConsoleService::class, $console);
        $this->fake->pushToolCall('power_action', ['service_id' => 123, 'action' => 'on']);
        $this->fake->pushText('请确认');
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '开机'])->assertOk();
        $action = $response->json('data.pending_actions.0');
        $firstSnapshot = AiToolInvocation::query()->findOrFail($action['id']);
        $secondSnapshot = AiToolInvocation::query()->findOrFail($action['id']);
        $confirmToken = $action['confirm_token'];

        $result = app(AiToolExecutor::class)->confirm($firstSnapshot, $confirmToken);

        $this->assertSame('done', $result['status']);
        $this->assertSame(1, $effects);
        $this->assertSame(AiToolInvocation::STATUS_CONFIRMED, $firstSnapshot->fresh()->status);
    }

    public function test_external_business_exception_with_uncertain_result_is_not_retryable(): void
    {
        $console = $this->createMock(ClientServiceConsoleService::class);
        $console->expects($this->once())->method('powerActionForUser')
            ->willThrowException(new BusinessException('供应商接口请求失败', 50000));
        $this->app->instance(ClientServiceConsoleService::class, $console);
        $this->fake->pushToolCall('power_action', ['service_id' => 123, 'action' => 'on']);
        $this->fake->pushText('请确认');
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '开机'])->assertOk();
        $action = $response->json('data.pending_actions.0');
        $invocation = AiToolInvocation::query()->findOrFail($action['id']);

        $result = app(AiToolExecutor::class)->confirm($invocation, $action['confirm_token']);

        $this->assertSame('unknown', $result['status']);
        $this->assertSame(AiToolInvocation::STATUS_UNKNOWN, $invocation->fresh()->status);
        $this->expectException(BusinessException::class);
        app(AiToolExecutor::class)->confirm($invocation->fresh(), $action['confirm_token']);
    }

    public function test_expired_pending_snapshot_cannot_overwrite_an_already_claimed_or_resolved_action(): void
    {
        $console = $this->createMock(ClientServiceConsoleService::class);
        $console->expects($this->never())->method('powerActionForUser');
        $this->app->instance(ClientServiceConsoleService::class, $console);
        $conversation = AiConversation::query()->create([
            'user_id' => $this->user->id, 'channel' => 'console', 'permission_mode' => 'confirm',
        ]);
        foreach ([AiToolInvocation::STATUS_PROCESSING, AiToolInvocation::STATUS_UNKNOWN, AiToolInvocation::STATUS_CONFIRMED] as $currentStatus) {
            $invocation = AiToolInvocation::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $this->user->id,
                'tool_name' => 'power_action',
                'risk' => 'write',
                'status' => AiToolInvocation::STATUS_PENDING,
                'idempotency_key' => 'expiry-race-'.bin2hex(random_bytes(12)),
            ]);
            $invocation->forceFill(['created_at' => now()->subMinutes(31)])->save();
            $snapshot = $invocation->fresh();
            AiToolInvocation::query()->whereKey($invocation->id)->update([
                'status' => $currentStatus,
                'lease_expires_at' => now()->addMinute(),
                'result' => json_encode(['summary' => '已登记的实际执行状态'], JSON_UNESCAPED_UNICODE),
            ]);
            try {
                app(AiToolExecutor::class)->confirm($snapshot, 'stale-token');
                $this->fail('过期快照必须拒绝确认');
            } catch (BusinessException $exception) {
                $this->assertSame(40900, $exception->getErrorCode());
                $this->assertStringNotContainsString('重新发起', $exception->getMessage());
            }
            $this->assertSame($currentStatus, $invocation->fresh()->status);
            $this->assertSame('已登记的实际执行状态', $invocation->fresh()->result['summary']);
        }
    }

    public function test_processing_state_migration_can_run_again_after_nondestructive_rollback(): void
    {
        $migration = require base_path('database/migrations/2026_11_24_000001_add_ai_tool_invocation_processing_state.php');
        $migration->down();
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('ai_tool_invocations', 'processing_started_at'));
        $this->assertTrue(Schema::hasColumn('ai_tool_invocations', 'lease_expires_at'));
        $this->assertTrue(Schema::hasIndex('ai_tool_invocations', 'ai_tool_invocations_processing_lease_index'));
    }

    public function test_expired_processing_lease_becomes_unknown_without_executing_again(): void
    {
        $console = $this->createMock(ClientServiceConsoleService::class);
        $console->expects($this->never())->method('powerActionForUser');
        $this->app->instance(ClientServiceConsoleService::class, $console);
        $this->fake->pushToolCall('power_action', ['service_id' => 123, 'action' => 'on']);
        $this->fake->pushText('请确认');
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '开机'])->assertOk();
        $action = $response->json('data.pending_actions.0');
        AiToolInvocation::query()->whereKey($action['id'])->update([
            'status' => AiToolInvocation::STATUS_PROCESSING,
            'processing_started_at' => now()->subMinutes(6),
            'lease_expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$action['id'].'/confirm', [
                'confirm_token' => $action['confirm_token'],
            ])->assertStatus(409);
        $this->assertSame(AiToolInvocation::STATUS_UNKNOWN,
            AiToolInvocation::query()->findOrFail($action['id'])->status);
    }

    public function test_reconcile_command_expires_leases_and_requires_explicit_manual_evidence(): void
    {
        $conversation = AiConversation::query()->create([
            'user_id' => $this->user->id, 'channel' => 'console', 'permission_mode' => 'confirm',
        ]);
        $invocations = [];
        foreach ([['processing', -1], ['processing', 5], ['pending', -1]] as [$status, $minutes]) {
            $invocations[] = AiToolInvocation::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $this->user->id,
                'tool_name' => 'power_action',
                'risk' => 'write',
                'status' => $status,
                'idempotency_key' => 'test-reconcile-'.bin2hex(random_bytes(12)),
                'lease_expires_at' => now()->addMinutes($minutes),
                'result' => ['summary' => '原始调用记录'],
            ]);
        }

        $this->artisan('ai:reconcile-invocations')->assertSuccessful();
        $this->assertSame('unknown', $invocations[0]->fresh()->status);
        $this->assertSame('processing', $invocations[1]->fresh()->status);
        $this->assertSame('pending', $invocations[2]->fresh()->status);
        $this->artisan('ai:reconcile-invocations', [
            '--invocation' => $invocations[0]->id, '--outcome' => 'confirmed',
        ])->assertFailed();
        $this->assertSame('unknown', $invocations[0]->fresh()->status);
        $this->artisan('ai:reconcile-invocations', [
            '--invocation' => $invocations[0]->id, '--outcome' => 'pending', '--reason' => '禁止重新执行',
        ])->assertFailed();

        $options = ['--invocation' => $invocations[0]->id, '--outcome' => 'confirmed', '--reason' => '人工核对供应商任务记录确认执行成功'];
        $this->artisan('ai:reconcile-invocations', $options)->assertSuccessful();
        $record = $invocations[0]->fresh();
        $this->assertSame('confirmed', $record->status);
        $this->assertSame('原始调用记录', $record->result['summary']);
        $this->assertSame($options['--reason'], $record->result['reconciliation']['reason']);
        $this->artisan('ai:reconcile-invocations', $options)->assertFailed();
        $this->artisan('ai:reconcile-invocations', [
            '--invocation' => $invocations[1]->id, '--outcome' => 'failed', '--reason' => '尚在执行，不能提前裁决',
        ])->assertFailed();
    }

    public function test_slow_external_response_cannot_overwrite_manual_reconciliation(): void
    {
        $actionId = 0;
        $console = $this->createMock(ClientServiceConsoleService::class);
        $console->expects($this->once())->method('powerActionForUser')
            ->willReturnCallback(function () use (&$actionId): array {
                AiToolInvocation::query()->whereKey($actionId)->update(['lease_expires_at' => now()->subMinute()]);
                $this->artisan('ai:reconcile-invocations')->assertSuccessful();
                $this->artisan('ai:reconcile-invocations', [
                    '--invocation' => $actionId, '--outcome' => 'failed', '--reason' => '人工核对上游最终未执行',
                ])->assertSuccessful();

                return ['status' => 'queued'];
            });
        $this->app->instance(ClientServiceConsoleService::class, $console);
        $this->fake->pushToolCall('power_action', ['service_id' => 123, 'action' => 'on']);
        $this->fake->pushText('请确认');
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '开机'])->assertOk();
        $action = $response->json('data.pending_actions.0');
        $actionId = $action['id'];
        $invocation = AiToolInvocation::query()->findOrFail($actionId);

        app(AiToolExecutor::class)->confirm($invocation, $action['confirm_token']);

        $this->assertSame(AiToolInvocation::STATUS_FAILED, $invocation->fresh()->status);
        $this->assertSame('人工核对上游最终未执行', $invocation->fresh()->result['reconciliation']['reason']);
    }

    public function test_reject_marks_action_rejected(): void
    {
        $this->fake->pushToolCall('create_ticket', [
            'subject' => '测试',
            'content' => '内容',
            'department' => 'sales',
        ]);
        $this->fake->pushText('请确认');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '建单'])
            ->assertOk();
        $actionId = $response->json('data.pending_actions.0.id');

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/actions/'.$actionId.'/reject')
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertSame(
            AiToolInvocation::STATUS_REJECTED,
            AiToolInvocation::query()->findOrFail($actionId)->status,
        );
    }

    public function test_conversation_ownership_is_enforced(): void
    {
        $other = User::factory()->create();
        $conversation = AiConversation::query()->create([
            'user_id' => (int) $other->id,
            'channel' => 'console',
            'title' => '别人的会话',
            'permission_mode' => AiConversation::MODE_CONFIRM,
            'status' => AiConversation::STATUS_ACTIVE,
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v2/client/ai/conversations/'.$conversation->id)
            ->assertStatus(404)
            ->assertJsonPath('code', 40400);
    }

    public function test_conversation_list_and_rename(): void
    {
        $created = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/conversations', ['title' => '新会话'])
            ->assertOk();
        $id = $created->json('data.id');

        $this->actingAs($this->user, 'sanctum')
            ->patchJson('/api/v2/client/ai/conversations/'.$id, ['title' => '改名后'])
            ->assertOk()
            ->assertJsonPath('data.title', '改名后');

        $list = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v2/client/ai/conversations?page=1&page_size=10')
            ->assertOk();

        $this->assertSame(1, $list->json('data.total'));

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson('/api/v2/client/ai/conversations/'.$id)
            ->assertOk();

        $this->assertSame(0, $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v2/client/ai/conversations?page=1&page_size=10')
            ->json('data.total'));
    }

    public function test_permission_mode_is_clamped_by_site_maximum(): void
    {
        Setting::setValue('ai', 'max_permission_mode', 'confirm');

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/conversations', ['permission_mode' => 'auto_approve'])
            ->assertOk();

        $this->assertSame('confirm', $response->json('data.permission_mode'));
    }

    public function test_quota_exceeded_returns_429(): void
    {
        // 额度为 0 表示不限；这里设成 1 条，第二次调用必须被拦
        Setting::setValue('ai', 'user_daily_messages', 1);
        Setting::setValue('ai', 'user_daily_tokens', 0);

        $this->fake->pushText('第一次可以回答');
        $this->fake->pushText('第二次不应被调用');

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '你好'])
            ->assertOk();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v2/client/ai/messages', ['message' => '再来一次'])
            ->assertStatus(429)
            ->assertJsonPath('code', 42900);
    }

    public function test_interrupted_provider_usage_is_recorded_without_releasing_message_reservation(): void
    {
        $conversation = AiConversation::query()->create([
            'user_id' => $this->user->id,
            'channel' => 'console',
            'permission_mode' => AiConversation::MODE_CONFIRM,
            'status' => AiConversation::STATUS_ACTIVE,
        ]);
        $this->fake->pushText('不会返回给客户端', 123, 45)->interruptAfterUsage();

        $caught = false;
        try {
            app(AiChatService::class)->run($this->user, $conversation, '触发中断');
        } catch (\RuntimeException $exception) {
            $caught = true;
            $this->assertSame('simulated provider stream interruption', $exception->getMessage());
        }

        $this->assertTrue($caught);
        $this->assertSame(1, AiUsageDaily::query()
            ->where('user_id', $this->user->id)
            ->where('day', now()->toDateString())
            ->count());
        $usage = AiUsageDaily::query()
            ->where('user_id', $this->user->id)
            ->where('day', now()->toDateString())
            ->firstOrFail();
        $this->assertSame(1, (int) $usage->messages);
        $this->assertSame(123, (int) $usage->prompt_tokens);
        $this->assertSame(45, (int) $usage->completion_tokens);
    }

    /**
     * 保留期清理必须由插件清单声明，而不是被核心 `routes/console.php` schedule。
     *
     * 插件规范第 7 节：插件的周期能力只能通过 `info.extra.scheduled_tasks` 接入平台调度。
     * 核心去 schedule 一个插件命令是同一条边界上的变通——插件停用/卸载后那条 Schedule
     * 还在，每天必然「命令不存在」。清单声明则相反：只有已启用的插件会被
     * PluginScheduledTaskProvider 扫到，插件一停，任务随之消失，核心无需额外判断。
     */
    public function test_retention_cleanup_is_declared_by_the_manifest_and_disappears_with_the_plugin(): void
    {
        $provider = $this->app->make(PluginScheduledTaskProvider::class);
        $keysOf = static fn (): array => array_map(
            static fn (ScheduledTask $task): string => $task->key(),
            $provider->tasks(),
        );

        $this->assertContains('ai-prune-conversations', $keysOf());

        $plugin = IntegrationPlugin::query()
            ->where('domain', PluginDomain::ADDONS)
            ->where('slug', 'ai_assistant')
            ->firstOrFail();
        $originalStatus = (int) $plugin->status;

        try {
            $plugin->status = IntegrationPlugin::STATUS_DISABLED;
            $plugin->save();

            $this->assertNotContains('ai-prune-conversations', $keysOf());
        } finally {
            $plugin->status = $originalStatus;
            $plugin->save();
        }

        // 运维入口仍在（--dry-run 只统计），生产执行者是上面那个心跳任务
        $this->artisan('ai:prune-conversations', ['--dry-run' => true])->assertSuccessful();
    }

    public function test_retention_preserves_unresolved_invocations_and_only_prunes_terminal_conversations(): void
    {
        $old = now()->subDays(app(AiConfig::class)->retentionDays() + 8);
        $records = [];
        foreach ([AiToolInvocation::STATUS_PROCESSING, AiToolInvocation::STATUS_UNKNOWN, AiToolInvocation::STATUS_CONFIRMED] as $toolStatus) {
            foreach ([AiConversation::STATUS_ACTIVE, AiConversation::STATUS_DELETED] as $conversationStatus) {
                $conversation = AiConversation::query()->create([
                    'user_id' => $this->user->id,
                    'channel' => 'console',
                    'status' => $conversationStatus,
                    'last_message_at' => $old,
                ]);
                $conversation->forceFill(['created_at' => $old, 'updated_at' => now()->subDays(8)])->save();
                $invocation = AiToolInvocation::query()->create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $this->user->id,
                    'tool_name' => 'power_action',
                    'risk' => 'write',
                    'status' => $toolStatus,
                    'idempotency_key' => 'prune-'.bin2hex(random_bytes(12)),
                ]);
                $records[] = [$conversation, $invocation, $conversationStatus, $toolStatus];
            }
        }
        $pruner = app(AiConversationPruner::class);
        $preview = $pruner->prune(true);
        $this->assertSame(1, $preview['archived']);
        $this->assertSame(1, $preview['purged']);
        $actual = $pruner->prune();
        $this->assertSame(1, $actual['archived']);
        $this->assertSame(1, $actual['purged']);
        foreach ($records as [$conversation, $invocation, $conversationStatus, $toolStatus]) {
            if ($toolStatus === AiToolInvocation::STATUS_CONFIRMED && $conversationStatus === AiConversation::STATUS_DELETED) {
                $this->assertNull($conversation->fresh());
                $this->assertNull($invocation->fresh());
            } else {
                $expectedStatus = $toolStatus === AiToolInvocation::STATUS_CONFIRMED ? AiConversation::STATUS_DELETED : $conversationStatus;
                $this->assertSame($expectedStatus, $conversation->fresh()->status);
                $this->assertSame($toolStatus, $invocation->fresh()->status);
            }
        }
    }

    public function test_admin_settings_never_returns_raw_api_key(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'ai-admin-'.$suffix,
            'label' => 'AI Admin',
            'permissions' => [AdminPermissions::AI_VIEW, AdminPermissions::AI_MANAGE],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'ai-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'AI Admin',
            'email' => 'ai-admin-'.$suffix.'@example.com',
            'status' => 1,
        ]);
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v2/admin/ai/settings')->assertOk();

        $apiKey = $response->json('data.api_key');
        $this->assertTrue((bool) $apiKey['has_value']);
        $this->assertSame('******', $apiKey['masked_value']);
        $this->assertStringNotContainsString('test-key', json_encode($response->json('data'), JSON_UNESCAPED_UNICODE));
    }

    /**
     * AI 的 /api/v2/{client,admin}/ai/* 路由由插件 provider 注册：
     * 库里没启用时先 install + enable，再显式激活一次，保证本进程能解析到路由。
     * install/enable/activate 三步都幂等，重复调用不会产生第二行登记。
     */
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
}
