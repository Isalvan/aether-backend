<?php

namespace Platform\Accounts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class UpdateProfile
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $user, string $name, ?string $ipAddress = null): User
    {
        return DB::transaction(function () use ($user, $name, $ipAddress): User {
            $account = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($account->name === $name) {
                return $account;
            }

            $account->name = $name;
            $account->save();
            $this->audit->execute('identity.user.profile_updated', $account, $account, ipAddress: $ipAddress);

            return $account;
        });
    }
}
