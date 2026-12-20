<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Events\UserDeactivated;
use Platform\Identity\Models\User;
use Platform\Mcp\OAuth\AuthorizationServer;

class DisableUser
{
    public function __construct(private ProtectLastAdmin $protectLastAdmin, private RecordAuditEntry $audit, private AuthorizationServer $oauth) {}

    public function execute(User $user, ?User $actor = null, ?string $ipAddress = null): User
    {
        return DB::transaction(function () use ($user, $actor, $ipAddress): User {
            $this->protectLastAdmin->lock();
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

            $this->protectLastAdmin->execute($account);

            $account->status = UserStatus::DISABLED;
            $account->session_version++;
            $account->save();
            $this->oauth->revokeAllForUser($account);
            $account->tokens()->delete();

            $this->audit->execute('identity.user.disabled', $actor, $account, ['from' => 'active', 'to' => 'disabled'], ipAddress: $ipAddress);
            event(new UserDeactivated($account->id));

            return $account;
        });
    }
}
