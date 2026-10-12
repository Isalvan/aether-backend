<?php

namespace Platform\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Exceptions\LoginMethodRequiredException;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

class UnlinkGoogleIdentity
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $account = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $identity = $account->identities()->where('provider', UserIdentity::PROVIDER_GOOGLE)->lockForUpdate()->first();

            if ($identity === null) {
                return;
            }

            if ($account->password === null) {
                throw new LoginMethodRequiredException;
            }

            $identity->delete();
            $this->audit->execute('identity.google.unlinked', $account, $account);
        });
    }
}
