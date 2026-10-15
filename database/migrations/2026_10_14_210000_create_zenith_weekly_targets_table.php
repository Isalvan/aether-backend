<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zenith_weekly_targets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->date('week_start');
            $table->smallInteger('goal');
            $table->timestampsTz();
            $table->unique(['user_id', 'week_start']);
        });
        DB::statement('ALTER TABLE zenith_weekly_targets ADD CONSTRAINT zenith_weekly_targets_goal_check CHECK (goal BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE zenith_weekly_targets ADD CONSTRAINT zenith_weekly_targets_monday_check CHECK (EXTRACT(ISODOW FROM week_start) = 1)');

        Schema::create('zenith_weekly_compliance', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->date('week_start');
            $table->smallInteger('goal');
            $table->smallInteger('protected_days');
            $table->smallInteger('effective_target');
            $table->smallInteger('training_days');
            $table->smallInteger('shortfall');
            $table->string('status', 20);
            $table->timestampTz('evaluated_at');
            $table->timestampsTz();
            $table->unique(['user_id', 'week_start']);
            $table->foreign(['user_id', 'week_start'])->references(['user_id', 'week_start'])->on('zenith_weekly_targets')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE zenith_weekly_compliance ADD CONSTRAINT zenith_weekly_compliance_counts_check CHECK (goal BETWEEN 1 AND 7 AND protected_days BETWEEN 0 AND 7 AND training_days BETWEEN 0 AND 7 AND effective_target = GREATEST(0, goal - protected_days) AND shortfall BETWEEN 0 AND GREATEST(0, effective_target - training_days))');
        DB::statement("ALTER TABLE zenith_weekly_compliance ADD CONSTRAINT zenith_weekly_compliance_status_check CHECK (status IN ('in_progress', 'met', 'shortfall', 'protected') AND ((status = 'shortfall') = (shortfall > 0)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('zenith_weekly_compliance');
        Schema::dropIfExists('zenith_weekly_targets');
    }
};
