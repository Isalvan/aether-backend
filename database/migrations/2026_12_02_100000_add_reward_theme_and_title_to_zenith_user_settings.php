<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            // Recompensas del árbol de logros elegidas por el usuario (theme y title de user_settings en la aplicación).
            $table->string('theme', 50)->nullable();
            $table->string('title', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zenith_user_settings', function (Blueprint $table): void {
            $table->dropColumn(['theme', 'title']);
        });
    }
};
