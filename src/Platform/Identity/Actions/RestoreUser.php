<?php

namespace Platform\Identity\Actions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Exceptions\EmailInUseException;
use Platform\Identity\Models\User;

class RestoreUser
{
    public function __construct(private ProtectLastAdmin $protectLastAdmin, private RecordAuditEntry $audit) {}

    public function execute(User $user, ?User $actor = null, ?string $ipAddress = null): User
    {
        try {
            return DB::transaction(function () use ($user, $actor, $ipAddress): User {
                $this->protectLastAdmin->lock();
                $account = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

                if (! $account->trashed() && ! $account->isDeleted()) {
                    return $account;
                }

                $replacement = User::whereRaw('LOWER(TRIM(email)) = ?', [strtolower(trim($account->email))])
                    ->whereKeyNot($account->getKey())->lockForUpdate()->first();

                if ($replacement !== null) {
                    throw new EmailInUseException;
                }

                $from = $account->status->value;
                // El hook restoring incrementa la versión y restaura siempre en disabled.
                $account->restore();

                $this->audit->execute('identity.user.restored', $actor, $account, ['from' => $from, 'to' => 'disabled'], ipAddress: $ipAddress);

                return $account;
            });
        } catch (QueryException $exception) {
            // Una creación/restauración concurrente puede ganar después de comprobar el correo.
            if (($exception->errorInfo[0] ?? null) === '23505'
                && str_contains($exception->getMessage(), 'users_email_active_unique')) {
                throw new EmailInUseException;
            }

            throw $exception;
        }
    }
}
