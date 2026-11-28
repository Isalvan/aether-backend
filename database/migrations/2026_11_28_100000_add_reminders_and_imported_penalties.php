<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Aviso previo: una sola vez por semana, cuando ya no queda margen para fallar.
        Schema::table('zenith_weekly_compliance', function (Blueprint $table): void {
            $table->timestampTz('at_risk_notified_at')->nullable();
        });

        // Recordatorio de entrenamiento: como mucho uno por día local.
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->date('last_reminder_on')->nullable();
        });

        // Multas que ya cobró el worker antiguo: cuentan como cobradas para no repetirlas,
        // pero no tienen movimiento en este backend y nunca se reembolsan desde aquí.
        DB::statement('ALTER TABLE automation_penalties DROP CONSTRAINT automation_penalty_status_check');
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_status_check CHECK (status IN ('requested', 'posted', 'refund_requested', 'refunded', 'rejected', 'skipped', 'imported'))");
        DB::statement('ALTER TABLE automation_penalties DROP CONSTRAINT automation_penalty_wallets_check');
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_wallets_check CHECK (status IN ('skipped', 'imported') OR (source_wallet_id IS NOT NULL AND target_wallet_id IS NOT NULL AND source_wallet_id <> target_wallet_id))");
    }

    public function down(): void
    {
        DB::table('automation_penalties')->where('status', 'imported')->delete();
        DB::statement('ALTER TABLE automation_penalties DROP CONSTRAINT automation_penalty_wallets_check');
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_wallets_check CHECK (status = 'skipped' OR (source_wallet_id IS NOT NULL AND target_wallet_id IS NOT NULL AND source_wallet_id <> target_wallet_id))");
        DB::statement('ALTER TABLE automation_penalties DROP CONSTRAINT automation_penalty_status_check');
        DB::statement("ALTER TABLE automation_penalties ADD CONSTRAINT automation_penalty_status_check CHECK (status IN ('requested', 'posted', 'refund_requested', 'refunded', 'rejected', 'skipped'))");
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn('last_reminder_on');
        });
        Schema::table('zenith_weekly_compliance', function (Blueprint $table): void {
            $table->dropColumn('at_risk_notified_at');
        });
    }
};
