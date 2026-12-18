<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Resumen diario de salud que la app Android lee de Health Connect (health_daily/{uid}/days en Firestore).
        // Un día por cuenta; cada columna es opcional porque cada reloj mide cosas distintas.
        Schema::create('zenith_health_days', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('steps')->nullable();
            $table->decimal('distance_km', 6, 2)->nullable();
            $table->unsignedInteger('active_kcal')->nullable();
            $table->unsignedSmallInteger('heart_rate_avg')->nullable();
            $table->unsignedSmallInteger('heart_rate_min')->nullable();
            $table->unsignedSmallInteger('heart_rate_max')->nullable();
            $table->unsignedSmallInteger('resting_heart_rate')->nullable();
            $table->unsignedSmallInteger('hrv_ms')->nullable();
            $table->decimal('spo2_avg', 4, 1)->nullable();
            $table->decimal('spo2_min', 4, 1)->nullable();
            $table->decimal('respiratory_rate', 4, 1)->nullable();
            $table->decimal('vo2max', 4, 1)->nullable();
            $table->unsignedSmallInteger('sleep_minutes')->nullable();
            $table->unsignedSmallInteger('sleep_in_bed_minutes')->nullable();
            $table->unsignedSmallInteger('sleep_deep_minutes')->nullable();
            $table->unsignedSmallInteger('sleep_rem_minutes')->nullable();
            $table->unsignedSmallInteger('sleep_light_minutes')->nullable();
            $table->unsignedSmallInteger('sleep_awake_minutes')->nullable();
            $table->timestampTz('sleep_start')->nullable();
            $table->timestampTz('sleep_end')->nullable();
            $table->string('source', 40)->default('health_connect');
            $table->timestampTz('synced_at')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'day']);
        });
        DB::statement("ALTER TABLE zenith_health_days ADD CONSTRAINT zenith_health_days_source_check CHECK (source IN ('health_connect', 'import'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_health_days');
    }
};
