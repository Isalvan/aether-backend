<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('application_id')->nullable()->constrained('applications')->restrictOnDelete();
            $table->string('type', 100);
            $table->string('title', 200);
            $table->text('body');
            $table->text('action_url')->nullable();
            $table->jsonb('context')->default('{}');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at');
            $table->timestampTz('expires_at')->nullable();

            $table->index('application_id');
        });

        DB::statement('CREATE INDEX notifications_inbox_index ON notifications (user_id, read_at, created_at DESC)');
        DB::statement('CREATE INDEX notifications_expires_at_index ON notifications (expires_at) WHERE expires_at IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
