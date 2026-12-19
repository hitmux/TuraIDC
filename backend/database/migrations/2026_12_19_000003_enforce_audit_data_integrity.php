<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $needsInvoiceIndex = Schema::hasColumn('referral_rewards', 'invoice_id')
            && ! Schema::hasIndex('referral_rewards', ['invoice_id'], 'unique');
        $needsUsageIndex = Schema::hasColumns('api_key_usage_logs', ['channel', 'created_at'])
            && ! Schema::hasIndex('api_key_usage_logs', ['channel', 'created_at']);
        $needsCustomerGroupForeign = Schema::hasColumn('users', 'customer_group_id')
            && Schema::hasColumn('customer_groups', 'id')
            && ! $this->hasCustomerGroupForeign();

        // 先只读核对存量数据，再执行会隐式提交的 MySQL DDL。
        if ($needsInvoiceIndex) {
            $this->assertUniqueInvoiceRewards();
        }

        if ($needsCustomerGroupForeign) {
            $orphanCount = DB::table('users')
                ->leftJoin('customer_groups', 'customer_groups.id', '=', 'users.customer_group_id')
                ->whereNotNull('users.customer_group_id')
                ->whereNull('customer_groups.id')
                ->count();

            if ($orphanCount > 0) {
                throw new RuntimeException("客户组外键迁移中止：有 {$orphanCount} 个用户引用不存在的客户组，请核对存量数据后重试。");
            }
        }

        if ($needsInvoiceIndex) {
            Schema::table('referral_rewards', static function (Blueprint $table): void {
                $table->unique('invoice_id', 'referral_rewards_invoice_id_unique');
            });
        }

        if ($needsUsageIndex) {
            Schema::table('api_key_usage_logs', static function (Blueprint $table): void {
                $table->index(['channel', 'created_at'], 'api_key_usage_logs_channel_created_at_idx');
            });
        }

        if ($needsCustomerGroupForeign) {
            if (! Schema::hasIndex('users', ['customer_group_id'])) {
                Schema::table('users', static function (Blueprint $table): void {
                    $table->index('customer_group_id', 'users_customer_group_id_idx');
                });
            }

            Schema::table('users', static function (Blueprint $table): void {
                $table->foreign('customer_group_id')->references('id')->on('customer_groups')->nullOnDelete();
            });
        }
    }

    public function down(): void {}

    private function assertUniqueInvoiceRewards(): void
    {
        $duplicates = DB::table('referral_rewards')
            ->select('invoice_id')
            ->whereNotNull('invoice_id')
            ->groupBy('invoice_id')
            ->havingRaw('COUNT(*) > 1');
        $duplicateInvoiceCount = DB::query()->fromSub($duplicates, 'duplicate_invoice_ids')->count();

        if ($duplicateInvoiceCount > 0) {
            throw new RuntimeException("返利唯一约束迁移中止：有 {$duplicateInvoiceCount} 个账单关联多条返利，请核对存量数据后重试。");
        }
    }

    private function hasCustomerGroupForeign(): bool
    {
        foreach (Schema::getForeignKeys('users') as $foreignKey) {
            if ($foreignKey['columns'] !== ['customer_group_id']) {
                continue;
            }

            if ($foreignKey['foreign_table'] !== DB::connection()->getTablePrefix().'customer_groups'
                || $foreignKey['foreign_columns'] !== ['id']
                || $foreignKey['on_delete'] !== 'set null') {
                throw new RuntimeException('客户组外键迁移中止：现有约束与客户组删除后置空的规则冲突，请核对库表结构后重试。');
            }

            return true;
        }

        return false;
    }
};
