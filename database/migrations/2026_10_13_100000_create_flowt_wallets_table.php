<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flowt_wallets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 100);
            $table->char('currency', 3);
            $table->string('wallet_type', 30)->default('standard');
            $table->string('allocation_type', 20)->default('none');
            $table->bigInteger('fixed_allocation_minor')->nullable();
            $table->integer('allocation_basis_points')->nullable();
            $table->bigInteger('goal_amount_minor')->nullable();
            $table->boolean('cap_at_goal')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['user_id', 'sort_order']);
        });

        // El saldo no es una columna: se reconstruye sumando los asientos de los movimientos contabilizados.
        DB::statement("ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_type_check CHECK (wallet_type IN ('standard', 'primary', 'subscriptions', 'cash', 'internal'))");
        DB::statement("ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_allocation_type_check CHECK (allocation_type IN ('fixed', 'percentage', 'remainder', 'none'))");
        DB::statement("ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_currency_check CHECK (currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_sort_order_check CHECK (sort_order >= 0)');
        DB::statement('ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_goal_check CHECK (goal_amount_minor IS NULL OR goal_amount_minor >= 0)');
        DB::statement('ALTER TABLE flowt_wallets ADD CONSTRAINT flowt_wallets_allocation_check CHECK (
            (allocation_type = \'fixed\' AND fixed_allocation_minor IS NOT NULL AND fixed_allocation_minor >= 0 AND allocation_basis_points IS NULL)
            OR (allocation_type = \'percentage\' AND allocation_basis_points IS NOT NULL AND allocation_basis_points BETWEEN 0 AND 10000 AND fixed_allocation_minor IS NULL)
            OR (allocation_type IN (\'remainder\', \'none\') AND fixed_allocation_minor IS NULL AND allocation_basis_points IS NULL)
        )');
        // Como mucho una cartera principal y una de suscripciones activas por usuario y divisa.
        DB::statement("CREATE UNIQUE INDEX flowt_wallets_one_primary_index ON flowt_wallets (user_id, currency) WHERE wallet_type = 'primary' AND is_active AND deleted_at IS NULL");
        DB::statement("CREATE UNIQUE INDEX flowt_wallets_one_subscriptions_index ON flowt_wallets (user_id, currency) WHERE wallet_type = 'subscriptions' AND is_active AND deleted_at IS NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_wallets');
    }
};
