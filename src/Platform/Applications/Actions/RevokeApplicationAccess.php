<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

/**
 * Quita la aplicación a la cuenta, aunque esté abierta a todas o nunca haya entrado. Cada petición comprueba
 * el bloqueo, así que se corta desde este momento. No borra datos, activación, conexiones ni tokens: al
 * devolvérsela sigue donde estaba.
 */
class RevokeApplicationAccess
{
    public function __construct(private RecordAuditEntry $audit, private NotifyChange $notify) {}

    public function execute(Application $application, User $user, User $actor, ?string $ipAddress = null): void
    {
        DB::transaction(function () use ($application, $user, $actor, $ipAddress): void {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $assignment = UserApplication::firstOrNew(['application_id' => $application->id, 'user_id' => $user->id]);

            if ($assignment->blocked_at === null) {
                $assignment->blocked_at = now();
                $assignment->blocked_by_user_id = $actor->id;
                $assignment->granted_at = null;
                $assignment->granted_by_user_id = null;
                $assignment->save();
                $this->audit->execute('applications.access.revoked', $actor, $application, ['user_id' => $user->id], ipAddress: $ipAddress);
                $this->notify->execute($user->id, $application->key, 'access', 'revoked');
            }
        });
    }
}
