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

    /** Devuelve true si ha enviado el recordatorio de la última hora programada. */
    public function execute(string $userId, ?CarbonImmutable $at = null): bool
    {
        $settings = UserSettings::query()->find($userId);
        if ($settings === null || ! $settings->internal_reminders_enabled || $settings->reminder_time === null) {
            return false;
        }
        $now = ($at ?? CarbonImmutable::now())->setTimezone(UserPreference::forUser($userId)->timezone);
        [$hour, $minute] = array_map('intval', explode(':', substr((string) $settings->reminder_time, 0, 5)));
        $due = $now->setTime($hour, $minute);
        if ($now->lt($due)) {
            $due = $now->subDay()->setTime($hour, $minute);
        }
        $days = $settings->reminder_days;
        // Sin días elegidos (null) se avisa a diario; una lista vacía no avisa nunca. 0 es domingo.
        if ($days !== null && ! in_array($due->dayOfWeek, $days, true)) {
            return false;
        }
        $elapsed = $due->diffInMinutes($now);
        if ($elapsed < 0 || $elapsed >= self::WINDOW_MINUTES) {
            return false;
        }
        $date = $due->toDateString();
        if (DB::table('zenith_workouts')->where('user_id', $userId)->where('status', 'completed')->where('local_date', $date)->exists()) {
            return false;
        }
        $isToday = $now->isSameDay($due);

        return DB::transaction(function () use ($userId, $date, $isToday): bool {
            // Reclamo atómico del día: dos procesos simultáneos no envían dos avisos.
            $claimed = UserSettings::query()->whereKey($userId)
                ->where(fn ($query) => $query->whereNull('last_reminder_on')->orWhere('last_reminder_on', '<>', $date))
                ->update(['last_reminder_on' => $date]);
            if ($claimed === 0) {
                return false;
            }
            try {
                $this->notifications->execute(
                    $userId, 'zenith.training_reminder', $isToday ? 'Hoy toca entrenar' : 'Ayer tocaba entrenar',
                    $isToday ? 'Todavía no has registrado ningún entrenamiento hoy.' : 'Ayer no registraste ningún entrenamiento.',
                    context: ['date' => $date],
                );
            } catch (NotificationRecipientNotFound) {
                return false;
            }

            return true;
        });
    }
}
