<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Events\UserDeactivated;
use Platform\Identity\Models\User;
use Platform\Mcp\OAuth\AuthorizationServer;

class DeleteUser
{
    public function __construct(private ProtectLastAdmin $protectLastAdmin, private RecordAuditEntry $audit, private AuthorizationServer $oauth) {}

    public function execute(User $user, ?User $actor = null, ?string $ipAddress = null): User
    {
        return DB::transaction(function () use ($user, $actor, $ipAddress): User {
            $this->protectLastAdmin->lock();
            $account = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($account->trashed()) {
                return $account;
            }

            $this->protectLastAdmin->execute($account);
            $from = $account->status->value;
            // El hook deleting invalida las sesiones y establece deleted.
            $account->delete();
            $this->oauth->revokeAllForUser($account);
            $account->tokens()->delete();

            $this->audit->execute('identity.user.deleted', $actor, $account, ['from' => $from, 'to' => 'deleted'], ipAddress: $ipAddress);
            event(new UserDeactivated($account->id));

            return $account;
        });
    }
}
