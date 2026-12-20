<?php

namespace Flowt\Mail;

use Platform\Applications\ApplicationAccess;
use Platform\Identity\Models\User;

class MailUserAccess
{
    public function __construct(private ApplicationAccess $access) {}

    public function allows(string $userId): bool
    {
        $user = User::query()->find($userId);
        if ($user === null || ! $user->isActive()) {
            return false;
        }
        $application = $this->access->catalogFor($user)->where('key', 'flowt')->first();

        return $application !== null && $this->access->hasAccess($user, $application);
    }
}
