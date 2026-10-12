<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;

class RevokeInvitation
{
    /**
     * Revoca únicamente invitaciones pendientes de forma idempotente.
     */
    public function execute(Invitation $invitation, ?User $actor = null, ?string $ipAddress = null): Invitation
    {
        return DB::transaction(function () use ($invitation, $actor, $ipAddress): Invitation {
            $lockedInvitation = Invitation::whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedInvitation->isAccepted()) {
                throw new InvalidArgumentException('Una invitación aceptada no se puede revocar.');
            }

            if ($lockedInvitation->revoked_at === null && $lockedInvitation->expires_at->isFuture()) {
                $lockedInvitation->update(['revoked_at' => now()]);
                app(RecordAuditEntry::class)->execute('identity.invitation.revoked', $actor, $lockedInvitation, ipAddress: $ipAddress);
            }

            return $lockedInvitation;
        });
    }
}
