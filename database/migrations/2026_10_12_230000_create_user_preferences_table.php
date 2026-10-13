<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_preferences', function (Blueprint $table): void {
            // Una fila por cuenta; si no existe, se aplican los valores por defecto.
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->string('locale', 15)->default('es-ES');
            $table->string('timezone', 80)->default('Europe/Madrid');
            $table->string('theme', 20)->default('system');
            $table->timestampTz('updated_at');
        });

        DB::statement("ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_theme_check CHECK (theme IN ('system', 'light', 'dark'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('user_preferences');
    }
};
