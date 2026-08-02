<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\Invitation;

class CreateInvitation
{
    public function __construct(
        private GenerateInvitationToken $tokenGenerator = new GenerateInvitationToken
    ) {}

    /**
     * Crea una nueva invitación revocando previamente cualquier invitación pendiente anterior para el mismo e-mail.
     *
     * @return array{invitation: Invitation, token: string}
     */
    public function execute(string $email, ?string $invitedByUserId = null, ?int $expirationDays = null): array
    {
        $normalizedEmail = strtolower(trim($email));
        $expirationDays ??= (int) config('platform.invitations.ttl_days', 7);

        return DB::transaction(function () use ($normalizedEmail, $invitedByUserId, $expirationDays) {
            // Revocar invitaciones pendientes anteriores para el mismo e-mail
            Invitation::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $tokenData = $this->tokenGenerator->execute();

            $invitation = Invitation::create([
                'email' => $normalizedEmail,
                'token_hash' => $tokenData['hash'],
                'invited_by_user_id' => $invitedByUserId,
                'expires_at' => now()->addDays($expirationDays),
            ]);

            return [
                'invitation' => $invitation,
                'token' => $tokenData['token'],
            ];
        });
    }
}
