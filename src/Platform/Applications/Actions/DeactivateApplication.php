<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class DeactivateApplication
{
    public function __construct(private ApplicationAccess $access) {}

    public function execute(User $user, string $key): Application
    {
        return DB::transaction(function () use ($user, $key): Application {
            $application = Application::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            $application = $this->access->availableFor($user)->whereKey($application->id)->firstOrFail();
            if ($application->is_mandatory) {
                throw new ConflictHttpException('No se puede desactivar una aplicación obligatoria.');
            }

            if ($this->access->activatesByItself($application)) {
                throw new ConflictHttpException('Esta aplicación está abierta a todas las cuentas y no se puede desactivar.');
            }

            $assignment = $this->access->assignment($user, $application);
            if ($assignment?->activated_at !== null) {
                $assignment->activated_at = null;
                $assignment->save();
            }

            return $application;
        });
    }
}
