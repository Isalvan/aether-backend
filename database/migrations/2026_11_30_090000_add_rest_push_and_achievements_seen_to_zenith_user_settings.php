<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            // Aviso push al terminar el descanso, como el ajuste restPushEnabled de la aplicación original.
            $table->boolean('rest_push_enabled')->default(false);
            // Nivel ya celebrado de cada logro (users/{uid}/stats/achievements.seen); null = aún sin inicializar.
            $table->jsonb('achievements_seen')->nullable();
        });
        DB::statement("ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_achievements_seen_check CHECK (achievements_seen IS NULL OR jsonb_typeof(achievements_seen) = 'object')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE zenith_user_settings DROP CONSTRAINT zenith_user_settings_achievements_seen_check');
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn(['rest_push_enabled', 'achievements_seen']);
        });
    }
};
