<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_type');
            $table->string('action');
            $table->string('target_type')->nullable();
            $table->uuid('target_id')->nullable();
            $table->string('result')->default('success');
            $table->jsonb('metadata')->default('{}');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['action', 'created_at']);
            $table->index(['target_type', 'target_id']);
            $table->index('actor_user_id');
            $table->index('created_at');
        });

        DB::statement("ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_actor_type_check CHECK (actor_type IN ('user', 'system'))");
        DB::statement("ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_result_check CHECK (result IN ('success', 'failure'))");
        DB::statement("ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_actor_check CHECK ((actor_type = 'user') = (actor_user_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
    }
};
