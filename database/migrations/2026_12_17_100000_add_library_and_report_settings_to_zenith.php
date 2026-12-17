<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            // Ejercicios marcados como favoritos en la biblioteca (ids de la app: clave del sistema o UUID del propio).
            $table->jsonb('favorite_exercises')->nullable();
            // Configuraciones guardadas del constructor de informes, tal cual las guarda la app.
            $table->jsonb('report_configs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn(['favorite_exercises', 'report_configs']);
        });
    }
};
