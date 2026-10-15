<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS flowt_financial_accounts_name_index');
        DB::statement('CREATE UNIQUE INDEX flowt_financial_accounts_name_index ON flowt_financial_accounts (user_id, lower(name)) WHERE deleted_at IS NULL AND is_active = true');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS flowt_financial_accounts_name_index');
        DB::statement('CREATE UNIQUE INDEX flowt_financial_accounts_name_index ON flowt_financial_accounts (user_id, lower(name)) WHERE deleted_at IS NULL');
    }
};
