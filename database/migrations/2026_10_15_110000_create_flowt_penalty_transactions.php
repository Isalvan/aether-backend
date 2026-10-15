<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flowt_penalty_transactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Clave de contrato con Automation, sin clave foránea entre módulos.
            $table->uuid('penalty_id')->unique();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('transaction_id')->nullable()->unique()->constrained('flowt_transactions')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('rejection_reason', 255)->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE flowt_penalty_transactions ADD CONSTRAINT flowt_penalty_status_check CHECK (status IN ('posted', 'rejected', 'voided'))");
        DB::statement("ALTER TABLE flowt_penalty_transactions ADD CONSTRAINT flowt_penalty_posted_check CHECK (status <> 'posted' OR transaction_id IS NOT NULL)");
        DB::statement("ALTER TABLE flowt_penalty_transactions ADD CONSTRAINT flowt_penalty_rejected_check CHECK (status <> 'rejected' OR (transaction_id IS NULL AND rejection_reason IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_penalty_transactions');
    }
};
