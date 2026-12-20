<?php

namespace Platform\Identity\Actions;

use Platform\Identity\Models\Invitation;

class ValidateInvitation
{
    /**
     * Valida un token de invitación sin exponer información sensible. El bloqueo requiere una transacción abierta.
     */
    public function execute(string $token, string $email, bool $lockForUpdate = false): ?Invitation
    {
        $normalizedEmail = strtolower(trim($email));
        $tokenHash = hash('sha256', $token);

        $query = Invitation::where('token_hash', $tokenHash);
        $invitation = ($lockForUpdate ? $query->lockForUpdate() : $query)->first();

        if (! $invitation) {
            return null;
        }

        if (strtolower(trim($invitation->email)) !== $normalizedEmail) {
            return null;
        }

        if (! $invitation->isPending()) {
            return null;
        }

        return $invitation;
    }
}
