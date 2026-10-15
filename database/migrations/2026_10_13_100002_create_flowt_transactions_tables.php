<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flowt_transactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('status', 20)->default('posted');
            $table->string('concept', 500);
            // Importe de cabecera, siempre no negativo y en unidades mínimas de la divisa (céntimos).
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestampTz('occurred_at');
            $table->foreignUuid('category_id')->nullable()->constrained('flowt_categories')->restrictOnDelete();
            $table->string('source', 30)->default('manual');
            $table->text('notes')->nullable();
            $table->timestampsTz();
            $table->timestampTz('posted_at')->nullable();
            $table->timestampTz('voided_at')->nullable();

            $table->index(['user_id', 'kind', 'occurred_at']);
            $table->index('category_id');
        });

        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_kind_check CHECK (kind IN ('income', 'expense', 'transfer', 'adjustment'))");
        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_status_check CHECK (status IN ('pending', 'posted', 'voided'))");
        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_source_check CHECK (source IN ('manual', 'email', 'import', 'automation', 'migration'))");
        DB::statement('ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_amount_check CHECK (amount_minor >= 0)');
        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_voided_check CHECK ((status = 'voided') = (voided_at IS NOT NULL))");
        DB::statement('CREATE INDEX flowt_transactions_history_index ON flowt_transactions (user_id, occurred_at DESC, id DESC)');

        Schema::create('flowt_transaction_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Un movimiento contabilizado no se borra: se anula. Por eso sus asientos tampoco se borran en cascada.
            $table->foreignUuid('transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('wallet_id')->constrained('flowt_wallets')->restrictOnDelete();
            // Efecto con signo sobre la cartera, en unidades mínimas.
            $table->bigInteger('amount_minor');
            $table->timestampTz('created_at');

            $table->index('transaction_id');
            $table->index(['wallet_id', 'created_at', 'id']);
            $table->index(['user_id', 'wallet_id']);
        });

        DB::statement('ALTER TABLE flowt_transaction_entries ADD CONSTRAINT flowt_transaction_entries_amount_check CHECK (amount_minor <> 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_transaction_entries');
        Schema::dropIfExists('flowt_transactions');
    }
};
