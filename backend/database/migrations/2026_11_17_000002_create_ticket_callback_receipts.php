<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ticket_callback_receipts')) {
            return;
        }

        Schema::create('ticket_callback_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('binding_id')->constrained('ticket_upstream_bindings')->restrictOnDelete();
            $table->foreignId('reply_id')->nullable()->constrained('ticket_replies')->restrictOnDelete();
            $table->string('nonce_key', 64)->unique();
            $table->string('payload_hash', 64);
            $table->string('event_key', 64)->index();
            $table->string('event_hash', 64);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void {}
};
