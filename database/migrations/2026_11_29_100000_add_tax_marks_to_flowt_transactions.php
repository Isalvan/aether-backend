<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const KINDS = "'interest', 'dividends', 'investment_sale', 'investment_purchase', 'pension', 'donation', 'union_fee', 'professional_fee', 'rent', 'other'";

    public function up(): void
    {
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            // Marca «Renta» del usuario: un tipo, o none para descartar la propuesta. Siempre manda sobre la propuesta.
            $table->string('tax_kind', 32)->nullable();
            // Propuesta de la IA y momento en que la IA revisó el movimiento.
            $table->string('suggested_tax_kind', 32)->nullable();
            $table->timestampTz('tax_reviewed_at')->nullable();
        });
        DB::statement('ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_tax_kind_check CHECK (tax_kind IS NULL OR tax_kind IN ('.self::KINDS.", 'none'))");
        DB::statement('ALTER TABLE flowt_transactions ADD CONSTRAINT flowt_transactions_suggested_tax_kind_check CHECK (suggested_tax_kind IS NULL OR suggested_tax_kind IN ('.self::KINDS.'))');
    }

    public function down(): void
    {
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->dropColumn(['tax_kind', 'suggested_tax_kind', 'tax_reviewed_at']);
        });
    }
};
