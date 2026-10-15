<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE zenith_weekly_targets DROP CONSTRAINT zenith_weekly_targets_goal_check');
        DB::statement('ALTER TABLE zenith_weekly_targets ADD CONSTRAINT zenith_weekly_targets_goal_check CHECK (goal BETWEEN 0 AND 7)');
        DB::statement('ALTER TABLE zenith_weekly_compliance DROP CONSTRAINT zenith_weekly_compliance_counts_check');
        DB::statement('ALTER TABLE zenith_weekly_compliance ADD CONSTRAINT zenith_weekly_compliance_counts_check CHECK (goal BETWEEN 0 AND 7 AND protected_days BETWEEN 0 AND 7 AND training_days BETWEEN 0 AND 7 AND effective_target = GREATEST(0, goal - protected_days) AND shortfall BETWEEN 0 AND GREATEST(0, effective_target - training_days))');
        DB::statement('ALTER TABLE zenith_user_settings DROP CONSTRAINT zenith_user_settings_goal_check');
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn('weekly_workout_goal');
        });
    }

    public function down(): void
    {
        // El esquema anterior no admite objetivos cero: el rollback falla sin alterar esos datos.
        DB::statement('ALTER TABLE zenith_weekly_targets DROP CONSTRAINT zenith_weekly_targets_goal_check');
        DB::statement('ALTER TABLE zenith_weekly_targets ADD CONSTRAINT zenith_weekly_targets_goal_check CHECK (goal BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE zenith_weekly_compliance DROP CONSTRAINT zenith_weekly_compliance_counts_check');
        DB::statement('ALTER TABLE zenith_weekly_compliance ADD CONSTRAINT zenith_weekly_compliance_counts_check CHECK (goal BETWEEN 1 AND 7 AND protected_days BETWEEN 0 AND 7 AND training_days BETWEEN 0 AND 7 AND effective_target = GREATEST(0, goal - protected_days) AND shortfall BETWEEN 0 AND GREATEST(0, effective_target - training_days))');
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->smallInteger('weekly_workout_goal')->default(4);
        });
        DB::statement('ALTER TABLE zenith_user_settings ADD CONSTRAINT zenith_user_settings_goal_check CHECK (weekly_workout_goal BETWEEN 1 AND 7)');
    }
};
