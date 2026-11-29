<?php

namespace Zenith\Achievements\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Settings\Models\UserSettings;

/**
 * Nivel ya celebrado de cada logro, para no celebrarlo dos veces en ningún dispositivo.
 * La aplicación calcula los logros y guarda aquí el mapa entero; null significa que aún no lo ha inicializado.
 */
class SeenAchievements
{
    public const MAX_ENTRIES = 500;

    /** @return array<string, int>|null */
    public function get(string $userId): ?array
    {
        return UserSettings::query()->whereKey($userId)->first()?->achievements_seen;
    }

    /**
     * @param  array<string, int>  $seen
     * @return array<string, int>
     */
    public function put(User $user, array $seen): array
    {
        ksort($seen, SORT_STRING);

        return DB::transaction(function () use ($user, $seen): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $settings = UserSettings::query()->whereKey($user->id)->first() ?? new UserSettings;
            $settings->user_id = $user->id;
            $settings->achievements_seen = $seen;
            $settings->save();

            return $seen;
        });
    }
}
