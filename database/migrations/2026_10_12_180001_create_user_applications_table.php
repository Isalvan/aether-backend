<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_applications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('application_id')->constrained('applications')->restrictOnDelete();
            $table->timestamp('granted_at')->nullable();
            $table->foreignUuid('granted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'application_id']);
            $table->index(['application_id', 'granted_at']);
            $table->index(['application_id', 'activated_at']);
            $table->index('granted_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_applications');
    }
};
