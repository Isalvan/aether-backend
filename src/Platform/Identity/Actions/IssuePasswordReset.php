<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class IssuePasswordReset
{
    public function __construct(private RecordAuditEntry $audit) {}

    /** @return array{token: string, expires_at: string} */
    public function execute(User $user, User $actor, ?string $ipAddress = null): array
    {
        return DB::transaction(function () use ($user, $actor, $ipAddress): array {
            $account = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($account->trashed() || ! $account->isActive()) {
                throw new InvalidArgumentException('Solo se puede emitir un restablecimiento para una cuenta activa.');
            }

            // createToken usa el repositorio, elimina el token anterior y guarda solo el hash; no notifica.
            $token = Password::broker('users')->createToken($account);
            DB::table(config('auth.passwords.users.table'))
                ->where('email', $account->getEmailForPasswordReset())
                ->update(['user_id' => $account->getKey()]);
            $createdAt = DB::table(config('auth.passwords.users.table'))
                ->where('email', $account->getEmailForPasswordReset())
                ->value('created_at');
            $expiresAt = Carbon::parse($createdAt)->addMinutes((int) config('platform.auth.password_reset_ttl_minutes'));

            $this->audit->execute('identity.user.password_reset_issued', $actor, $account, ipAddress: $ipAddress);

            return ['token' => $token, 'expires_at' => $expiresAt->toISOString()];
        });
    }
}
