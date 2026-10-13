<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flowt_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('wallet_id')->nullable()->constrained('flowt_wallets')->restrictOnDelete();
            $table->string('name', 100);
            // Precio completo y, si se comparte, la parte que paga el usuario (nulo = la paga entera).
            $table->bigInteger('total_amount_minor');
            $table->bigInteger('user_amount_minor')->nullable();
            $table->char('currency', 3);
            $table->string('frequency', 20);
            // Fecha que ancla el ciclo de cobro y día de pago dentro del mes.
            $table->date('start_date');
            $table->smallInteger('payment_day');
            $table->string('category', 30);
            $table->char('color', 7);
            $table->boolean('is_active')->default(true);
            // Baja programada: deja de contar a partir de esta fecha (hora local del usuario).
            $table->date('cancel_effective_date')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['user_id', 'is_active']);
            $table->index('wallet_id');
        });

        DB::statement("ALTER TABLE flowt_subscriptions ADD CONSTRAINT flowt_subscriptions_frequency_check CHECK (frequency IN ('monthly', 'quarterly', 'semiannual', 'annual'))");
        DB::statement("ALTER TABLE flowt_subscriptions ADD CONSTRAINT flowt_subscriptions_category_check CHECK (category IN ('streaming', 'musica', 'software', 'gaming', 'fitness', 'noticias', 'otros'))");
        DB::statement('ALTER TABLE flowt_subscriptions ADD CONSTRAINT flowt_subscriptions_amount_check CHECK (total_amount_minor >= 0 AND (user_amount_minor IS NULL OR (user_amount_minor >= 0 AND user_amount_minor <= total_amount_minor)))');
        DB::statement('ALTER TABLE flowt_subscriptions ADD CONSTRAINT flowt_subscriptions_payment_day_check CHECK (payment_day BETWEEN 1 AND 31)');
        DB::statement("ALTER TABLE flowt_subscriptions ADD CONSTRAINT flowt_subscriptions_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement("ALTER TABLE flowt_subscriptions ADD CONSTRAINT flowt_subscriptions_color_check CHECK (color ~ '^#[0-9a-f]{6}$')");

        Schema::create('flowt_user_settings', function (Blueprint $table): void {
            // Una fila por cuenta; si no existe, se aplican los valores por defecto.
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->char('base_currency', 3)->default('EUR');
            // Inicio del periodo: 'payroll' (el día de la nómina) o un día fijo del mes del 1 al 28.
            $table->string('period_start', 10)->default('1');
            $table->smallInteger('weekly_hours')->nullable();
            $table->integer('small_purchase_threshold_minor')->default(1000);
            $table->string('highlighted_figure', 128)->nullable();
            // Bloqueo de privacidad de la interfaz; no sustituye a la autenticación de Aether.
            $table->string('privacy_pin_hash')->nullable();
            $table->smallInteger('failed_pin_attempts')->default(0);
            $table->timestampTz('pin_locked_until')->nullable();
            $table->timestampTz('updated_at');
        });

        DB::statement("ALTER TABLE flowt_user_settings ADD CONSTRAINT flowt_user_settings_period_check CHECK (period_start = 'payroll' OR period_start ~ '^([1-9]|1[0-9]|2[0-8])$')");
        DB::statement('ALTER TABLE flowt_user_settings ADD CONSTRAINT flowt_user_settings_values_check CHECK ((weekly_hours IS NULL OR weekly_hours BETWEEN 1 AND 80) AND small_purchase_threshold_minor BETWEEN 100 AND 10000 AND failed_pin_attempts >= 0)');
        DB::statement("ALTER TABLE flowt_user_settings ADD CONSTRAINT flowt_user_settings_currency_check CHECK (base_currency ~ '^[A-Z]{3}$')");

        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->foreignUuid('subscription_id')->nullable()->constrained('flowt_subscriptions')->restrictOnDelete();
        });
        DB::statement('CREATE INDEX flowt_transactions_subscription_index ON flowt_transactions (subscription_id, occurred_at DESC) WHERE subscription_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('flowt_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('subscription_id');
        });
        Schema::dropIfExists('flowt_user_settings');
        Schema::dropIfExists('flowt_subscriptions');
    }
};
