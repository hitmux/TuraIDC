<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('security_ip_blocks') && ! Schema::hasColumn('security_ip_blocks', 'edge_sync_generation')) {
            Schema::table('security_ip_blocks', function (Blueprint $table): void {
                $table->uuid('edge_sync_generation')->nullable();
            });
        }
    }

    public function down(): void
    {
        // 回滚应用时保留原同步授权记录。
    }
};
