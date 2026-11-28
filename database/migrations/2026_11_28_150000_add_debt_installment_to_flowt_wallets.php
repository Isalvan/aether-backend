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
            // Cuota de un préstamo entre carteras: lo máximo que devuelve cada nómina. Sin cuota, se devuelve todo lo que se pueda.
            $table->bigInteger('debt_installment_minor')->nullable();
        });
        DB::statement('ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_debt_installment_check CHECK (debt_installment_minor IS NULL OR debt_installment_minor > 0)');
    }

    public function down(): void
    {
        Schema::table('flowt_wallets', function (Blueprint $table): void {
            $table->dropColumn('debt_installment_minor');
        });
    }
};
