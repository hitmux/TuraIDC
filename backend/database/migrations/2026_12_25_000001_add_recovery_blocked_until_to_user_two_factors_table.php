<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 为 user_two_factors 持久化 2FA 自助恢复冷却截止时间。
 *
 * 密码重置或手机/邮箱换绑后的 24 小时自助恢复冷却期此前只存易失 Redis，
 * Redis 驱逐或重启会导致冷却失效；持久化到 DB 后与 Redis 形成双保险（fail-closed）。
 *
 * 严格遵守只新增列与 MySQL 5.7.44 / 8.x 双兼容约束。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_two_factors') && ! Schema::hasColumn('user_two_factors', 'recovery_blocked_until')) {
            Schema::table('user_two_factors', function (Blueprint $table): void {
                $table->timestamp('recovery_blocked_until')
                    ->nullable()
                    ->after('locked_until')
                    ->comment('密码重置或联系方式变更后的 2FA 自助恢复冷却截止时间');
            });
        }
    }

    public function down(): void
    {
        // 迁移只新增，回滚应用时保留已有列与数据。
    }
};
