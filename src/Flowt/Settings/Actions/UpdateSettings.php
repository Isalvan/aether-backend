<?php

namespace Flowt\Settings\Actions;

use Flowt\Settings\Models\FlowtSettings;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;

class UpdateSettings
{
    public function execute(User $user, array $changes): FlowtSettings
    {
        return DB::transaction(function () use ($user, $changes): FlowtSettings {
            FlowtSettings::query()->insertOrIgnore(['user_id' => $user->getKey(), 'base_currency' => config('flowt.currencies')[0], 'period_start' => '1', 'small_purchase_threshold_minor' => 1000, 'failed_pin_attempts' => 0, 'updated_at' => now()]);
            $settings = FlowtSettings::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $settings->fill($changes);
            $settings->updated_at = now();
            $settings->save();

            return $settings;
        });
    }
}
