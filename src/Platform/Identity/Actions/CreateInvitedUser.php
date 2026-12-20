<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

class CreateInvitedUser
{
    public function __construct(
        private ValidateInvitation $validateInvitation,
        private AcceptInvitation $acceptInvitation,
        private RecordOutboxMessage $outbox,
    ) {}

    public function execute(string $name, string $email, ?string $password, string $invitationToken): User
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($name, $email, $password, $invitationToken): User {
            if ($this->validateInvitation->execute($invitationToken, $email, lockForUpdate: true) === null
                || User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists()) {
                throw new InvalidArgumentException('Los datos de invitación no son válidos.');
            }

            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'status' => UserStatus::ACTIVE,
                'role' => UserRole::USER,
            ]);

            $this->acceptInvitation->execute($invitationToken, $user);
            $this->outbox->execute('platform.user.registered', 1, 'platform', 'user', $user->id, ['user_id' => $user->id], $user->id);

            return $user;
        });
    }
}
