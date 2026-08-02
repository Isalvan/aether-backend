<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('token_hash')->unique();
            $table->foreignUuid('invited_by_user_id')->nullable()->constrained('users')->onDelete('cascade');
            $table->foreignUuid('accepted_by_user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // Índice para búsquedas rápidas por correo normalizado
        DB::statement('CREATE INDEX invitations_email_index ON invitations (LOWER(TRIM(email)));');

        // Índice único parcial para impedir más de una invitación activa/pendiente sin consumir por correo normalizado
        DB::statement('CREATE UNIQUE INDEX invitations_pending_email_unique ON invitations (LOWER(TRIM(email))) WHERE accepted_at IS NULL AND revoked_at IS NULL;');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
