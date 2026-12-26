<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Recordatorio de creatina: las dos horas y los periodos en los que estuvo activado.
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->boolean('creatine_enabled')->default(false);
            $table->time('creatine_time')->nullable();
            $table->time('creatine_last_time')->nullable();
            $table->jsonb('creatine_periods')->nullable();
        });
        // Registro: un día por cuenta en el que se tomó.
        Schema::create('zenith_creatine_intakes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('day');
            $table->time('taken_time')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_creatine_intakes');
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn(['creatine_enabled', 'creatine_time', 'creatine_last_time', 'creatine_periods']);
        });
    }
};
