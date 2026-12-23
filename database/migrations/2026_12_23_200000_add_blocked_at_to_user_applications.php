<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Una cuenta entra en todas las aplicaciones salvo en las que el administrador le quite (AETHER-ACCESO-1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_applications', function (Blueprint $table): void {
            $table->timestamp('blocked_at')->nullable();
            $table->foreignUuid('blocked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::table('applications', function (Blueprint $table): void {
            $table->string('availability')->default('everyone')->change();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->string('availability')->default('restricted')->change();
        });
        Schema::table('user_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('blocked_by_user_id');
            $table->dropColumn('blocked_at');
        });
    }
};
