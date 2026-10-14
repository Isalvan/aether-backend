<?php

namespace Flowt\Settings\Actions;

use Flowt\Settings\Exceptions\PinRejected;
use Flowt\Settings\Models\FlowtSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class VerifyPin extends PinAction
{
    public function execute(User $user, string $pin, ?string $ip): bool
    {
        $outcome = DB::transaction(function () use ($user, $pin, $ip): ?int {
            $settings = $this->locked($user);
            if ($settings->privacy_pin_hash === null) {
                return 409;
            }
            if ($settings->pin_locked_until !== null && $settings->pin_locked_until->isFuture()) {
                return 423;
            }
            if (! Hash::check($pin, $settings->privacy_pin_hash)) {
                $settings->failed_pin_attempts++;
                if ($settings->failed_pin_attempts >= FlowtSettings::MAX_PIN_ATTEMPTS) {
                    $settings->failed_pin_attempts = 0;
                    $settings->pin_locked_until = now()->addMinutes(FlowtSettings::PIN_LOCK_MINUTES);
                    app(RecordAuditEntry::class)->execute('flowt.settings.pin_locked', $user, $settings, [], 'success', $ip);
                    $settings->save();
                    app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);

                    return 423;
                }
                $settings->save();
                app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);

                return 422;
            }
            $settings->failed_pin_attempts = 0;
            $settings->pin_locked_until = null;
            $settings->save();
            app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);

            return null;
        });
        if ($outcome !== null) {
            throw new PinRejected($outcome);
        }

        return true;
    }
}
