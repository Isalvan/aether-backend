<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

class DisableUser
{
    public function execute(User $user): User
    {
        return DB::transaction(function () use ($user): User {
            $account = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($account->trashed() || $account->isDeleted()) {
                throw new InvalidArgumentException('No se puede deshabilitar una cuenta eliminada.');
            }

            if ($account->isDisabled()) {
                return $account;
            }

            if (! $account->isActive()) {
                throw new InvalidArgumentException('Solo se puede deshabilitar una cuenta activa.');
            }

            $account->status = UserStatus::DISABLED;
            $account->session_version++;
            $account->save();

            return $account;
        });
    }
}
