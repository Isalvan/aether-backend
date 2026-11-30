<?php

namespace Automation\Penalties\Commands;

use Automation\Penalties\Actions\ImportPenaltyHistory;
use Automation\Penalties\Actions\UpdatePenaltyRule;
use Automation\Penalties\Exceptions\InvalidPenaltyRule;
use Flowt\Contracts\WalletDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use JsonException;
use Platform\Identity\Models\User;

class ImportPenaltyHistoryCommand extends Command
{
    protected $signature = 'automation:penalties:import-history {file : Exportación de Zenith con penalty_days} {--user= : UUID o correo de la cuenta} {--dry-run : Muestra el resultado sin guardar} {--activate : Activa la regla con las carteras e importe de la última multa importada del worker}';

    protected $description = 'Importa las multas que ya cobró el worker antiguo para que el backend no las repita';

    public function handle(ImportPenaltyHistory $import, WalletDirectory $wallets, UpdatePenaltyRule $rules): int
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
        if ($this->option('activate')) {
            // Mismas huchas e importe que el worker; desde esta semana multa el backend (apaga antes el worker).
            $legacy = $wallets->legacyPenaltyWallets($user->id);
            if ($legacy === null) {
                $this->error('No hay ninguna multa del worker importada en Flowt: configura la regla desde la API.');

                return self::FAILURE;
            }
            if (! $this->option('dry-run')) {
                try {
                    $rules->execute($user, ['enabled' => true] + $legacy);
                } catch (InvalidPenaltyRule $exception) {
                    $this->error('No se pudo activar la regla: '.implode(' ', array_merge(...array_values($exception->errors))));

                    return self::FAILURE;
                }
            }
            $this->info(($this->option('dry-run') ? 'Se activaría' : 'Regla activada').': '.number_format($legacy['amount_minor'] / 100, 2, ',', '.').' '.$legacy['currency']
                .' de '.$legacy['source_wallet_id'].' a '.$legacy['target_wallet_id'].'.');
        }

        return self::SUCCESS;
    }
}
