<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_applications')) {
            Schema::create('agent_applications', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('contact_name', 50)->default('')->comment('联系人');
                $table->string('contact_phone', 30)->default('')->comment('联系手机');
                $table->string('contact_qq', 30)->default('')->comment('QQ号');
                $table->string('company_name', 120)->default('')->comment('公司名称');
                $table->string('reason', 500)->default('')->comment('申请说明');
                $table->string('status', 20)->default('pending')->comment('状态: pending/approved/rejected');
                $table->string('api_key', 64)->nullable()->comment('API密钥');
                $table->string('admin_note', 500)->default('')->comment('管理员备注');
                $table->timestamps();

                $table->index('status', 'agent_applications_status_index');
                if (Schema::hasTable('users')) {
                    $table->foreign('user_id', 'agent_applications_user_id_foreign')
                        ->references('id')
                        ->on('users')
                        ->onDelete('cascade');
                } else {
                    $table->index('user_id', 'agent_applications_user_id_foreign');
                }
            });
        }

        // 结构与逐行迁移可安全重跑，避免密钥或进程中断后卡在已添加列的半迁移状态。
        if (! Schema::hasColumn('agent_applications', 'api_key_ciphertext')) {
            Schema::table('agent_applications', function (Blueprint $table): void {
                $table->text('api_key_ciphertext')->nullable();
            });
        }
        if (! Schema::hasColumn('agent_applications', 'api_key_hash')) {
            Schema::table('agent_applications', function (Blueprint $table): void {
                $table->string('api_key_hash', 64)->nullable();
            });
        }
        if (! Schema::hasColumn('agent_applications', 'api_access_version')) {
            Schema::table('agent_applications', function (Blueprint $table): void {
                $table->unsignedInteger('api_access_version')->default(0);
            });
        }
        if (! Schema::hasIndex('agent_applications', 'agent_applications_api_key_hash_index')
            && ! Schema::hasIndex('agent_applications', ['api_key_hash'])) {
            Schema::table('agent_applications', function (Blueprint $table): void {
                $table->index('api_key_hash', 'agent_applications_api_key_hash_index');
            });
        }

        if (! Schema::hasColumn('agent_applications', 'api_key')) {
            return;
        }

        DB::table('agent_applications')->whereNotNull('api_key')->where('api_key', '<>', '')
            ->orderBy('id')->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row): void {
                        $current = DB::table('agent_applications')->where('id', $row->id)->lockForUpdate()->first();
                        if ($current === null || $current->api_key === null || $current->api_key === '') {
                            return;
                        }
                        // 加密失败即中断，保留该行原值；不自动批准旧授权，也不覆盖并发轮换。
                        $key = (string) $current->api_key;
                        DB::table('agent_applications')->where('id', $row->id)->update([
                            'api_key_ciphertext' => Crypt::encryptString($key),
                            'api_key_hash' => hash('sha256', $key),
                            'api_key' => null,
                        ]);
                    });
                }
            });
    }

    public function down(): void {}
};
