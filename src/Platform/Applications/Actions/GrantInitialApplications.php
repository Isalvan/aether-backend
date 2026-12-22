<?php

namespace Platform\Applications\Actions;

use Platform\Applications\ApplicationAccess;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;

/** Concede y activa aplicaciones a una cuenta nueva para que entre directamente, sin pasos del administrador después. */
class GrantInitialApplications
{
    public function __construct(
        private GrantApplicationAccess $grantAccess,
        private ActivateApplication $activateApplication,
        private ApplicationAccess $access,
    ) {}

    /** @param  list<string>  $applicationIds */
    public function execute(User $user, array $applicationIds, User $actor, ?string $ipAddress = null): void
    {
        if ($applicationIds === []) {
            return;
        }

        foreach (Application::whereIn('id', $applicationIds)->orderBy('key')->get() as $application) {
            $this->grantAccess->execute($application, $user, $actor, $ipAddress);

            // Una aplicación deshabilitada queda concedida pero sin activar: se activará si vuelve a estar disponible.
            if ($this->access->state($user, $application->fresh())['available']) {
                $this->activateApplication->execute($user, $application->key);
            }
        }
    }
}
