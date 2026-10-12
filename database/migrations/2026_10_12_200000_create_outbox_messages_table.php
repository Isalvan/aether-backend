<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table): void {
            // El identificador de la fila es también el identificador del evento.
            $table->uuid('id')->primary();
            $table->string('event_name', 160);
            $table->smallInteger('event_version');
            $table->string('producer', 60);
            $table->string('aggregate_type', 120);
            $table->uuid('aggregate_id');
            $table->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->uuid('correlation_id');
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('occurred_at');
            $table->timestampTz('available_at');
            $table->timestampTz('published_at')->nullable();
            $table->integer('attempts')->default(0);
            $table->text('last_error')->nullable();

            $table->index(['event_name', 'occurred_at']);
            $table->index('published_at');
            $table->index('user_id');
        });

        DB::statement('ALTER TABLE outbox_messages ADD CONSTRAINT outbox_messages_event_version_check CHECK (event_version > 0)');
        DB::statement('ALTER TABLE outbox_messages ADD CONSTRAINT outbox_messages_attempts_check CHECK (attempts >= 0)');
        DB::statement('CREATE INDEX outbox_messages_pending_index ON outbox_messages (available_at, occurred_at) WHERE published_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_messages');
    }
};
