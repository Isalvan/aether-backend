<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowt_mail_connections', function (Blueprint $table): void {
            $table->string('watch_history_id')->nullable();
            $table->timestampTz('watch_expires_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('flowt_mail_connections', function (Blueprint $table): void {
            $table->dropIndex(['watch_expires_at']);
            $table->dropColumn(['watch_history_id', 'watch_expires_at']);
        });
    }
};
