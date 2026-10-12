<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class ChangePassword
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $user, string $password, ?string $currentPassword = null, ?string $ipAddress = null): User
    {
        return DB::transaction(function () use ($user, $password, $currentPassword, $ipAddress): User {
            $account = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($account->isActive(), 401);

            $hasPassword = $account->password !== null;

            if ($hasPassword && ($currentPassword === null || ! Hash::check($currentPassword, $account->getAuthPassword()))) {
                throw ValidationException::withMessages([
                    'current_password' => ['La contraseña actual no es correcta.'],
                ]);
            }

            if ($hasPassword && Hash::check($password, $account->getAuthPassword())) {
                throw ValidationException::withMessages([
                    'password' => ['La nueva contraseña debe ser distinta de la actual.'],
                ]);
            }

            $account->password = $password;
            $account->remember_token = Str::random(60);
            $account->session_version++;
            $account->save();

            $this->audit->execute(
                $hasPassword ? 'identity.user.password_changed' : 'identity.user.password_set',
                $account,
                $account,
                ipAddress: $ipAddress,
            );

            return $account;
        });
    }
}
