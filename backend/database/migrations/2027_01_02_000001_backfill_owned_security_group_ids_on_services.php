<?php

declare(strict_types=1);

use App\Services\ClientServiceConsole\SecurityGroupOwnershipBackfillService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(SecurityGroupOwnershipBackfillService::class)->backfill();
    }

    public function down(): void
    {
        // 保留已回填的安全组归属 ID，避免误清除升级后新创建的安全组绑定记录。
    }
};
