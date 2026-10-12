<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class RevokeApplicationAccess
{
    public function __construct(private RecordAuditEntry $audit) {}

    public function execute(Application $application, User $user, User $actor, ?string $ipAddress = null): void
    {
        DB::transaction(function () use ($application, $user, $actor, $ipAddress): void {
            $application = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $assignment = UserApplication::where('application_id', $application->id)->where('user_id', $user->id)->first();

            if ($assignment?->granted_at !== null) {
                $assignment->granted_at = null;
                $assignment->granted_by_user_id = null;
                $assignment->save();
                $this->audit->execute('applications.access.revoked', $actor, $application, ['user_id' => $user->id], ipAddress: $ipAddress);
            }
        });
    }
}
