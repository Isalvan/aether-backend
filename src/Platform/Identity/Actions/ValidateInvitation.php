<?php

namespace Platform\Identity\Actions;

use Platform\Identity\Models\Invitation;

class ValidateInvitation
{
    /**
     * Valida un token de invitación sin exponer información sensible.
     */
    public function execute(string $token, string $email): ?Invitation
    {
        $normalizedEmail = strtolower(trim($email));
        $tokenHash = hash('sha256', $token);

        $invitation = Invitation::where('token_hash', $tokenHash)->first();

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
