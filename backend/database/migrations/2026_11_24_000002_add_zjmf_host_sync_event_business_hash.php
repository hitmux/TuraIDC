<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('zjmf_host_sync_events') || Schema::hasColumn('zjmf_host_sync_events', 'business_hash')) {
            return;
        }

        Schema::table('zjmf_host_sync_events', function (Blueprint $table): void {
            // 旧记录没有原始载荷，不能从当前服务状态猜测历史摘要。
            $table->string('business_hash', 64)->nullable()->after('payload_hash');
        });
    }

    public function down(): void
    {
        // 保留事件摘要，回滚应用不得删除已形成的重放审计数据。
    }
};
