<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Rellena la base con la cuenta y los datos de demostración de aether:demo (nunca en producción).
     */
    public function run(): void
    {
        $this->command->call('aether:demo');
    }
}
