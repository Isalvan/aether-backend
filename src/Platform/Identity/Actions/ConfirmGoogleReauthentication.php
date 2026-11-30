<?php

namespace Platform\Identity\Actions;

use Laravel\Socialite\Two\User as GoogleUser;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

/**
 * Confirma que quien usa la sesión acaba de entrar con el Google vinculado a esa misma
 * cuenta. No inicia sesión ni vincula nada: solo habilita, poco tiempo, una operación
 * sensible como quitar el PIN de Flowt sin conocerlo.
 */
class ConfirmGoogleReauthentication
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(GoogleUser $profile, User $user): void
    {
        if (($profile->user['email_verified'] ?? false) !== true) {
            throw new GoogleAuthException('email_not_verified');
        }

        $subject = (string) $profile->getId();
        $matches = $subject !== '' && UserIdentity::query()
            ->where('provider', UserIdentity::PROVIDER_GOOGLE)
            ->where('provider_subject', $subject)
            ->where('user_id', $user->id)
            ->exists();

        if (! $matches) {
            throw new GoogleAuthException('reauth_mismatch');
        }

        $this->audit->execute('identity.google.reauthenticated', $user, $user);
    }
}
