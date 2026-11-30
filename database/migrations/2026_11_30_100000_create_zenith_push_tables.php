<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dispositivos con notificaciones push (push_subscriptions/{uid}/devices de la aplicación original).
        Schema::create('zenith_push_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('endpoint');
            // SHA-256 del endpoint: identifica el dispositivo sin indexar URLs largas.
            $table->char('endpoint_hash', 64)->unique();
            $table->string('p256dh', 100);
            $table->string('auth', 50);
            $table->string('user_agent', 300)->nullable();
            $table->timestampsTz();

            $table->index('user_id');
        });
        DB::statement("ALTER TABLE zenith_push_subscriptions ADD CONSTRAINT zenith_push_subscriptions_endpoint_check CHECK (endpoint LIKE 'https://%' AND length(endpoint) <= 2000)");

        // Aviso pendiente de fin de descanso: uno por cuenta, como la alarma del Worker original.
        Schema::create('zenith_rest_alarms', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('fire_at', 3);
            $table->string('exercise_name', 120)->default('');
            $table->unsignedSmallInteger('target_seconds')->default(0);
            $table->timestampsTz();

            $table->index('fire_at');
        });

        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            // Día del último recordatorio push enviado (independiente del aviso interno).
            $table->date('last_push_reminder_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn('last_push_reminder_on');
        });
        Schema::dropIfExists('zenith_rest_alarms');
        Schema::dropIfExists('zenith_push_subscriptions');
    }
};
