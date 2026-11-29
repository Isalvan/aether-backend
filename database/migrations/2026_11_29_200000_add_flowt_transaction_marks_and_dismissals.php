<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            // Ingreso o gasto entre cuentas propias que no es un traspaso entre carteras: no cuenta en los totales.
            $table->boolean('is_internal')->default(false);
            // Propuesta del lector de correos para que el usuario la confirme; nunca sustituye a category_id.
            $table->foreignUuid('suggested_category_id')->nullable()->constrained('flowt_categories')->nullOnDelete();
            $table->string('suggested_category_confidence', 8)->nullable();
        });
        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_internal_kind_check CHECK (NOT is_internal OR kind IN ('income', 'expense'))");
        DB::statement("ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_suggested_category_check CHECK ((suggested_category_id IS NULL AND suggested_category_confidence IS NULL) OR (suggested_category_id IS NOT NULL AND suggested_category_confidence IN ('alta', 'media', 'baja')))");

        // Avisos que el usuario ha descartado: «no es duplicado» (en las dos direcciones) y propuestas de compensación de un ingreso.
        Schema::create('flowt_transaction_dismissals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 16);
            $table->foreignUuid('transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->foreignUuid('other_transaction_id')->constrained('flowt_transactions')->restrictOnDelete();
            $table->timestampTz('created_at');

            $table->unique(['kind', 'transaction_id', 'other_transaction_id']);
            $table->index('user_id');
        });
        DB::statement("ALTER TABLE flowt_transaction_dismissals ADD CONSTRAINT flowt_transaction_dismissals_kind_check CHECK (kind IN ('duplicate', 'compensation') AND transaction_id <> other_transaction_id)");
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_transaction_dismissals');
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('suggested_category_id');
            $table->dropColumn(['is_internal', 'suggested_category_confidence']);
        });
    }
};
