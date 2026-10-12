<?php

namespace Platform\Identity\Actions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class RevokeOtherSessions
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $user, int $sessionVersion, ?string $ipAddress = null): User
    {
        return DB::transaction(function () use ($user, $sessionVersion, $ipAddress): User {
            $account = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($sessionVersion !== $account->session_version) {
                throw new AuthenticationException;
            }

            abort_unless($account->isActive(), 401);

            $account->session_version++;
            $account->save();

            $this->audit->execute('identity.user.sessions_revoked', $account, $account, ipAddress: $ipAddress);

            return $account;
        });
    }
}
