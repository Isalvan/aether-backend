<?php

namespace Platform\Applications\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Identity\Models\User;

class ApplicationPayload
{
    public function __construct(private ApplicationAccess $access) {}

    /** @return array<string, mixed> */
    public function forUser(User $user, Application $application): array
    {
        return [
            'key' => $application->key,
            'name' => $application->name,
            'description' => $application->description,
            'icon_url' => $application->icon_url,
            'frontend_url' => $application->frontend_url,
            'version' => $application->version,
            'is_mandatory' => $application->is_mandatory,
            'activated' => $this->access->state($user, $application)['activated'],
            'activated_at' => $this->access->assignment($user, $application)?->activated_at?->toISOString(),
            'public_config' => $application->public_config,
            'hub_card_url' => $this->hubCardUrl($application),
        ];
    }

    /** La ficha del catálogo manda; si no, la ruta `hub-card.<clave>` de este backend. */
    private function hubCardUrl(Application $application): ?string
    {
        $url = $application->public_config->hub_card_url ?? null;
        if (is_string($url) && Str::isUrl($url, ['http', 'https'])) {
            return $url;
        }
        $route = 'hub-card.'.$application->key;

        return Route::has($route) ? route($route, [], false) : null;
    }

    /** @return array<string, mixed> */
    public function admin(Application $application): array
    {
        return [
            'id' => $application->id,
            'key' => $application->key,
            'name' => $application->name,
            'description' => $application->description,
            'icon_url' => $application->icon_url,
            'frontend_url' => $application->frontend_url,
            'version' => $application->version,
            'status' => $application->status->value,
            'availability' => $application->availability->value,
            'is_mandatory' => $application->is_mandatory,
            'public_config' => $application->public_config,
            'created_at' => $application->created_at->toISOString(),
            'updated_at' => $application->updated_at->toISOString(),
            'users_granted_count' => $application->users_granted_count,
            'users_activated_count' => $application->users_activated_count,
        ];
    }

    /** @return array<string, mixed> */
    public function userAccess(UserApplication $assignment): array
    {
        return [
            'user' => [
                'id' => $assignment->user->id,
                'name' => $assignment->user->name,
                'email' => $assignment->user->email,
                'status' => $assignment->user->status->value,
            ],
            'granted_at' => $assignment->granted_at?->toISOString(),
            'granted_by_user_id' => $assignment->granted_by_user_id,
            'activated_at' => $assignment->activated_at?->toISOString(),
            'blocked_at' => $assignment->blocked_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public function userAdmin(User $user, Application $application): array
    {
        $state = $this->access->state($user, $application);
        $assignment = $this->access->assignment($user, $application);

        return [
            'application' => [
                'id' => $application->id,
                'key' => $application->key,
                'name' => $application->name,
                'status' => $application->status->value,
                'availability' => $application->availability->value,
                'is_mandatory' => $application->is_mandatory,
            ],
            'available' => $state['available'],
            'activated' => $state['activated'],
            'granted_at' => $assignment?->granted_at?->toISOString(),
            'activated_at' => $assignment?->activated_at?->toISOString(),
            'blocked_at' => $assignment?->blocked_at?->toISOString(),
        ];
    }

    /** @return array<string, \Closure> */
    public static function counts(): array
    {
        return [
            'userApplications as users_granted_count' => fn (Builder $query) => $query->whereNotNull('granted_at'),
            'userApplications as users_activated_count' => fn (Builder $query) => $query->whereNotNull('activated_at'),
        ];
    }
}
