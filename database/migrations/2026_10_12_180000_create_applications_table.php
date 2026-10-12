<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 32)->unique();
            $table->string('name', 100);
            $table->string('description', 1000)->nullable();
            $table->text('icon_url')->nullable();
            $table->text('frontend_url')->nullable();
            $table->string('version', 32)->nullable();
            $table->string('status')->default('development');
            $table->string('availability')->default('restricted');
            $table->boolean('is_mandatory')->default(false);
            $table->jsonb('public_config')->default('{}');
            $table->timestamps();
            $table->index(['status', 'availability']);
            $table->index('availability');
            $table->index('name');
        });

        DB::statement("ALTER TABLE applications ADD CONSTRAINT applications_status_check CHECK (status IN ('active', 'development', 'disabled'))");
        DB::statement("ALTER TABLE applications ADD CONSTRAINT applications_availability_check CHECK (availability IN ('everyone', 'restricted'))");
        DB::statement("ALTER TABLE applications ADD CONSTRAINT applications_key_check CHECK (key ~ '^[a-z][a-z0-9-]{1,31}$')");
        DB::statement("ALTER TABLE applications ADD CONSTRAINT applications_public_config_check CHECK (jsonb_typeof(public_config) = 'object')");
    }

    public function down(): void
    {
        Schema::dropIfExists('applications');
    }
};
