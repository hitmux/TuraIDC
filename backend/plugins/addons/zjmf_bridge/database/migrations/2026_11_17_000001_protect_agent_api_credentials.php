<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 结构与逐行迁移可安全重跑，避免密钥或进程中断后卡在已添加列的半迁移状态。
        Schema::table('agent_applications', function (Blueprint $table): void {
            if (! Schema::hasColumn('agent_applications', 'api_key_ciphertext')) {
                $table->text('api_key_ciphertext')->nullable();
            }
            if (! Schema::hasColumn('agent_applications', 'api_key_hash')) {
                $table->string('api_key_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('agent_applications', 'api_access_version')) {
                $table->unsignedInteger('api_access_version')->default(0);
            }
        });
        if (! Schema::hasIndex('agent_applications', 'agent_applications_api_key_hash_index')) {
            Schema::table('agent_applications', fn (Blueprint $table) => $table->index('api_key_hash'));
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
