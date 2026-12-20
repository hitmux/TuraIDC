<?php

declare(strict_types=1);

namespace Tests\Feature;

require_once __DIR__.'/../Support/InstallsAutoRefundAddon.php';

use App\Constants\InvoiceStatus;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceSuspensionService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\InstallsAutoRefundAddon;
use Tests\TestCase;
use TuraIDC\Plugins\Addons\AutoRefund\Models\AutoRefundApplication;
use TuraIDC\Plugins\Addons\AutoRefund\Services\AutoRefundService;

/**
 * 管理端自助退款台账：结算走既有账务链路、超上限被拒、越权被拒、驳回/作废、上游连通性。
 */
class AdminAutoRefundTest extends TestCase
{
    use DatabaseTransactions;
    use InstallsAutoRefundAddon;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->installAutoRefundAddon();
        $this->user = $this->makeRefundUser();
    }

    public function test_settle_uses_the_existing_refund_chain_and_records_settled_amount(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '88.50',
            'remark' => '按管理员核算金额结算',
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', AutoRefundApplication::STATUS_SETTLED)
            ->assertJsonPath('data.settled_amount', '88.50');

        $fresh = AutoRefundApplication::query()->findOrFail($application->id);
        $this->assertSame(AutoRefundApplication::STATUS_SETTLED, (string) $fresh->status);
        $this->assertSame('88.50', (string) $fresh->settled_amount);
        $this->assertNotNull($fresh->settled_at);
        $this->assertNotNull($fresh->operator_id);
        $this->assertNull($fresh->active_service_id);

        // 钱走的是既有链路：账单出现退款单，用户余额增加
        $this->assertSame(
            1,
            (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count(),
        );
        $this->assertSame(
            '88.50',
            number_format((float) DB::table('user_accounts')->where('user_id', (int) $this->user->id)->value('cash_balance'), 2, '.', ''),
        );
        $this->assertSame('88.50', number_format((float) $this->user->fresh()->balance, 2, '.', ''));
    }

    /**
     * 结算后退订上游：钱退回去而机器继续跑，等于商家替已退款客户承担上游成本。
     */
    public function test_settle_terminates_upstream_instance_by_default(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        $suspension = Mockery::mock(ServiceSuspensionService::class);
        $suspension->shouldReceive('tryTerminateUpstream')
            ->once()
            ->withArgs(static fn ($service, $reason): bool => (int) $service->id === (int) $fixture['service']->id)
            ->andReturn(true);
        $this->app->instance(ServiceSuspensionService::class, $suspension);

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '88.50',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', AutoRefundApplication::STATUS_SETTLED);
    }

    /**
     * 上游退订失败不回滚退款：钱已到账，只在台账留 pending 标记等人补做。
     */
    public function test_settle_marks_pending_when_upstream_termination_fails(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        $suspension = Mockery::mock(ServiceSuspensionService::class);
        $suspension->shouldReceive('tryTerminateUpstream')->once()->andReturn(false);
        $this->app->instance(ServiceSuspensionService::class, $suspension);

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '88.50',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', AutoRefundApplication::STATUS_SETTLED);

        $meta = (array) (AutoRefundApplication::query()->findOrFail($application->id)->response_meta ?? []);
        $this->assertTrue((bool) ($meta['upstream_termination_pending'] ?? false));
    }

    /**
     * 关掉开关的站点（上游另有独立退订流程）不能被插件擅自销毁机器。
     */
    public function test_settle_skips_upstream_termination_when_disabled(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        $plugin = $this->installAutoRefundAddon(true, ['terminate_upstream_on_settle' => false]);

        $suspension = Mockery::mock(ServiceSuspensionService::class);
        $suspension->shouldReceive('tryTerminateUpstream')->never();
        $this->app->instance(ServiceSuspensionService::class, $suspension);

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '88.50',
        ])->assertOk();

        $this->assertSame(AutoRefundApplication::STATUS_SETTLED, (string) AutoRefundApplication::query()->findOrFail($application->id)->status);
        $this->assertNotNull($plugin->fresh());
    }

    public function test_settle_above_existing_refundable_limit_is_rejected(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '150.00',
            'remark' => '超额结算测试',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        // 账务失败 → 状态留在待审核，闸门不动
        $this->assertDatabaseHas('auto_refund_applications', [
            'id' => (int) $application->id,
            'status' => AutoRefundApplication::STATUS_PENDING_REVIEW,
            'settled_amount' => null,
            'active_service_id' => (int) $fixture['service']->id,
        ]);
    }

    public function test_admin_without_permission_cannot_list_or_settle(): void
    {
        $fixture = $this->makeRefundService($this->user);
        $application = $this->makePendingApplication($fixture['service']->id, '100.00');

        Sanctum::actingAs($this->makeAdmin([AdminPermissions::DASHBOARD_VIEW]));

        $this->getJson('/api/v2/admin/auto-refund/applications')
            ->assertStatus(403)
            ->assertJsonPath('code', 40300);

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '10.00',
        ])->assertStatus(403);

        $this->assertDatabaseHas('auto_refund_applications', [
            'id' => (int) $application->id,
            'status' => AutoRefundApplication::STATUS_PENDING_REVIEW,
        ]);
    }

    public function test_reject_and_close_release_the_gate(): void
    {
        $fixture = $this->makeRefundService($this->user);
        $pending = $this->makePendingApplication($fixture['service']->id, '10.00');

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$pending->id.'/reject', [
            'remark' => '上游已驳回',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', AutoRefundApplication::STATUS_REJECTED);

        $this->assertDatabaseHas('auto_refund_applications', [
            'id' => (int) $pending->id,
            'active_service_id' => null,
        ]);

        $secondService = $this->makeRefundService($this->user);
        $uncertain = AutoRefundApplication::query()->create([
            'application_no' => 'ARUNCERT01',
            'user_id' => (int) $this->user->id,
            'service_id' => (int) $secondService['service']->id,
            'upstream_product_id' => '9999',
            'status' => AutoRefundApplication::STATUS_UNCERTAIN,
            'active_service_id' => (int) $secondService['service']->id,
            'reason' => '超时留下的结果未知',
            'estimated_amount' => '10.00',
        ]);

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$uncertain->id.'/close', [
            'remark' => '上游核实未建单，作废',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', AutoRefundApplication::STATUS_CLOSED);

        $this->assertDatabaseHas('auto_refund_applications', [
            'id' => (int) $uncertain->id,
            'active_service_id' => null,
        ]);
    }

    public function test_upstream_connectivity_test_reports_host_count_and_never_leaks_api_key(): void
    {
        Http::fake(function () {
            return Http::response(
                ['code' => 200, 'msg' => 'ok', 'trace_id' => 'ADMIN-TRACE', 'data' => [['hostid' => '1'], ['hostid' => '2']]],
                200,
                ['Date' => gmdate('D, d M Y H:i:s').' GMT'],
            );
        });

        Sanctum::actingAs($this->makeAdmin([AdminPermissions::INTEGRATION_PLUGIN_TEST]));

        $response = $this->postJson('/api/v2/admin/auto-refund/upstream/test')
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.host_count', 2);

        $this->assertIsInt($response->json('data.skew_seconds'));
        $this->assertStringNotContainsString(self::TEST_API_KEY, (string) $response->getContent());
    }

    public function test_admin_list_filters_by_status(): void
    {
        $fixture = $this->makeRefundService($this->user);
        $pending = $this->makePendingApplication($fixture['service']->id, '10.00');

        Sanctum::actingAs($this->makeAdmin([AdminPermissions::INVOICE_LIST]));

        $response = $this->getJson('/api/v2/admin/auto-refund/applications?status=pending_review')
            ->assertOk()
            ->assertJsonPath('data.total', 1);

        $this->assertSame((int) $pending->id, $response->json('data.list.0.id'));
        $this->assertSame($this->user->email, $response->json('data.list.0.user_email'));

        // 第二阶段新增字段：类型/通道的中文标签、工单号、策略快照都要出现在台账里
        $this->assertSame('插件间对接', $response->json('data.list.0.refund_type_label'));
        $this->assertSame('上游接口', $response->json('data.list.0.channel_label'));
        $this->assertNull($response->json('data.list.0.ticket_id'));
        $this->assertNull($response->json('data.list.0.upstream_ticket_id'));
        $this->assertIsArray($response->json('data.list.0.policy_snapshot'));
    }

    public function test_settle_claims_settling_before_refund_and_prevents_concurrent_or_duplicate_partial_settle(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '60.00');
        $application->forceFill([
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
        ])->save();

        $admin = $this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]);
        Sanctum::actingAs($admin);

        // 先模拟应用处于 STATUS_SETTLING，验证无法再次触发结算
        $application->forceFill(['status' => AutoRefundApplication::STATUS_SETTLING])->save();

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '60.00',
            'remark' => '并发重复结算测试',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(0, (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count());

        // 恢复 PENDING_REVIEW，验证首次部分退款成功
        $application->forceFill(['status' => AutoRefundApplication::STATUS_PENDING_REVIEW])->save();

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '40.00',
            'remark' => '部分退款测试',
        ])->assertOk();

        $this->assertSame(AutoRefundApplication::STATUS_SETTLED, (string) $application->fresh()->status);
        $this->assertSame(1, (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count());
    }

    public function test_settle_keeps_settling_status_and_logs_critical_when_phase2_db_write_fails(): void
    {
        Log::spy();

        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '50.00');
        $application->forceFill([
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
        ])->save();

        $admin = $this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]);

        // 二阶段写库前触发保存异常，模拟落库失败：退款已成功但申请单必须停在 STATUS_SETTLING，绝不能回退 PENDING_REVIEW
        $thrown = false;
        AutoRefundApplication::saving(function (AutoRefundApplication $model) use (&$thrown): void {
            if ($model->isDirty('status') && (string) $model->status === AutoRefundApplication::STATUS_SETTLED) {
                $thrown = true;
                throw new \RuntimeException('模拟二阶段持久化失败');
            }
        });

        try {
            app(AutoRefundService::class)->settle($admin, (int) $application->id, '50.00', '二阶段异常测试');
            $this->fail('应当捕获模拟的二阶段持久化失败');
        } catch (\RuntimeException $exception) {
            $this->assertSame('模拟二阶段持久化失败', $exception->getMessage());
        } finally {
            AutoRefundApplication::flushEventListeners();
        }

        $this->assertTrue($thrown);
        $this->assertSame(AutoRefundApplication::STATUS_SETTLING, (string) $application->fresh()->status);
        $this->assertSame(1, (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count());
        Log::shouldHaveReceived('critical')->atLeast()->once();
        $this->artisan('auto-refund:recover-settlements', ['application_id' => $application->id])->assertSuccessful();
        $this->assertSame(AutoRefundApplication::STATUS_SETTLING, (string) $application->fresh()->status);
        $this->artisan('auto-refund:recover-settlements', ['application_id' => $application->id, '--apply' => true])->assertSuccessful();
        $this->assertSame(AutoRefundApplication::STATUS_SETTLED, (string) $application->fresh()->status);
        $this->assertSame('50.00', (string) $application->fresh()->settled_amount);
        $this->assertSame(1, (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count());
    }

    public function test_settle_rolls_back_to_pending_review_when_invoice_already_has_unresolved_original_refund(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $payment = $fixture['payment'];
        $this->assertNotNull($payment);

        $payment->forceFill([
            'callback_raw' => [
                'source' => 'auto_refund_test',
                'original_refund' => [
                    'state' => 'processing',
                    'claim_id' => 'preexisting-claim-01',
                    'request_no' => 'REQ-PREEXISTING-01',
                    'claimed_at' => now()->subMinute()->toIso8601String(),
                    'lease_expires_at' => now()->addMinutes(4)->toIso8601String(),
                ],
            ],
        ])->save();

        $application = $this->makePendingApplication($fixture['service']->id, '100.00');
        $application->forceFill([
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
        ])->save();

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '100.00',
            'remark' => '已有在途原路退款阻断测试',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $fresh = AutoRefundApplication::query()->findOrFail($application->id);
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $fresh->status);
        $this->assertSame(0, (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count());
    }

    public function test_recover_settlements_rolls_back_settling_when_no_refund_started_and_preserves_upstream_flag(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '80.00');
        $idempotencyKey = sprintf('auto_refund:settle:%d:%s', (int) $application->id, '80.00');

        // 模拟一阶段推进至 STATUS_SETTLING 且上游实例已销毁，但在动账前进程硬中断
        $application->forceFill([
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
            'status' => AutoRefundApplication::STATUS_SETTLING,
            'response_meta' => [
                'settle_claim' => [
                    'idempotency_key' => $idempotencyKey,
                    'operator_id' => 0,
                    'invoice_id' => (int) $fixture['invoice']->id,
                    'refund_method' => 'balance',
                    'amount' => '80.00',
                    'claimed_at' => now()->subMinutes(5)->toDateTimeString(),
                    'upstream_terminated' => true,
                ],
            ],
        ])->save();

        // dry-run 报告 no_refund_started 且不改状态
        $dryRows = app(AutoRefundService::class)->recoverSettlements((int) $application->id, false);
        $this->assertCount(1, $dryRows);
        $this->assertSame('no_refund_started', $dryRows[0]['state']);
        $this->assertSame(AutoRefundApplication::STATUS_SETTLING, (string) $application->fresh()->status);

        // --apply 安全退回 STATUS_PENDING_REVIEW 并保留 settle_claim.upstream_terminated 标记
        $this->artisan('auto-refund:recover-settlements', [
            'application_id' => $application->id,
            '--apply' => true,
        ])->assertSuccessful();

        $recovered = $application->fresh();
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $recovered->status);
        $this->assertTrue((bool) data_get($recovered->response_meta, 'settle_claim.upstream_terminated'));
        $this->assertSame('no_refund_started', data_get($recovered->response_meta, 'settle_recovery.state'));
    }

    public function test_settle_rejects_when_manual_partial_refund_occurred_after_application_snapshot(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $application = $this->makePendingApplication($fixture['service']->id, '80.00');
        $application->forceFill([
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
            'policy_snapshot' => [
                'resolved' => [
                    'amount' => '80.00',
                    'base_amount' => '100.00',
                    'completed_refund_amount' => '0.00',
                ],
            ],
        ])->save();

        // 模拟待审核期间财务在账单页手工先行部分退款 20 元
        Refund::query()->create([
            'refund_no' => Refund::generateRefundNo(),
            'user_id' => (int) $this->user->id,
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
            'amount' => '20.00',
            'refund_method' => 'balance',
            'status' => Refund::STATUS_COMPLETED,
            'reason' => '财务先行部分退款',
            'refunded_at' => now(),
        ]);
        $fixture['invoice']->forceFill(['status' => InvoiceStatus::PARTIALLY_REFUNDED])->save();

        Sanctum::actingAs($this->makeAdmin([
            AdminPermissions::INVOICE_LIST,
            AdminPermissions::INVOICE_MANAGE,
        ]));

        // 管理员按原估额 80 元结算必须被拦截，避免叠加退满 100 元击穿折算规则
        $this->postJson('/api/v2/admin/auto-refund/applications/'.$application->id.'/settle', [
            'amount' => '80.00',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $application->fresh()->status);
        $this->assertSame(1, (int) DB::table('refunds')->where('invoice_id', (int) $fixture['invoice']->id)->count());
    }

    public function test_recover_settlements_handles_partially_refunded_gateway_failure_and_blocks_on_other_inflight_trace(): void
    {
        $fixture = $this->makeRefundService($this->user, ['amount' => '100.00']);
        $fixture['invoice']->forceFill(['status' => InvoiceStatus::PARTIALLY_REFUNDED])->save();
        $application = $this->makePendingApplication($fixture['service']->id, '60.00');
        $idempotencyKey = sprintf('auto_refund:settle:%d:%s', (int) $application->id, '60.00');

        $fixture['payment']->forceFill([
            'callback_raw' => [
                'original_refund' => [
                    'state' => 'failed',
                    'requested_by' => ['trace_id' => $idempotencyKey],
                    'resolution' => ['outcome' => 'failed'],
                ],
            ],
        ])->save();

        // 同一账单存在另一笔携带非空 trace_id 的在途原路退款时，必须保持 unconfirmed 不得误回退
        $otherPayment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $this->user->id,
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
            'gateway_key' => 'alipay',
            'amount' => '40.00',
            'status' => 1,
            'callback_raw' => [
                'original_refund' => [
                    'state' => 'processing',
                    'requested_by' => ['trace_id' => 'manual-finance-refund-99'],
                ],
            ],
        ]);

        $application->forceFill([
            'order_id' => (int) $fixture['order']->id,
            'invoice_id' => (int) $fixture['invoice']->id,
            'status' => AutoRefundApplication::STATUS_SETTLING,
            'response_meta' => [
                'settle_claim' => [
                    'idempotency_key' => $idempotencyKey,
                    'operator_id' => 0,
                    'invoice_id' => (int) $fixture['invoice']->id,
                    'refund_method' => 'original',
                    'amount' => '60.00',
                    'claimed_at' => now()->subMinutes(5)->toDateTimeString(),
                ],
            ],
        ])->save();

        $blockedRows = app(AutoRefundService::class)->recoverSettlements((int) $application->id, false);
        $this->assertSame('unconfirmed', $blockedRows[0]['state']);

        // 另一笔在途退款落终态后，PARTIALLY_REFUNDED 账单上的 gateway_failed 可安全收口回 PENDING_REVIEW
        $otherPayment->forceFill([
            'callback_raw' => [
                'original_refund' => [
                    'state' => 'completed',
                    'requested_by' => ['trace_id' => 'manual-finance-refund-99'],
                ],
            ],
        ])->save();

        $rows = app(AutoRefundService::class)->recoverSettlements((int) $application->id, true);
        $this->assertSame('gateway_failed', $rows[0]['state']);
        $this->assertSame(AutoRefundApplication::STATUS_PENDING_REVIEW, (string) $application->fresh()->status);
    }

    /**
     * 造一条「上游已受理、等待审核」的台账行（不必真的调上游）。
     */
    private function makePendingApplication(int $serviceId, string $estimatedAmount): AutoRefundApplication
    {
        return AutoRefundApplication::query()->create([
            'application_no' => 'AR'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $this->user->id,
            'service_id' => $serviceId,
            'upstream_product_id' => '9100',
            'status' => AutoRefundApplication::STATUS_PENDING_REVIEW,
            'refund_type' => 'bridge',
            'channel' => AutoRefundApplication::CHANNEL_BRIDGE,
            'active_service_id' => $serviceId,
            'reason' => '管理端测试',
            'estimated_amount' => $estimatedAmount,
            'submitted_at' => now(),
            'trace_id' => 'TRACE-PENDING',
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function makeAdmin(array $permissions): AdminUser
    {
        $suffix = bin2hex(random_bytes(4));

        $role = Role::query()->create([
            'name' => 'auto-refund-role-'.$suffix,
            'label' => 'Auto Refund Role',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'auto-refund-admin-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'AR Admin',
            'email' => 'auto-refund-admin-'.$suffix.'@example.com',
            'status' => 1,
        ]);
    }
}
