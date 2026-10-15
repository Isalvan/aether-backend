<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flowt_mail_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('gmail_account');
            // encrypted:array; nunca persistir los tokens como JSON sin cifrar.
            $table->text('token')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('last_history_id')->nullable();
            $table->timestampTz('read_from_at')->nullable();
            $table->timestampTz('last_read_at')->nullable();
            $table->timestampsTz();
        });
        Schema::create('flowt_mail_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->text('gemini_api_key')->nullable();
            $table->string('model', 100)->default('gemini-3.5-flash');
            $table->jsonb('senders')->default('[]');
            $table->unsignedInteger('retention_days')->default(90);
            $table->unsignedInteger('confidence_threshold')->default(90);
            $table->boolean('enabled')->default(false);
            $table->timestampsTz();
        });
        Schema::create('flowt_bank_emails', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('gmail_account')->nullable();
            $table->string('gmail_message_id', 100);
            $table->string('gmail_thread_id', 100)->nullable();
            $table->string('gmail_url', 255);
            $table->string('sender', 500)->default('');
            $table->string('subject', 1000)->default('');
            $table->timestampTz('received_at')->nullable();
            $table->text('body')->nullable();
            $table->boolean('authenticated')->default(false);
            $table->string('status', 20)->default('pending');
            $table->string('error_reason', 500)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->jsonb('extracted_movements')->nullable();
            $table->jsonb('transaction_ids')->default('[]');
            $table->uuid('processing_token')->nullable();
            $table->timestampTz('processing_started_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'gmail_message_id']);
            $table->index(['user_id', 'status', 'created_at']);
        });
        // Recibo por índice: se escribe en la misma transacción que PostTransaction y el estado final.
        Schema::create('flowt_mail_movements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('bank_email_id')->constrained('flowt_bank_emails')->restrictOnDelete();
            $table->unsignedInteger('movement_index');
            $table->foreignUuid('transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->unique(['bank_email_id', 'movement_index']);
            $table->unique('transaction_id');
        });
        DB::statement("ALTER TABLE flowt_mail_connections ADD CONSTRAINT flowt_mail_connection_status_check CHECK (status IN ('active', 'disconnected'))");
        DB::statement('ALTER TABLE flowt_mail_settings ADD CONSTRAINT flowt_mail_settings_limits_check CHECK (retention_days BETWEEN 1 AND 3650 AND confidence_threshold BETWEEN 0 AND 100)');
        DB::statement("ALTER TABLE flowt_bank_emails ADD CONSTRAINT flowt_bank_email_status_check CHECK (status IN ('pending', 'processing', 'processed', 'failed', 'needs_review', 'discarded'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_mail_movements');
        Schema::dropIfExists('flowt_bank_emails');
        Schema::dropIfExists('flowt_mail_settings');
        Schema::dropIfExists('flowt_mail_connections');
    }
};
