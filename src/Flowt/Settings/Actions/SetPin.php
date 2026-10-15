<?php

namespace Flowt\Settings\Actions;

use Flowt\Settings\Exceptions\PinRejected;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class SetPin extends PinAction
{
    public function execute(User $user, string $pin, ?string $currentPin, ?string $ip): void
    {
        $rejection = DB::transaction(function () use ($user, $pin, $currentPin, $ip): ?int {
            $settings = $this->locked($user);
            if ($settings->privacy_pin_hash !== null) {
                try {
                    $this->verify($settings, (string) $currentPin, $user, app(RecordAuditEntry::class), $ip);
                } catch (PinRejected $e) {
                    return $e->status;
                }
            }
            $settings->privacy_pin_hash = Hash::make($pin);
            $settings->save();
            app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);
            app(RecordAuditEntry::class)->execute('flowt.settings.pin_set', $user, $settings, [], 'success', $ip);

            return null;
        });
        if ($rejection !== null) {
            throw new PinRejected($rejection);
        }
    }
}
