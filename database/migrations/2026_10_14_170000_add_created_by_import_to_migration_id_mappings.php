<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('migration_id_mappings', 'created_by_import')) {
            Schema::table('migration_id_mappings', function (Blueprint $table): void {
                $table->boolean('created_by_import')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('migration_id_mappings', 'created_by_import')) {
            Schema::table('migration_id_mappings', function (Blueprint $table): void {
                $table->dropColumn('created_by_import');
            });
        }
    }
};
