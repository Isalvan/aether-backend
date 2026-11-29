<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión asistida de Flowt: la segunda pasada que corrige nombre, categoría, suscripción y cartera de los movimientos
 * que llegan por correo, con auditoría reversible, preguntas al usuario y respeto por sus decisiones manuales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            // Versión para la concurrencia optimista de la revisión: sube con cada edición del usuario o de la revisión.
            $table->unsignedInteger('review_version')->default(0);
            // Campos que la revisión automática no puede tocar (concept, category_id, subscription_id, wallet_id).
            $table->jsonb('review_protected_fields')->default('[]');
            // Origen de cada campo: {campo: {source: manual|automatic, review_id?, reverted_review_id?}}.
            $table->jsonb('field_provenance')->default('{}');
        });

        Schema::create('flowt_review_configurations', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->foreignUuid('last_changed_category_id')->nullable()->constrained('flowt_categories')->nullOnDelete();
            $table->timestampsTz();
        });

        // Cartera de la que salen los gastos de cada categoría (category_huchas en Flowt).
        Schema::create('flowt_category_wallets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('category_id')->constrained('flowt_categories')->cascadeOnDelete();
            $table->foreignUuid('wallet_id')->constrained('flowt_wallets')->cascadeOnDelete();
            $table->timestampsTz();

            $table->unique(['user_id', 'category_id']);
        });

        Schema::create('flowt_review_questions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('client_id', 200);
            $table->text('question');
            $table->jsonb('transaction_ids');
            $table->string('state', 16)->default('open');
            $table->text('answer')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'client_id']);
            $table->index(['user_id', 'state']);
        });
        DB::statement("ALTER TABLE flowt_review_questions ADD CONSTRAINT flowt_review_questions_state_check CHECK (state IN ('open', 'resolved'))");

        Schema::create('flowt_review_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('transaction_id')->unique()->constrained('flowt_transactions')->restrictOnDelete();
            $table->foreignUuid('bank_email_id')->nullable()->constrained('flowt_bank_emails')->nullOnDelete();
            $table->string('state', 24)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->foreignUuid('question_id')->nullable()->constrained('flowt_review_questions')->nullOnDelete();
            $table->text('user_answer')->nullable();
            $table->uuid('review_id')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'state', 'created_at']);
        });
        DB::statement("ALTER TABLE flowt_review_jobs ADD CONSTRAINT flowt_review_jobs_state_check CHECK (state IN ('pending', 'retryable_error', 'waiting_evidence', 'needs_user_input', 'reviewed'))");

        Schema::create('flowt_review_history', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->string('operation_id', 200);
            $table->char('request_digest', 64);
            // {transaction_id: {before: {...}, after: {...}}} de cada movimiento tocado.
            $table->jsonb('effects');
            // Cambio de cartera del gasto: {from, to, credits: {wallet: importe}} o null.
            $table->jsonb('wallet_move')->nullable();
            $table->jsonb('financial_guard');
            $table->foreignUuid('created_subscription_id')->nullable()->constrained('flowt_subscriptions')->nullOnDelete();
            $table->jsonb('subscription_evidence')->nullable();
            $table->text('reason');
            $table->jsonb('evidence');
            $table->jsonb('evidence_versions');
            $table->string('prompt_version', 40);
            $table->jsonb('result');
            $table->boolean('reverted')->default(false);
            $table->timestampTz('reverted_at')->nullable();
            $table->timestampTz('created_at');

            $table->unique(['user_id', 'operation_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_review_history');
        Schema::dropIfExists('flowt_review_jobs');
        Schema::dropIfExists('flowt_review_questions');
        Schema::dropIfExists('flowt_category_wallets');
        Schema::dropIfExists('flowt_review_configurations');
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->dropColumn(['review_version', 'review_protected_fields', 'field_provenance']);
        });
    }
};
