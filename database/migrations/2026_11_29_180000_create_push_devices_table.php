<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Móviles que reciben avisos push (FCM) de una aplicación. El token va cifrado y se busca por su hash.
        Schema::create('push_devices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('application_key', 50);
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->string('platform', 20);
            $table->timestampTz('last_seen_at');
            $table->timestampsTz();

            $table->index(['user_id', 'application_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_devices');
    }
};
