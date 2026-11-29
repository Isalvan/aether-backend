<?php

namespace Zenith\Push\Actions;

use Carbon\CarbonImmutable;
use Platform\Accounts\Models\UserPreference;
use Zenith\Push\Models\PushSubscription;
use Zenith\Settings\Models\UserSettings;

/**
 * Recordatorio push diario, con las reglas del Worker original: a la hora elegida en la zona de la cuenta,
 * en los días elegidos (sin días, todos), dentro de los 10 minutos siguientes y una sola vez al día.
 */
class SendPushReminder
{
    public const WINDOW_MINUTES = 10;

    public const PAYLOAD = ['title' => 'Hora de entrenar', 'body' => 'Tu sesión programada empieza ahora.', 'url' => '/', 'tag' => 'zenith-reminder'];

    public function __construct(private SendToDevices $send) {}

    /** @return array{sent: int, failed: int, removed: int}|null null si no tocaba */
    public function execute(string $userId, ?CarbonImmutable $at = null): ?array
    {
        $settings = UserSettings::query()->find($userId);
        if ($settings === null || ! $settings->internal_reminders_enabled || $settings->reminder_time === null
            || ! PushSubscription::query()->where('user_id', $userId)->exists()) {
            return null;
        }
        $now = ($at ?? CarbonImmutable::now())->setTimezone(UserPreference::forUser($userId)->timezone);
        $days = $settings->reminder_days ?? [0, 1, 2, 3, 4, 5, 6];
        if (! in_array($now->dayOfWeek, $days, true)) {
            return null;
        }
        [$hour, $minute] = array_map('intval', explode(':', substr((string) $settings->reminder_time, 0, 5)));
        $elapsed = $now->hour * 60 + $now->minute - ($hour * 60 + $minute);
        if ($elapsed < 0 || $elapsed >= self::WINDOW_MINUTES) {
            return null;
        }
        $today = $now->toDateString();
        // Reclamo atómico del día: dos procesos simultáneos no envían dos avisos.
        $claimed = UserSettings::query()->whereKey($userId)
            ->where(fn ($query) => $query->whereNull('last_push_reminder_on')->orWhere('last_push_reminder_on', '<>', $today))
            ->update(['last_push_reminder_on' => $today]);
        if ($claimed === 0) {
            return null;
        }

        return $this->send->execute($userId, self::PAYLOAD);
    }
}
