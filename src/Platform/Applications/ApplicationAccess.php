<?php

namespace Platform\Applications;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Identity\Models\User;

/**
 * Contrato público de disponibilidad, activación y acceso para los módulos del ecosistema.
 *
 * Una cuenta de Aether entra en todas las aplicaciones abiertas (everyone) sin activarlas, salvo en las
 * que el administrador le haya quitado en el Hub (blocked_at). El bloqueo manda sobre todo lo demás.
 */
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
        })->whereDoesntHave('userApplications', fn (Builder $query) => $query
            ->where('user_id', $user->id)->whereNotNull('blocked_at'));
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
        $blocked = $assignment?->blocked_at !== null;
        $available = ! $blocked && match ($application->status) {
            ApplicationStatus::ACTIVE => $application->availability === ApplicationAvailability::EVERYONE || $granted,
            ApplicationStatus::DEVELOPMENT => $granted,
            ApplicationStatus::DISABLED => false,
        };
        $activated = $assignment?->activated_at !== null || ($available && $this->activatesByItself($application));

        return ['available' => $available, 'activated' => $activated, 'access' => $available && $activated];
    }

    /** Obligatorias y abiertas a todas las cuentas: no hace falta activarlas ni se pueden desactivar. */
    public function activatesByItself(Application $application): bool
    {
        return $application->is_mandatory || $application->availability === ApplicationAvailability::EVERYONE;
    }

    /** El administrador le ha quitado esta aplicación: también se para lo que hace sola para esa cuenta. */
    public function isBlocked(string $userId, string $key): bool
    {
        return UserApplication::query()->where('user_id', $userId)->whereNotNull('blocked_at')
            ->whereHas('application', fn (Builder $query) => $query->where('key', $key))->exists();
    }

    /** Tiene acceso y ya la ha abierto alguna vez: a quien nunca ha entrado no se le evalúa ni se le avisa de nada. */
    public function isInUse(User $user, Application $application): bool
    {
        return $this->hasAccess($user, $application) && $this->assignment($user, $application)?->activated_at !== null;
    }

    /** Apunta la primera entrada en una aplicación que no necesita activarse. */
    public function recordFirstUse(User $user, Application $application): void
    {
        if ($this->assignment($user, $application)?->activated_at !== null) {
            return;
        }
        $assignment = UserApplication::query()->createOrFirst(['user_id' => $user->id, 'application_id' => $application->id], ['activated_at' => now()]);
        UserApplication::query()->whereKey($assignment->id)->whereNull('activated_at')->update(['activated_at' => now()]);
    }

    public function hasAccess(User $user, Application $application): bool
    {
        return $this->state($user, $application)['access'];
    }
}
