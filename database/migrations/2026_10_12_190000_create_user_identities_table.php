<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('provider');
            // Identificador estable del proveedor (claim "sub" en Google); nunca el correo.
            $table->string('provider_subject');
            $table->string('provider_email')->nullable();
            $table->timestamp('linked_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_subject']);
            $table->unique(['user_id', 'provider']);
        });

        DB::statement("ALTER TABLE user_identities ADD CONSTRAINT user_identities_provider_check CHECK (provider IN ('google'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('user_identities');
    }
};
