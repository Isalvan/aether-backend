<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los tokens personales se estrenan con los servidores MCP. La tabla de Sanctum se creó con
 * identificadores enteros y las cuentas usan UUIDv7; hasta ahora nunca se ha emitido un token,
 * así que se recrea la relación polimórfica con UUID. Se aborta si hubiera filas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('personal_access_tokens')->exists()) {
            throw new RuntimeException('personal_access_tokens tiene filas: revisar antes de cambiar el tipo de tokenable_id.');
        }
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropMorphs('tokenable');
        });
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->uuidMorphs('tokenable');
            $table->timestampTz('last_used_at')->nullable()->change();
            $table->timestampTz('expires_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('personal_access_tokens')->delete();
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropMorphs('tokenable');
        });
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->morphs('tokenable');
            $table->timestamp('last_used_at')->nullable()->change();
            $table->timestamp('expires_at')->nullable()->change();
        });
    }
};
