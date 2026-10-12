<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_unique');
        DB::statement('CREATE UNIQUE INDEX users_email_active_unique ON users (LOWER(TRIM(email))) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_active_unique');
        DB::statement('CREATE UNIQUE INDEX users_email_unique ON users (LOWER(TRIM(email)))');
    }
};
