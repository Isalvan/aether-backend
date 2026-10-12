<?php

namespace Platform\Identity\Actions;

use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Exceptions\LastAdminException;
use Platform\Identity\Models\User;

class ProtectLastAdmin
{
    /** Bloquear antes de la cuenta objetivo, dentro de la transacción de cada acción. */
    public function lock(): void
    {
        User::where('role', UserRole::ADMIN)
            ->where('status', UserStatus::ACTIVE)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** Las filas válidas deben seguir bloqueadas hasta confirmar el cambio y su auditoría. */
    public function execute(User $user): void
    {
        if ($user->role !== UserRole::ADMIN || ! $user->isActive() || $user->trashed()) {
            return;
        }

        // Volver a consultar tras esperar por los bloqueos: otro administrador puede haber cambiado.
        if (! User::where('role', UserRole::ADMIN)
            ->where('status', UserStatus::ACTIVE)
            ->whereKeyNot($user->getKey())
            ->exists()) {
            throw new LastAdminException;
        }
    }
}
