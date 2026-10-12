<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consumed_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('message_id');
            $table->string('consumer', 160);
            $table->timestampTz('processed_at');

            // Garantiza que un consumidor aplica cada mensaje una sola vez.
            $table->unique(['message_id', 'consumer']);
            $table->index('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consumed_messages');
    }
};
