<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowt_financial_accounts', function (Blueprint $table): void {
            // Identificador del banco en el catálogo de la aplicación (por ejemplo "bbva"); nulo si es un banco propio.
            $table->string('catalog_key', 80)->nullable();
            // Saldo que el usuario leyó en su banco y cuándo: la estimación suma los movimientos posteriores.
            $table->bigInteger('anchor_balance_minor')->nullable();
            $table->timestampTz('anchored_at')->nullable();
            // Diferencia entre el saldo anotado y el estimado en el momento de anotarlo.
            $table->bigInteger('last_offset_minor')->nullable();
        });
        DB::statement('ALTER TABLE flowt_financial_accounts ADD CONSTRAINT flowt_financial_accounts_anchor_check CHECK ((anchor_balance_minor IS NULL) = (anchored_at IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE flowt_financial_accounts DROP CONSTRAINT IF EXISTS flowt_financial_accounts_anchor_check');
        Schema::table('flowt_financial_accounts', function (Blueprint $table): void {
            $table->dropColumn(['catalog_key', 'anchor_balance_minor', 'anchored_at', 'last_offset_minor']);
        });
    }
};
