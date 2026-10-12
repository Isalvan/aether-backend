<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

class CreateInvitedUser
{
    public function __construct(private AcceptInvitation $acceptInvitation) {}

    public function execute(string $name, string $email, ?string $password, string $invitationToken): User
    {
        return DB::transaction(function () use ($name, $email, $password, $invitationToken): User {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'status' => UserStatus::ACTIVE,
                'role' => UserRole::USER,
            ]);

            $this->acceptInvitation->execute($invitationToken, $user);

            return $user;
        });
    }
}
