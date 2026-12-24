<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\Actions\GrantInitialApplications;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\Invitation;
use Platform\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Un administrador crea directamente una cuenta con contraseña, sin invitación, y le concede aplicaciones. */
class CreateUserByAdmin
{
    public function __construct(
        private RecordAuditEntry $audit,
        private RecordOutboxMessage $outbox,
        private GrantInitialApplications $grantInitialApplications,
    ) {}

    /** @param  list<string>  $applicationIds */
    public function execute(string $name, string $email, string $password, array $applicationIds, User $actor, ?string $ipAddress = null): User
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($name, $email, $password, $applicationIds, $actor, $ipAddress): User {
            if (User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->lockForUpdate()->exists()) {
                throw new ConflictHttpException('Ya existe una cuenta con ese correo electrónico.');
            }

            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'status' => UserStatus::ACTIVE,
                'role' => UserRole::USER,
            ]);

            // Una invitación pendiente para ese correo ya no tiene sentido: la cuenta existe.
            Invitation::whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $this->audit->execute('identity.user.created_by_admin', $actor, $user, [], ipAddress: $ipAddress);
            $this->outbox->execute('platform.user.registered', 1, 'platform', 'user', $user->id, ['user_id' => $user->id], $user->id);
            $this->grantInitialApplications->execute($user, $applicationIds, $actor, $ipAddress);

            return $user;
        });
    }
}
