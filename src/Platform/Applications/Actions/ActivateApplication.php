<?php

namespace Platform\Applications\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Identity\Models\User;

class ActivateApplication
{
    public function __construct(private ApplicationAccess $access) {}

    public function execute(User $user, string $key): Application
    {
        return DB::transaction(function () use ($user, $key): Application {
            $application = Application::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            // Consultar la concesión después de adquirir el bloqueo, también si hubo una revocación concurrente.
            $application = $this->access->availableFor($user)->whereKey($application->id)->firstOrFail();

            if (! $this->access->state($user, $application)['activated']) {
                $assignment = UserApplication::firstOrNew(['application_id' => $application->id, 'user_id' => $user->id]);
                $assignment->activated_at = now();
                $assignment->save();
                $application->unsetRelation('userApplications');
                $application->load(['userApplications' => fn ($query) => $query->where('user_id', $user->id)]);
            }

            return $application;
        });
    }
}
