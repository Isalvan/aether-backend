<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Models\User;

class ChangeUserRole
{
    public function __construct(private ProtectLastAdmin $protectLastAdmin, private RecordAuditEntry $audit) {}

    public function execute(User $user, UserRole $role, ?User $actor = null, ?string $ipAddress = null, bool $requireActive = false): User
    {
        return DB::transaction(function () use ($user, $role, $actor, $ipAddress, $requireActive): User {
            $this->protectLastAdmin->lock();
            $account = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($account->trashed() || $account->isDeleted()) {
                throw new InvalidArgumentException('No se puede cambiar el rol de una cuenta eliminada.');
            }

            // Los comandos exigen una cuenta activa; comprobarlo también bajo el bloqueo.
            if ($requireActive && ! $account->isActive()) {
                throw new InvalidArgumentException('Solo se puede cambiar el rol por consola de una cuenta activa.');
            }

            if ($account->role === $role) {
                return $account;
            }

            if ($role === UserRole::USER) {
                $this->protectLastAdmin->execute($account);
            }

            $from = $account->role->value;
            $account->role = $role;
            $account->session_version++;
            $account->save();

            $this->audit->execute('identity.user.role_changed', $actor, $account, ['from' => $from, 'to' => $role->value], ipAddress: $ipAddress);

            return $account;
        });
    }
}
