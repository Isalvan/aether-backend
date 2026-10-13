<?php

namespace Platform\Accounts\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;

class UpdatePreferences
{
    /** @param array{locale?: string, timezone?: string, theme?: string} $changes */
    public function execute(User $user, array $changes): UserPreference
    {
        return DB::transaction(function () use ($user, $changes): UserPreference {
            $defaults = [
                'locale' => UserPreference::DEFAULT_LOCALE,
                'timezone' => UserPreference::DEFAULT_TIMEZONE,
                'theme' => UserPreference::DEFAULT_THEME,
            ];
            UserPreference::query()->insertOrIgnore(['user_id' => $user->getKey(), ...$defaults, 'updated_at' => now()]);
            $preference = UserPreference::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $preference->fill($changes);
            $preference->updated_at = now();
            $preference->save();

            return $preference;
        });
    }
}
