<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Conserva el día del plan asociado a cada multa para no repetir fechas al crecer el déficit semanal.
        Schema::table('automation_penalties', function (Blueprint $table): void {
            $table->date('missed_date')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX automation_penalties_user_week_missed_date_unique ON automation_penalties (user_id, week_start, missed_date) WHERE missed_date IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS automation_penalties_user_week_missed_date_unique');
        Schema::table('automation_penalties', function (Blueprint $table): void {
            $table->dropColumn('missed_date');
        });
    }
};
