<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Detalle de ticket de un gasto: líneas y, si se repartió, la parte de cada persona.
        // Es descriptivo: no cambia el importe del movimiento ni los saldos de las carteras.
        Schema::create('flowt_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('transaction_id')->unique()->constrained('flowt_transactions')->restrictOnDelete();
            $table->string('merchant', 120);
            $table->jsonb('lines');
            $table->jsonb('people')->nullable();
            $table->timestampTz('scanned_at')->nullable();
            $table->timestampsTz();

            $table->index('user_id');
        });

        DB::statement("ALTER TABLE flowt_receipts ADD CONSTRAINT flowt_receipts_lines_check CHECK (jsonb_typeof(lines) = 'array' AND jsonb_array_length(lines) BETWEEN 1 AND 150)");
        DB::statement("ALTER TABLE flowt_receipts ADD CONSTRAINT flowt_receipts_people_check CHECK (people IS NULL OR (jsonb_typeof(people) = 'array' AND jsonb_array_length(people) BETWEEN 1 AND 12))");
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_receipts');
    }
};
