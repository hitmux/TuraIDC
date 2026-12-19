<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 审计性能与数据完整性补充索引（全量幂等守卫，兼容 MySQL 5.7.44 与 8.x）。
     *
     * 索引键长核算（utf8mb4 最坏 4B/字符，MySQL 5.7 单键上限 767B）：
     * - referral_rewards(invoice_id): bigint = 8B
     * - api_key_usage_logs(api_key_id, created_at): bigint + timestamp = 12B
     * - api_key_usage_logs(channel, user_id, created_at): varchar(20)*4 + bigint + timestamp = 92B
     * - orders(status, updated_at): tinyint + timestamp = 6B
     * - tickets(created_at): timestamp = 5B
     * - ticket_replies(is_staff, created_at): tinyint + timestamp = 5B
     *
     * @var list<array{table: string, columns: list<string>, name: string}>
     */
    private const INDEXES = [
        [
            'table' => 'api_key_usage_logs',
            'columns' => ['api_key_id', 'created_at'],
            'name' => 'api_key_usage_logs_api_key_created_at_idx',
        ],
        [
            'table' => 'api_key_usage_logs',
            'columns' => ['channel', 'user_id', 'created_at'],
            'name' => 'api_key_usage_logs_channel_user_created_at_idx',
        ],
        [
            'table' => 'orders',
            'columns' => ['status', 'updated_at'],
            'name' => 'orders_status_updated_at_idx',
        ],
        [
            'table' => 'tickets',
            'columns' => ['created_at'],
            'name' => 'tickets_created_at_idx',
        ],
        [
            'table' => 'ticket_replies',
            'columns' => ['is_staff', 'created_at'],
            'name' => 'ticket_replies_is_staff_created_at_idx',
        ],
    ];

    public function up(): void
    {
        $this->ensureReferralRewardsInvoiceUniqueIndex();

        foreach (self::INDEXES as $definition) {
            $table = $definition['table'];
            $columns = $definition['columns'];
            $indexName = $definition['name'];

            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                continue;
            }

            if (Schema::hasIndex($table, $indexName) || Schema::hasIndex($table, $columns)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $indexName): void {
                $blueprint->index($columns, $indexName);
            });
        }
    }

    /**
     * 遵循数据库只增不删约束：回滚不删索引。
     */
    public function down(): void {}

    private function ensureReferralRewardsInvoiceUniqueIndex(): void
    {
        if (! Schema::hasTable('referral_rewards') || ! Schema::hasColumn('referral_rewards', 'invoice_id')) {
            return;
        }

        if (Schema::hasIndex('referral_rewards', 'referral_rewards_invoice_id_unique')
            || Schema::hasIndex('referral_rewards', ['invoice_id'], 'unique')) {
            return;
        }

        $hasDuplicateInvoiceIds = DB::table('referral_rewards')
            ->whereNotNull('invoice_id')
            ->select('invoice_id')
            ->groupBy('invoice_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateInvoiceIds) {
            Log::warning('[migration] referral_rewards 表存在重复非空 invoice_id，已跳过唯一索引 referral_rewards_invoice_id_unique');

            if (! Schema::hasIndex('referral_rewards', 'referral_rewards_invoice_id_idx')
                && ! Schema::hasIndex('referral_rewards', ['invoice_id'])) {
                Schema::table('referral_rewards', function (Blueprint $table): void {
                    $table->index('invoice_id', 'referral_rewards_invoice_id_idx');
                });
            }

            return;
        }

        Schema::table('referral_rewards', function (Blueprint $table): void {
            $table->unique('invoice_id', 'referral_rewards_invoice_id_unique');
        });
    }
};
