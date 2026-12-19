<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            if (! Schema::hasColumn('users', 'api_access_status')) {
                Schema::table('users', function (Blueprint $table): void {
                    // 存量自助授权不自动批准；发布前必须盘点并由管理员重新审核。
                    $table->string('api_access_status', 20)->default('none');
                });
            }
            if (! Schema::hasColumn('users', 'api_access_version')) {
                Schema::table('users', function (Blueprint $table): void {
                    $table->unsignedInteger('api_access_version')->default(0);
                });
            }
            if (! Schema::hasColumn('users', 'api_access_reason')) {
                Schema::table('users', function (Blueprint $table): void {
                    $table->text('api_access_reason')->nullable();
                });
            }
            if (! Schema::hasColumn('users', 'api_access_requested_at')) {
                Schema::table('users', function (Blueprint $table): void {
                    $table->timestamp('api_access_requested_at')->nullable();
                });
            }
            if (! Schema::hasColumn('users', 'api_access_reviewed_by')) {
                Schema::table('users', function (Blueprint $table): void {
                    $table->unsignedBigInteger('api_access_reviewed_by')->nullable()->comment('管理员审批审计快照');
                });
            }
            if (! Schema::hasColumn('users', 'api_access_reviewed_at')) {
                Schema::table('users', function (Blueprint $table): void {
                    $table->timestamp('api_access_reviewed_at')->nullable();
                });
            }
        }

        if (Schema::hasTable('api_keys') && ! Schema::hasColumn('api_keys', 'api_access_version')) {
            Schema::table('api_keys', function (Blueprint $table): void {
                $table->unsignedInteger('api_access_version')->default(0);
            });
        }
    }

    public function down(): void
    {
        // 按项目约束保留新增结构，回滚通过停用功能完成。
    }
};
