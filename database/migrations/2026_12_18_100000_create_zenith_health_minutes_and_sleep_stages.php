<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Series de Health Connect agrupadas por minuto (24/7): pulso, HRV, SpO2, respiración, pasos y kcal activas.
        // Una fila por cuenta, métrica y minuto (UTC). value es la media (o la suma en pasos y kcal).
        Schema::create('zenith_health_minutes', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('metric', 24);
            $table->timestampTz('minute');
            $table->float('value');
            $table->float('min')->nullable();
            $table->float('max')->nullable();
            $table->unsignedSmallInteger('samples')->default(1);

            $table->primary(['user_id', 'metric', 'minute']);
        });
        DB::statement("ALTER TABLE zenith_health_minutes ADD CONSTRAINT zenith_health_minutes_metric_check CHECK (metric IN ('heart_rate', 'hrv', 'spo2', 'respiratory_rate', 'steps', 'active_kcal'))");

        // Fases del sueño tal cual las da Health Connect (inicio, fin y fase).
        Schema::create('zenith_health_sleep_stages', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestampTz('start');
            $table->timestampTz('end');
            $table->string('stage', 12);

            $table->primary(['user_id', 'start', 'stage']);
        });
        DB::statement("ALTER TABLE zenith_health_sleep_stages ADD CONSTRAINT zenith_health_sleep_stages_stage_check CHECK (stage IN ('in_bed', 'asleep', 'awake', 'light', 'deep', 'rem'))");
        DB::statement('ALTER TABLE zenith_health_sleep_stages ADD CONSTRAINT zenith_health_sleep_stages_range_check CHECK ("end" > start)');
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_health_sleep_stages');
        Schema::dropIfExists('zenith_health_minutes');
    }
};
