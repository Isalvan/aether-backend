<?php

namespace Platform\Identity\Actions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

class LinkGoogleIdentity
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $user, string $subject, string $email, int $sessionVersion): User
    {
        try {
            return DB::transaction(function () use ($user, $subject, $email, $sessionVersion): User {
                $account = User::whereKey($user->getKey())->lockForUpdate()->first();

                if ($account === null || ! $account->isActive() || $account->session_version !== $sessionVersion) {
                    throw new GoogleAuthException('unauthenticated');
                }

                if (UserIdentity::where('provider', UserIdentity::PROVIDER_GOOGLE)
                    ->where(function ($query) use ($account, $subject) {
                        $query->where('user_id', $account->id)->orWhere('provider_subject', $subject);
                    })->exists()) {
                    throw new GoogleAuthException('already_linked');
                }

                $account->identities()->create([
                    'provider' => UserIdentity::PROVIDER_GOOGLE,
                    'provider_subject' => $subject,
                    'provider_email' => $email,
                    'linked_at' => now(),
                ]);

                $this->audit->execute('identity.google.linked', $account, $account);

                return $account;
            });
        } catch (QueryException $exception) {
            // La restricción única resuelve también dos enlaces simultáneos del mismo sub.
            if (($exception->errorInfo[0] ?? null) === '23505'
                && (str_contains($exception->getMessage(), 'user_identities_provider_provider_subject_unique')
                    || str_contains($exception->getMessage(), 'user_identities_user_id_provider_unique'))) {
                throw new GoogleAuthException('already_linked');
            }

            throw $exception;
        }
    }
}
