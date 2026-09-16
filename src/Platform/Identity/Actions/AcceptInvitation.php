<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;

class AcceptInvitation
{
    /**
     * Marca una invitación como aceptada asociándole el usuario creador de forma transaccional.
     */
    public function execute(string $token, User $user): Invitation
    {
        $tokenHash = hash('sha256', $token);

        return DB::transaction(function () use ($tokenHash, $user) {
            /** @var Invitation|null $invitation */
            $invitation = Invitation::where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $invitation) {
                throw new InvalidArgumentException('Invitación no encontrada o token inválido.');
            }

            if (strtolower(trim($invitation->email)) !== strtolower(trim($user->email))) {
                throw new InvalidArgumentException('El e-mail del usuario no coincide con el e-mail invitado.');
            }

            if (! $invitation->isPending()) {
                throw new InvalidArgumentException('La invitación no está en estado pendiente (expirada, revocada o ya aceptada).');
            }

            if (! $user->isActive()) {
                throw new InvalidArgumentException('La cuenta no está activa.');
            }

            $invitation->update([
                'accepted_at' => now(),
                'accepted_by_user_id' => $user->id,
            ]);

            return $invitation;
        });
    }
}
