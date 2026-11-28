<?php

namespace Automation\Penalties\Commands;

use Automation\Penalties\Actions\ImportPenaltyHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use JsonException;
use Platform\Identity\Models\User;

class ImportPenaltyHistoryCommand extends Command
{
    protected $signature = 'automation:penalties:import-history {file : Exportación de Zenith con penalty_days} {--user= : UUID o correo de la cuenta} {--dry-run : Muestra el resultado sin guardar}';

    protected $description = 'Importa las multas que ya cobró el worker antiguo para que el backend no las repita';

    public function handle(ImportPenaltyHistory $import): int
    {
        $identifier = trim((string) $this->option('user'));
        if ($identifier === '') {
            $this->error('Debe indicar la cuenta con --user.');

            return self::INVALID;
        }
        $user = User::query()->where(Str::isUuid($identifier) ? 'id' : 'email', strtolower($identifier))->first();
        if ($user === null) {
            $this->error('No existe esa cuenta.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        $contents = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
        try {
            $data = $contents === false ? null : json_decode($contents, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        $days = is_array($data) && ($data['format'] ?? null) === 'zenith-firestore-export' && ($data['version'] ?? null) === 1
            ? ($data['collections']['penalty_days'] ?? null) : null;
        if (! is_array($days) || ! array_is_list($days)) {
            $this->error('El fichero no es una exportación de Zenith con la colección penalty_days.');

            return self::INVALID;
        }
        $report = $import->execute($user->id, $days, (bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? 'Simulación. ' : '').'Semanas: '.$report['weeks'].'. Multas importadas: '.$report['imported']
            .'. Ya existentes: '.$report['existing'].'. Documentos ignorados: '.$report['ignored'].'.');

        return self::SUCCESS;
    }
}
