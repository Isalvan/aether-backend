<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowt_wallets', function (Blueprint $table): void {
            // Subsanar: llevar el saldo hasta un mínimo tomando prestado de otra cartera.
            $table->foreignUuid('top_up_source_wallet_id')->nullable()->constrained('flowt_wallets')->restrictOnDelete();
            $table->bigInteger('top_up_target_minor')->nullable();
            // Aportación extra que se suma en ciertos meses al repartir una nómina.
            $table->bigInteger('extra_allocation_minor')->nullable();
            $table->jsonb('extra_allocation_months')->nullable();
        });
        DB::statement('ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_top_up_check CHECK ((top_up_target_minor IS NULL OR top_up_target_minor >= 0) AND (top_up_source_wallet_id IS NULL OR top_up_source_wallet_id <> id))');
        DB::statement("ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_extra_check CHECK ((extra_allocation_minor IS NULL OR extra_allocation_minor >= 0) AND (extra_allocation_months IS NULL OR jsonb_typeof(extra_allocation_months) = 'array'))");

        // Deuda entre carteras como libro: cada fila es un préstamo (+) o una devolución (-) ligado al
        // movimiento que lo produjo. Lo pendiente es la suma de las filas de movimientos contabilizados,
        // así que anular el movimiento deshace su efecto sobre la deuda sin tocar nada más.
        Schema::create('flowt_wallet_debt_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('borrower_wallet_id')->constrained('flowt_wallets')->restrictOnDelete();
            $table->foreignUuid('lender_wallet_id')->constrained('flowt_wallets')->restrictOnDelete();
            $table->foreignUuid('transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->timestampTz('created_at');

            $table->index(['user_id', 'borrower_wallet_id']);
            $table->index('transaction_id');
        });
        DB::statement('ALTER TABLE flowt_wallet_debt_entries ADD CONSTRAINT flowt_wallet_debt_entries_check CHECK (amount_minor <> 0 AND borrower_wallet_id <> lender_wallet_id)');

        // Qué movimiento aplicó la aportación extra de una cartera en un mes (AAAA-MM, hora local del usuario).
        // "Ya aplicada este mes" significa que existe una fila cuyo movimiento sigue contabilizado.
        Schema::create('flowt_wallet_extra_applications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('wallet_id')->constrained('flowt_wallets')->restrictOnDelete();
            $table->char('month', 7);
            $table->foreignUuid('transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->timestampTz('created_at');

            $table->unique(['wallet_id', 'month', 'transaction_id']);
            $table->index('transaction_id');
        });
        DB::statement("ALTER TABLE flowt_wallet_extra_applications ADD CONSTRAINT flowt_wallet_extra_applications_month_check CHECK (month ~ '^[0-9]{4}-(0[1-9]|1[0-2])$')");

        // Compensación: parte de un ingreso que cubre parte de un gasto (un reembolso, un bizum de vuelta).
        // No mueve dinero entre carteras: reduce el gasto neto. Solo cuenta mientras ambos movimientos sigan contabilizados.
        Schema::create('flowt_transaction_compensations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('income_transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->foreignUuid('expense_transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->timestampsTz();

            $table->unique(['income_transaction_id', 'expense_transaction_id']);
            $table->index('expense_transaction_id');
            $table->index('user_id');
        });
        DB::statement('ALTER TABLE flowt_transaction_compensations ADD CONSTRAINT flowt_transaction_compensations_check CHECK (amount_minor > 0 AND income_transaction_id <> expense_transaction_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_transaction_compensations');
        Schema::dropIfExists('flowt_wallet_extra_applications');
        Schema::dropIfExists('flowt_wallet_debt_entries');
        Schema::table('flowt_wallets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('top_up_source_wallet_id');
            $table->dropColumn(['top_up_target_minor', 'extra_allocation_minor', 'extra_allocation_months']);
        });
    }
};
