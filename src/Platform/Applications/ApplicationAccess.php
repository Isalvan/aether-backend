<?php

namespace Platform\Applications;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Identity\Models\User;

/** Contrato público de disponibilidad, activación y acceso para los módulos del ecosistema. */
class ApplicationAccess
{
    /** @return Builder<Application> */
    public function catalogFor(User $user): Builder
    {
        // La proyección identifica para quién se cargó la relación, incluso cuando está vacía.
        return Application::query()->select('applications.*')
            ->selectRaw('CAST(? AS uuid) AS access_user_id', [$user->id])
            ->with([
                'userApplications' => fn (HasMany $query) => $query->where('user_id', $user->id),
            ]);
    }

    /** @return Builder<Application> */
    public function availableFor(User $user): Builder
    {
        return $this->catalogFor($user)->where(function (Builder $query) use ($user): void {
            $query->where(function (Builder $query): void {
                $query->where('status', ApplicationStatus::ACTIVE)
                    ->where('availability', ApplicationAvailability::EVERYONE);
            })->orWhere(function (Builder $query) use ($user): void {
                $query->whereIn('status', [ApplicationStatus::ACTIVE, ApplicationStatus::DEVELOPMENT])
                    ->whereHas('userApplications', fn (Builder $query) => $query
                        ->where('user_id', $user->id)->whereNotNull('granted_at'));
            });
        });
    }

    public function assignment(User $user, Application $application): ?UserApplication
    {
        if ($application->relationLoaded('userApplications') && $application->getAttribute('access_user_id') === $user->id) {
            return $application->userApplications->firstWhere('user_id', $user->id);
        }

        return $application->userApplications()->where('user_id', $user->id)->first();
    }

    /** @return array{available: bool, activated: bool, access: bool} */
    public function state(User $user, Application $application): array
    {
        $assignment = $this->assignment($user, $application);
        $granted = $assignment?->granted_at !== null;
        $available = match ($application->status) {
            ApplicationStatus::ACTIVE => $application->availability === ApplicationAvailability::EVERYONE || $granted,
            ApplicationStatus::DEVELOPMENT => $granted,
            ApplicationStatus::DISABLED => false,
        };
        $activated = $assignment?->activated_at !== null || ($application->is_mandatory && $available);

        return ['available' => $available, 'activated' => $activated, 'access' => $available && $activated];
    }

    public function hasAccess(User $user, Application $application): bool
    {
        return $this->state($user, $application)['access'];
    }
}
