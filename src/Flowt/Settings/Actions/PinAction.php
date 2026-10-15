<?php

namespace Flowt\Settings\Actions;

use Flowt\Settings\Exceptions\PinRejected;
use Flowt\Settings\Models\FlowtSettings;
use Illuminate\Support\Facades\Hash;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

abstract class PinAction
{
    protected function locked(User $user): FlowtSettings
    {
        $inserted = FlowtSettings::query()->insertOrIgnore(['user_id' => $user->getKey(), 'base_currency' => config('flowt.currencies')[0], 'period_start' => '1', 'small_purchase_threshold_minor' => 1000, 'failed_pin_attempts' => 0, 'updated_at' => now()]);
        if ($inserted > 0) {
            app(NotifyChange::class)->execute($user->id, 'flowt', 'settings', 'updated', [$user->id]);
        }

        return FlowtSettings::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
    }

    protected function checkLocked(FlowtSettings $settings): void
    {
        if ($settings->pin_locked_until !== null && $settings->pin_locked_until->isFuture()) {
            throw new PinRejected(423);
        }
    }

    protected function verify(FlowtSettings $settings, string $pin, User $user, RecordAuditEntry $audit, ?string $ip): void
    {
        if ($settings->privacy_pin_hash === null) {
            throw new PinRejected(409);
        }
        $this->checkLocked($settings);
        if (! Hash::check($pin, $settings->privacy_pin_hash)) {
            $settings->failed_pin_attempts++;
            if ($settings->failed_pin_attempts >= FlowtSettings::MAX_PIN_ATTEMPTS) {
                $settings->failed_pin_attempts = 0;
                $settings->pin_locked_until = now()->addMinutes(FlowtSettings::PIN_LOCK_MINUTES);
                $settings->save();
                app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);
                $audit->execute('flowt.settings.pin_locked', $user, $settings, [], 'success', $ip);
                throw new PinRejected(423);
            }
            $settings->save();
            app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);
            throw new PinRejected(422);
        }
        $settings->failed_pin_attempts = 0;
        $settings->pin_locked_until = null;
    }
}
