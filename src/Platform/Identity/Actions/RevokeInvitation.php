<?php

namespace Platform\Identity\Actions;

use Platform\Identity\Models\Invitation;

class RevokeInvitation
{
    /**
     * Revoca únicamente invitaciones pendientes de forma idempotente.
     */
    public function execute(Invitation $invitation): Invitation
    {
        if ($invitation->isAccepted()) {
            return $invitation;
        }

        if (is_null($invitation->revoked_at)) {
            $invitation->update([
                'revoked_at' => now(),
            ]);
        }

        return $invitation;
    }
}
