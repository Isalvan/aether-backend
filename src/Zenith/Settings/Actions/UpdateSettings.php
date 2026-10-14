<?php

namespace Zenith\Settings\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Settings\Models\UserSettings;

class UpdateSettings
{
    public function __construct(private SnapshotWeeklyTarget $targets) {}

    /** @param array<string, mixed> $changes */
    public function execute(User $user, array $changes): UserSettings
    {
        return DB::transaction(function () use ($user, $changes): UserSettings {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $settings = UserSettings::query()->whereKey($user->id)->first() ?? new UserSettings;
            // Punto común del controlador y el importador: conservar el objetivo anterior de esta semana.
            if (array_key_exists('weekly_workout_goal', $changes) && (int) $changes['weekly_workout_goal'] !== (int) $settings->getAttribute('weekly_workout_goal')) {
                $this->targets->execute($user->id);
            }
            $settings->user_id = $user->id;
            $settings->fill($changes);
            $settings->save();

            return $settings;
        });
    }
}
