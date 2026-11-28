<?php

namespace Zenith\Reminders\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Exceptions\NotificationRecipientNotFound;
use Zenith\Settings\Models\UserSettings;

class SendTrainingReminder
{
    /** Margen tras la hora elegida: si el proceso estuvo parado, no se avisa a deshora. */
    public const WINDOW_MINUTES = 120;

    public function __construct(private SendNotification $notifications) {}

    /** Devuelve true si ha enviado el recordatorio de hoy. */
    public function execute(string $userId, ?CarbonImmutable $at = null): bool
    {
        $settings = UserSettings::query()->find($userId);
        if ($settings === null || ! $settings->internal_reminders_enabled || $settings->reminder_time === null) {
            return false;
        }
        $now = ($at ?? CarbonImmutable::now())->setTimezone(UserPreference::forUser($userId)->timezone);
        $days = $settings->reminder_days;
        // Sin días elegidos (null) se avisa a diario; una lista vacía no avisa nunca. 0 es domingo.
        if ($days !== null && ! in_array($now->dayOfWeek, $days, true)) {
            return false;
        }
        [$hour, $minute] = array_map('intval', explode(':', substr((string) $settings->reminder_time, 0, 5)));
        $due = $now->setTime($hour, $minute);
        if ($now->lt($due) || $now->gte($due->addMinutes(self::WINDOW_MINUTES))) {
            return false;
        }
        $today = $now->toDateString();
        if (DB::table('zenith_workouts')->where('user_id', $userId)->where('status', 'completed')->where('local_date', $today)->exists()) {
            return false;
        }

        return DB::transaction(function () use ($userId, $today): bool {
            // Reclamo atómico del día: dos procesos simultáneos no envían dos avisos.
            $claimed = UserSettings::query()->whereKey($userId)
                ->where(fn ($query) => $query->whereNull('last_reminder_on')->orWhere('last_reminder_on', '<>', $today))
                ->update(['last_reminder_on' => $today]);
            if ($claimed === 0) {
                return false;
            }
            try {
                $this->notifications->execute(
                    $userId, 'zenith.training_reminder', 'Hoy toca entrenar',
                    'Todavía no has registrado ningún entrenamiento hoy.',
                    context: ['date' => $today],
                );
            } catch (NotificationRecipientNotFound) {
                return false;
            }

            return true;
        });
    }
}
