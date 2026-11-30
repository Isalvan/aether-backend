<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OAuth 2.1 de los servidores MCP, como el del Worker de Flowt: clientes registrados por sí mismos, códigos de un
 * solo uso con PKCE, conexiones (una por autorización) y tokens de renovación rotatorios. Los códigos y tokens se
 * guardan como SHA-256. Los tokens de acceso son tokens personales de Sanctum con nombre oauth:{app}:{conexión}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->string('client_name', 80);
            $table->json('redirect_uris');
            // Un cliente que nunca completa una autorización caduca; al conectarse deja de caducar.
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('mcp_oauth_grants', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('client_id', 100);
            $table->string('application', 20);
            $table->string('client_name', 80);
            $table->json('scopes');
            $table->string('redirect_host')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('mcp_oauth_codes', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('client_id', 100);
            $table->string('application', 20);
            $table->string('client_name', 80);
            $table->text('redirect_uri');
            $table->string('code_challenge', 128);
            $table->json('scopes');
            $table->boolean('used')->default(false);
            $table->string('grant_id', 40)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('mcp_oauth_refresh_tokens', function (Blueprint $table): void {
            $table->string('digest', 64)->primary();
            $table->string('grant_id', 40);
            $table->foreign('grant_id')->references('id')->on('mcp_oauth_grants')->cascadeOnDelete();
            $table->string('client_id', 100);
            $table->json('scopes');
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_refresh_tokens');
        Schema::dropIfExists('mcp_oauth_codes');
        Schema::dropIfExists('mcp_oauth_grants');
        Schema::dropIfExists('mcp_oauth_clients');
    }
};
