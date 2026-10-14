<?php

namespace Zenith\Settings\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Settings\Models\UserSettings;

class UpdateSettings
{
    /** @param array<string, mixed> $changes */
    public function execute(User $user, array $changes): UserSettings
    {
        return DB::transaction(function () use ($user, $changes): UserSettings {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $settings = UserSettings::query()->whereKey($user->id)->first() ?? new UserSettings;
            $settings->user_id = $user->id;
            $settings->fill($changes);
            $settings->save();

            return $settings;
        });
    }
}
