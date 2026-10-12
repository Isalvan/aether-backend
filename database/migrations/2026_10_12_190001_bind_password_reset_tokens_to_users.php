<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            // El correo se puede reutilizar tras un soft delete; el token pertenece a una cuenta concreta.
            // Nullable permite que el repositorio del broker inserte el token antes de vincularlo.
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
