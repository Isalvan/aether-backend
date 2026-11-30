<?php

namespace Flowt\Settings\Actions;

use Flowt\Settings\Exceptions\PinRejected;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class RemovePin extends PinAction
{
    /**
     * Quita el PIN. Con $pin null no se comprueba: solo se llama así cuando el
     * usuario acaba de volver a entrar con Google (ver GoogleAuthController).
     */
    public function execute(User $user, ?string $pin, ?string $ip): void
    {
        $rejection = DB::transaction(function () use ($user, $pin, $ip): ?int {
            $settings = $this->locked($user);
            if ($pin !== null) {
                try {
                    $this->verify($settings, $pin, $user, app(RecordAuditEntry::class), $ip);
                } catch (PinRejected $e) {
                    return $e->status;
                }
            }
            $settings->privacy_pin_hash = null;
            $settings->pin_locked_until = null;
            $settings->failed_pin_attempts = 0;
            $settings->save();
            app(NotifyChange::class)->execute($settings->user_id, 'flowt', 'settings', 'updated', [$settings->user_id]);
            app(RecordAuditEntry::class)->execute('flowt.settings.pin_removed', $user, $settings, ['method' => $pin === null ? 'google_reauth' : 'pin'], 'success', $ip);

            return null;
        });
        if ($rejection !== null) {
            throw new PinRejected($rejection);
        }
    }
}
