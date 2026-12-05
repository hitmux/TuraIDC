<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'canonical_email')) {
            Schema::table('users', function (Blueprint $table): void {
                // 兼容 MySQL 5.7 utf8mb4 索引键长度上限（191 字符）
                $table->string('canonical_email', 191)->nullable()->after('email');
                $table->index('canonical_email', 'users_canonical_email_index');
            });
        }

        if (! Schema::hasTable('security_email_blocks')) {
            Schema::create('security_email_blocks', function (Blueprint $table): void {
                $table->id();
                $table->string('match_type', 24)->default('canonical')->comment('匹配类型：exact / canonical / domain');
                $table->string('pattern', 191)->comment('归一化后的邮箱或域名');
                $table->char('pattern_hash', 64)->comment('match_type|pattern 的 SHA-256 摘要，用作唯一键');
                $table->string('source', 32)->default('manual')->comment('来源：manual / feed / auto');
                $table->string('reason', 255)->default('');
                $table->tinyInteger('status')->default(1)->comment('1=启用, 0=停用');
                // MySQL 5.7 首个 timestamp 列显式可空，避免隐式 ON UPDATE CURRENT_TIMESTAMP
                $table->timestamp('expires_at')->nullable();
                $table->unsignedBigInteger('hit_count')->default(0);
                $table->timestamp('last_hit_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique('pattern_hash', 'security_email_blocks_pattern_hash_unique');
                $table->index(['status', 'match_type'], 'security_email_blocks_status_type_index');
                $table->index('expires_at', 'security_email_blocks_expires_at_index');
            });
        }

        if (! Schema::hasTable('security_ip_blocks')) {
            Schema::create('security_ip_blocks', function (Blueprint $table): void {
                $table->id();
                $table->string('match_type', 16)->default('ip')->comment('匹配类型：ip / cidr');
                $table->string('target', 64)->comment('规范化 IP 或 CIDR');
                $table->char('target_hash', 64)->comment('match_type|target 的 SHA-256 摘要，用作唯一键');
                $table->string('source', 32)->default('manual')->comment('来源：manual / waf / login_risk / email_ban / feed');
                $table->string('reason', 255)->default('');
                $table->tinyInteger('status')->default(1)->comment('1=启用, 0=停用');
                // MySQL 5.7 首个 timestamp 列显式可空，避免隐式 ON UPDATE CURRENT_TIMESTAMP
                $table->timestamp('expires_at')->nullable();
                $table->unsignedBigInteger('hit_count')->default(0);
                $table->timestamp('last_hit_at')->nullable();
                $table->timestamp('edge_synced_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique('target_hash', 'security_ip_blocks_target_hash_unique');
                $table->index(['status', 'match_type'], 'security_ip_blocks_status_type_index');
                $table->index('expires_at', 'security_ip_blocks_expires_at_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('security_ip_blocks');
        Schema::dropIfExists('security_email_blocks');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'canonical_email')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex('users_canonical_email_index');
                $table->dropColumn('canonical_email');
            });
        }
    }
};
