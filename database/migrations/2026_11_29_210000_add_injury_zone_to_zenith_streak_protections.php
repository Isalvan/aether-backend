<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_streak_protections', function (Blueprint $table): void {
            // Zona de la lesión (solo con el motivo injury), como en la aplicación original.
            $table->string('zone', 100)->nullable();
        });
        DB::statement('ALTER TABLE zenith_streak_protections DROP CONSTRAINT zenith_streak_protections_reason_check');
        DB::statement("ALTER TABLE zenith_streak_protections ADD CONSTRAINT zenith_streak_protections_reason_check CHECK (reason IN ('sick', 'injury', 'vacation', 'personal', 'other'))");
        DB::statement("ALTER TABLE zenith_streak_protections ADD CONSTRAINT zenith_streak_protections_zone_check CHECK (zone IS NULL OR reason = 'injury')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE zenith_streak_protections DROP CONSTRAINT zenith_streak_protections_zone_check');
        DB::statement("UPDATE zenith_streak_protections SET reason = 'other' WHERE reason = 'injury'");
        DB::statement('ALTER TABLE zenith_streak_protections DROP CONSTRAINT zenith_streak_protections_reason_check');
        DB::statement("ALTER TABLE zenith_streak_protections ADD CONSTRAINT zenith_streak_protections_reason_check CHECK (reason IN ('sick', 'vacation', 'personal', 'other'))");
        Schema::table('zenith_streak_protections', function (Blueprint $table): void {
            $table->dropColumn('zone');
        });
    }
};
