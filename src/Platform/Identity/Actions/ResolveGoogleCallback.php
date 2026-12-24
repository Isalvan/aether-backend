<?php

namespace Platform\Identity\Actions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Socialite\Two\User as GoogleUser;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

class ResolveGoogleCallback
{
    public function __construct(
        private CreateInvitedUser $createInvitedUser,
        private LinkGoogleIdentity $linkGoogleIdentity,
        private RecordAuditEntry $audit,
    ) {}

    /** @return array{user: User, action: string} */
    public function execute(GoogleUser $profile, string $intent, ?string $invitationToken, ?User $currentUser, ?int $sessionVersion): array
    {
        if (($profile->user['email_verified'] ?? false) !== true) {
            throw new GoogleAuthException('email_not_verified');
        }

        $subject = (string) $profile->getId();
        $email = strtolower(trim((string) $profile->getEmail()));

        if (Validator::make(['subject' => $subject, 'email' => $email], [
            'subject' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ])->fails()) {
            throw new GoogleAuthException('provider_error');
        }

        // La intención de vincular nunca inicia sesión en la cuenta propietaria de otro sub.
        if ($intent === 'link') {
            if ($currentUser === null || $sessionVersion === null) {
                throw new GoogleAuthException('unauthenticated');
            }

            return [
                'user' => $this->linkGoogleIdentity->execute($currentUser, $subject, $email, $sessionVersion),
                'action' => 'linked',
            ];
        }

        try {
            return DB::transaction(function () use ($profile, $subject, $email, $intent, $invitationToken): array {
                $identity = UserIdentity::where('provider', UserIdentity::PROVIDER_GOOGLE)
                    ->where('provider_subject', $subject)->first();

                if ($identity !== null) {
                    // El mismo orden de bloqueos que al desvincular: cuenta, después identidad.
                    $account = User::whereKey($identity->user_id)->lockForUpdate()->first();
                    $identity = UserIdentity::whereKey($identity->id)->lockForUpdate()->first();

                    if ($account === null || ! $account->isActive() || $identity === null) {
                        throw new GoogleAuthException('not_allowed');
                    }

                    $account->forceFill(['last_login_at' => now()])->saveQuietly();
                    $identity->forceFill(['last_used_at' => now()])->save();

                    return ['user' => $account, 'action' => 'login'];
                }

                if ($intent === 'register' && $invitationToken === null) {
                    throw new GoogleAuthException('not_allowed');
                }

                $name = trim((string) $profile->getName());
                $name = mb_substr($name !== '' ? $name : 'Usuario', 0, 255);
                // Con token se valida esa invitación; sin él (entrar con Google) basta una invitación pendiente
                // para el correo verificado por Google. Sin ninguna de las dos, not_allowed.
                $account = $invitationToken !== null
                    ? $this->createInvitedUser->execute($name, $email, null, $invitationToken)
                    : $this->createInvitedUser->executeForVerifiedEmail($name, $email);
                $account->forceFill(['email_verified_at' => now(), 'last_login_at' => now()])->saveQuietly();
                $account->identities()->create([
                    'provider' => UserIdentity::PROVIDER_GOOGLE,
                    'provider_subject' => $subject,
                    'provider_email' => $email,
                    'linked_at' => now(),
                    'last_used_at' => now(),
                ]);

                $this->audit->execute('identity.google.linked', $account, $account);
                $this->audit->execute('identity.user.registered_with_google', $account, $account);

                return ['user' => $account, 'action' => 'registered'];
            });
        } catch (InvalidArgumentException $exception) {
            throw new GoogleAuthException('not_allowed');
        } catch (QueryException $exception) {
            // Capturar fuera de la transacción: PostgreSQL aborta la transacción al violar un índice.
            if (($exception->errorInfo[0] ?? null) === '23505') {
                if (str_contains($exception->getMessage(), 'user_identities_provider_provider_subject_unique')
                    || str_contains($exception->getMessage(), 'user_identities_user_id_provider_unique')) {
                    throw new GoogleAuthException('already_linked');
                }

                if (str_contains($exception->getMessage(), 'users_email_active_unique')) {
                    throw new GoogleAuthException('not_allowed');
                }
            }

            throw $exception;
        }
    }
}
