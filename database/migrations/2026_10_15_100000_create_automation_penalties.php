<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_penalty_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->bigInteger('amount_minor')->default(1000);
            $table->char('currency', 3)->default('EUR');
            // Identificadores de contrato: Automation no mantiene relaciones con tablas de Flowt.
            $table->uuid('source_wallet_id')->nullable();
            $table->uuid('target_wallet_id')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->date('activation_week_start')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE automation_penalty_rules ADD CONSTRAINT automation_rule_amount_check CHECK (amount_minor BETWEEN 1 AND 100000)');
        DB::statement('ALTER TABLE automation_penalty_rules ADD CONSTRAINT automation_rule_wallets_check CHECK (source_wallet_id IS NULL OR target_wallet_id IS NULL OR source_wallet_id <> target_wallet_id)');
        DB::statement('ALTER TABLE automation_penalty_rules ADD CONSTRAINT automation_rule_enabled_check CHECK (NOT enabled OR (source_wallet_id IS NOT NULL AND target_wallet_id IS NOT NULL AND activated_at IS NOT NULL AND activation_week_start IS NOT NULL))');
        DB::statement("ALTER TABLE automation_penalty_rules ADD CONSTRAINT automation_rule_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE automation_penalty_rules ADD CONSTRAINT automation_rule_monday_check CHECK (activation_week_start IS NULL OR EXTRACT(ISODOW FROM activation_week_start) = 1)');

        Schema::create('automation_penalties', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->date('week_start');
            $table->smallInteger('unit');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->uuid('source_wallet_id')->nullable();
            $table->uuid('target_wallet_id')->nullable();
            $table->string('status', 24);
            $table->string('rejection_reason', 255)->nullable();
            $table->uuid('transaction_id')->nullable();
            $table->timestampTz('requested_at')->nullable();
            $table->timestampTz('posted_at')->nullable();
            $table->timestampTz('refund_requested_at')->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'week_start', 'unit']);
            $table->index(['user_id', 'created_at']);
        });
        DB::statement('ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_values_check CHECK (unit BETWEEN 1 AND 7 AND amount_minor BETWEEN 1 AND 100000 AND EXTRACT(ISODOW FROM week_start) = 1)');
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_status_check CHECK (status IN ('requested', 'posted', 'refund_requested', 'refunded', 'rejected', 'skipped'))");
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_wallets_check CHECK (status = 'skipped' OR (source_wallet_id IS NOT NULL AND target_wallet_id IS NOT NULL AND source_wallet_id <> target_wallet_id))");
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_posted_check CHECK (status <> 'posted' OR transaction_id IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_penalties');
        Schema::dropIfExists('automation_penalty_rules');
    }
};
