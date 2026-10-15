<?php

namespace Zenith\Compliance\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Platform\Applications\ApplicationAccess;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateRecentWeeks;

class EvaluateComplianceCommand extends Command
{
    protected $signature = 'zenith:compliance:evaluate {--user= : UUID o correo de la cuenta} {--weeks=8 : Semanas, incluida la actual (1 a 104)}';

    protected $description = 'Evalúa el cumplimiento semanal de las cuentas activas con acceso a Zenith';

    public function handle(EvaluateRecentWeeks $evaluate, ApplicationAccess $access): int
    {
        $weeks = filter_var($this->option('weeks'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => EvaluateRecentWeeks::MAX_WEEKS]]);
        if ($weeks === false) {
            $this->error('El número de semanas debe estar entre 1 y 104.');

            return self::INVALID;
        }
        $query = User::query()->where('status', UserStatus::ACTIVE);
        $identifier = $this->option('user');
        if ($identifier !== null) {
            $identifier = trim((string) $identifier);
            if ($identifier === '') {
                $this->error('Debe indicar una cuenta.');

                return self::INVALID;
            }
            $query->where(Str::isUuid($identifier) ? 'id' : 'email', strtolower($identifier));
        }
        $count = 0;
        foreach ($query->lazyById(100) as $user) {
            $application = $access->availableFor($user)->where('key', config('zenith.application_key'))->first();
            if ($application === null || ! $access->hasAccess($user, $application)) {
                continue;
            }
            $evaluate->execute($user->id, $weeks);
            $count++;
        }
        if ($identifier !== null && $count === 0) {
            $this->error('No hay una cuenta activa con acceso a Zenith para ese identificador.');

            return self::FAILURE;
        }
        $this->info('Cuentas evaluadas: '.$count.'.');

        return self::SUCCESS;
    }
}
