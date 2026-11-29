<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_workouts', function (Blueprint $table): void {
            // Identificador que pone el cliente (o el id de Firestore al importar): reintentar un guardado no duplica la sesión.
            $table->string('client_id', 128)->nullable();
            // Nombre de la rutina al iniciar la sesión, aunque luego la rutina cambie de nombre o se borre.
            $table->string('routine_name', 200)->nullable();
            $table->unique(['user_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::table('zenith_workouts', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'client_id']);
            $table->dropColumn(['client_id', 'routine_name']);
        });
    }
};
