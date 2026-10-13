<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** Categorías del sistema, iguales para todas las cuentas. El código es estable; la etiqueta puede cambiar. */
    private const SYSTEM = [
        'expense' => [
            'alimentacion' => 'Alimentación', 'vivienda' => 'Vivienda', 'transporte' => 'Transporte',
            'restaurantes' => 'Restaurantes', 'ocio' => 'Ocio', 'salud' => 'Salud', 'compras' => 'Compras',
            'tecnologia' => 'Tecnología', 'formacion' => 'Formación', 'inversion' => 'Inversión',
            'otros_gastos' => 'Otros gastos',
        ],
        'income' => [
            'nomina' => 'Nómina', 'trabajos' => 'Trabajos', 'ventas' => 'Ventas', 'intereses' => 'Intereses',
            'regalos' => 'Regalos', 'reembolsos' => 'Reembolsos', 'otros_ingresos' => 'Otros ingresos',
        ],
    ];

    public function up(): void
    {
        Schema::create('flowt_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Nulo en las categorías del sistema; la cuenta propietaria en las propias.
            $table->foreignUuid('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('code', 80)->nullable();
            $table->string('label', 50);
            $table->string('kind', 10);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index('user_id');
        });

        DB::statement("ALTER TABLE flowt_categories ADD CONSTRAINT flowt_categories_kind_check CHECK (kind IN ('expense', 'income', 'both'))");
        DB::statement('ALTER TABLE flowt_categories ADD CONSTRAINT flowt_categories_owner_check CHECK ((user_id IS NULL) = (code IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX flowt_categories_system_code_index ON flowt_categories (code) WHERE user_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX flowt_categories_user_label_index ON flowt_categories (user_id, LOWER(label)) WHERE user_id IS NOT NULL AND deleted_at IS NULL');

        $now = now();
        foreach (self::SYSTEM as $kind => $categories) {
            foreach ($categories as $code => $label) {
                DB::table('flowt_categories')->insert([
                    'id' => (string) Str::uuid7(), 'user_id' => null, 'code' => $code, 'label' => $label,
                    'kind' => $kind, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('flowt_categories');
    }
};
