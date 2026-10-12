<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class GrantApplicationAccess
{
    public function __construct(private RecordAuditEntry $audit, private RecordOutboxMessage $outbox) {}

    public function execute(Application $application, User $user, User $actor, ?string $ipAddress = null): UserApplication
    {
        return DB::transaction(function () use ($application, $user, $actor, $ipAddress): UserApplication {
            // El bloqueo del catálogo serializa también la creación de una asignación inexistente.
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $user = User::withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($user->trashed() || $user->isDeleted()) {
                throw new ConflictHttpException('No se puede conceder acceso a una cuenta eliminada.');
            }

            $assignment = UserApplication::firstOrNew(['application_id' => $application->id, 'user_id' => $user->id]);
            if ($assignment->granted_at === null) {
                $assignment->granted_at = now();
                $assignment->granted_by_user_id = $actor->id;
                $assignment->save();
                $this->audit->execute('applications.access.granted', $actor, $application, ['user_id' => $user->id], ipAddress: $ipAddress);
                $this->outbox->execute('platform.application.access_granted', 1, 'platform', 'application', $application->id, [
                    'user_id' => $user->id,
                    'application_id' => $application->id,
                    'application_key' => $application->key,
                ], $user->id);
            }

            return $assignment->load('user');
        });
    }
}
