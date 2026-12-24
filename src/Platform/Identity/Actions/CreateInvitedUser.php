<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Applications\Actions\GrantInitialApplications;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;

class CreateInvitedUser
{
    public function __construct(
        private ValidateInvitation $validateInvitation,
        private AcceptInvitation $acceptInvitation,
        private RecordOutboxMessage $outbox,
        private GrantInitialApplications $grantInitialApplications,
    ) {}

    public function execute(string $name, string $email, ?string $password, string $invitationToken): User
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($name, $email, $password, $invitationToken): User {
            $invitation = $this->validateInvitation->execute($invitationToken, $email, lockForUpdate: true);

            if ($invitation === null || User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists()) {
                throw new InvalidArgumentException('Los datos de invitación no son válidos.');
            }

            $user = $this->createUser($name, $email, $password);
            $this->acceptInvitation->execute($invitationToken, $user);
            $this->grantInvitedApplications($invitation, $user);

            return $user;
        });
    }

    /**
     * Crea la cuenta para un correo ya verificado por un proveedor externo usando su invitación pendiente,
     * sin token: basta con que el administrador haya invitado ese correo.
     */
    public function executeForVerifiedEmail(string $name, string $email): User
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($name, $email): User {
            $invitation = Invitation::whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($invitation === null || User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists()) {
                throw new InvalidArgumentException('Los datos de invitación no son válidos.');
            }

            $user = $this->createUser($name, $email, null);
            $invitation->update(['accepted_at' => now(), 'accepted_by_user_id' => $user->id]);
            $this->grantInvitedApplications($invitation, $user);

            return $user;
        });
    }

    private function createUser(string $name, string $email, ?string $password): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'status' => UserStatus::ACTIVE,
            'role' => UserRole::USER,
        ]);

        $this->outbox->execute('platform.user.registered', 1, 'platform', 'user', $user->id, ['user_id' => $user->id], $user->id);

        return $user;
    }

    /** Concede y activa las aplicaciones elegidas al invitar, para que la cuenta entre directamente. */
    private function grantInvitedApplications(Invitation $invitation, User $user): void
    {
        $actor = ($invitation->invited_by_user_id !== null ? User::find($invitation->invited_by_user_id) : null) ?? $user;
        $this->grantInitialApplications->execute($user, $invitation->application_ids, $actor);
    }
}
