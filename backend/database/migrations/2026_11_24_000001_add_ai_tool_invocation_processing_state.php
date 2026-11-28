<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_tool_invocations')) {
            return;
        }

        if (! Schema::hasColumn('ai_tool_invocations', 'processing_started_at')) {
            Schema::table('ai_tool_invocations', function (Blueprint $table): void {
                $table->timestamp('processing_started_at')->nullable()->after('confirmed_at');
            });
        }
        if (! Schema::hasColumn('ai_tool_invocations', 'lease_expires_at')) {
            Schema::table('ai_tool_invocations', function (Blueprint $table): void {
                $table->timestamp('lease_expires_at')->nullable()->after('processing_started_at');
            });
        }
        if (! Schema::hasIndex('ai_tool_invocations', 'ai_tool_invocations_processing_lease_index')) {
            Schema::table('ai_tool_invocations', function (Blueprint $table): void {
                $table->index(['status', 'lease_expires_at'], 'ai_tool_invocations_processing_lease_index');
            });
        }
    }

    public function down(): void
    {
        // 回滚仅恢复应用代码；保留新增字段和索引，避免破坏调用审计与未知结果记录。
    }
};
