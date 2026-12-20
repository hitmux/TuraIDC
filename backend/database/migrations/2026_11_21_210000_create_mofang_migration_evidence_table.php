<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mofang_migration_evidence')) {
            return;
        }

        Schema::create('mofang_migration_evidence', function (Blueprint $table) {
            $table->string('source_table', 64);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('legacy_invoice_id')->nullable()->index();
            $table->unsignedBigInteger('legacy_user_id')->nullable();
            $table->json('payload');
            $table->primary(['source_table', 'source_id']);
        });
    }

    public function down(): void
    {
        // 历史账务证据与关联保留在库中。
    }
};
