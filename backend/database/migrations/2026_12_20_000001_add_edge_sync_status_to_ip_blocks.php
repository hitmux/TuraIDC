<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('security_ip_blocks') && ! Schema::hasColumn('security_ip_blocks', 'edge_sync_status')) {
            Schema::table('security_ip_blocks', function (Blueprint $table): void {
                // 按边缘目标分别记录同步状态，避免双边缘开启时单边成功覆盖另一边失败。
                $table->json('edge_sync_status')->nullable();
            });
        }
    }

    public function down(): void
    {
        // 迁移只新增，回滚应用时保留已有列与数据。
    }
};
