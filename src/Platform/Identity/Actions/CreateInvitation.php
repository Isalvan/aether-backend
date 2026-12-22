<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;

class CreateInvitation
{
    public function __construct(
        private GenerateInvitationToken $tokenGenerator = new GenerateInvitationToken
    ) {}

    /**
     * Crea una nueva invitación revocando previamente cualquier invitación pendiente anterior para el mismo e-mail.
     *
     * @param  list<string>  $applicationIds  aplicaciones a las que se concede acceso al aceptarla
     * @return array{invitation: Invitation, token: string}
     */
    public function execute(string $email, ?string $invitedByUserId = null, ?int $expirationDays = null, ?User $actor = null, ?string $ipAddress = null, array $applicationIds = []): array
    {
        $normalizedEmail = strtolower(trim($email));
        $expirationDays ??= (int) config('platform.invitations.ttl_days', 7);

        return DB::transaction(function () use ($normalizedEmail, $invitedByUserId, $expirationDays, $actor, $ipAddress, $applicationIds) {
            $audit = app(RecordAuditEntry::class);

            // El índice parcial incluye también las caducadas sin consumir ni revocar.
            $previousInvitations = Invitation::whereRaw('LOWER(TRIM(email)) = ?', [$normalizedEmail])
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->get();

            foreach ($previousInvitations as $previousInvitation) {
                $previousInvitation->update(['revoked_at' => now()]);
                $audit->execute('identity.invitation.revoked', $actor, $previousInvitation, ['reason' => 'superseded'], ipAddress: $ipAddress);
            }

            $tokenData = $this->tokenGenerator->execute();

            $invitation = Invitation::create([
                'email' => $normalizedEmail,
                'token_hash' => $tokenData['hash'],
                'invited_by_user_id' => $invitedByUserId,
                'expires_at' => now()->addDays($expirationDays),
                'application_ids' => array_values(array_unique($applicationIds)),
            ]);

            $audit->execute('identity.invitation.created', $actor, $invitation, ['expires_in_days' => $expirationDays] + ($invitation->application_ids === [] ? [] : ['application_count' => count($invitation->application_ids)]), ipAddress: $ipAddress);

            return [
                'invitation' => $invitation,
                'token' => $tokenData['token'],
            ];
        });
    }
}
