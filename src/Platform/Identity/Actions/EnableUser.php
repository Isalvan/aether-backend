<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

class EnableUser
{
    public function execute(User $user): User
    {
        return DB::transaction(function () use ($user): User {
            $account = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($account->trashed() || $account->isDeleted()) {
                throw new InvalidArgumentException('No se puede habilitar una cuenta eliminada.');
            }

            if ($account->isActive()) {
                return $account;
            }

            if (! $account->isDisabled()) {
                throw new InvalidArgumentException('Solo se puede habilitar una cuenta deshabilitada.');
            }

            $account->status = UserStatus::ACTIVE;
            $account->session_version++;
            $account->save();

            return $account;
        });
    }
}
