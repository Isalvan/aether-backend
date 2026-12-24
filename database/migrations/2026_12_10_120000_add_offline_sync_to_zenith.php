<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_routines', function (Blueprint $table): void {
            // Id que pone la app al crear sin conexión: reintentar el alta no duplica la rutina.
            $table->string('client_id', 128)->nullable();
            $table->unique(['user_id', 'client_id']);
        });

        // Borrados de sesiones: la app sincroniza por cambios (updated_since) y necesita saber qué desapareció.
        Schema::create('zenith_workout_deletions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('workout_id');
            $table->string('client_id', 128)->nullable();
            $table->timestampTz('deleted_at');
            $table->index(['user_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_workout_deletions');
        Schema::table('zenith_routines', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'client_id']);
            $table->dropColumn('client_id');
        });
    }
};
