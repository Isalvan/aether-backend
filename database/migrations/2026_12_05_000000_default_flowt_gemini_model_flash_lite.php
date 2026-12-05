<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gemini 3.5 Flash Lite pasa a ser el modelo por defecto de los correos y los tickets:
// tiene bastantes más peticiones gratuitas al día. Cada cuenta puede elegir otro en Flowt.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flowt_mail_settings', function (Blueprint $table): void {
            $table->string('model', 100)->default('gemini-3.5-flash-lite')->change();
        });
    }

    public function down(): void
    {
        Schema::table('flowt_mail_settings', function (Blueprint $table): void {
            $table->string('model', 100)->default('gemini-3.5-flash')->change();
        });
    }
};
