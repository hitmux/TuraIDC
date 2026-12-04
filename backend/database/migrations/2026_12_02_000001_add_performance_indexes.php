<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<array{table: string, columns: list<string>, name: string}>
     */
    private const INDEXES = [
        [
            'table' => 'api_key_usage_logs',
            'columns' => ['channel', 'created_at'],
            'name' => 'api_key_usage_logs_channel_created_at_idx',
        ],
        [
            'table' => 'integration_plugins',
            'columns' => ['status'],
            'name' => 'integration_plugins_status_idx',
        ],
        [
            'table' => 'jobs',
            'columns' => ['queue', 'reserved_at', 'available_at'],
            'name' => 'jobs_queue_reserved_available_idx',
        ],
        [
            'table' => 'activity_logs',
            'columns' => ['module', 'created_at'],
            'name' => 'activity_logs_module_created_at_idx',
        ],
        [
            'table' => 'activity_logs',
            'columns' => ['actor_type', 'actor_id', 'created_at'],
            'name' => 'activity_logs_actor_created_at_idx',
        ],
        [
            'table' => 'invoices',
            'columns' => ['created_at'],
            'name' => 'invoices_created_at_idx',
        ],
        [
            'table' => 'users',
            'columns' => ['agent_group_id'],
            'name' => 'users_agent_group_id_idx',
        ],
        [
            'table' => 'products',
            'columns' => ['product_discount_group_id'],
            'name' => 'products_discount_group_id_idx',
        ],
        [
            'table' => 'ticket_replies',
            'columns' => ['user_id'],
            'name' => 'ticket_replies_user_id_idx',
        ],
    ];

    public function up(): void
    {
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

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES) as $definition) {
            $table = $definition['table'];
            $indexName = $definition['name'];

            if (! Schema::hasTable($table) || ! Schema::hasIndex($table, $indexName)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($indexName): void {
                $blueprint->dropIndex($indexName);
            });
        }
    }
};
