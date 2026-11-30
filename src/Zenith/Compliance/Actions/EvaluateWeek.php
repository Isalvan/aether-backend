<?php

namespace Zenith\Compliance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Models\User;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Exceptions\NotificationRecipientNotFound;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Planning\Actions\PlannedDaysForWeek;
use Zenith\Streak\Actions\StreakCalculator;

class EvaluateWeek
{
    public function __construct(private PlannedDaysForWeek $plannedDays, private SnapshotWeeklyTarget $targets, private StreakCalculator $calculator, private RecordOutboxMessage $outbox, private SendNotification $notifications) {}

    public function execute(string $userId, string $date): WeeklyCompliance
    {
        return DB::transaction(function () use ($userId, $date): WeeklyCompliance {
            // Mismo bloqueo que plan, entrenamientos y justificantes; también protege la primera inserción.
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $target = $this->targets->execute($userId, $date);
            $now = CarbonImmutable::now(UserPreference::forUser($userId)->timezone);
            $start = CarbonImmutable::parse($target->week_start->toDateString(), $now->timezone);
            $end = $start->addDays(6)->toDateString();
            $trained = array_fill_keys(DB::table('zenith_workouts')->where('user_id', $userId)->where('status', 'completed')->where('session_type', 'strength')
                ->whereBetween('local_date', [$start->toDateString(), $end])->distinct()->pluck('local_date')->all(), true);
            $protected = array_diff_key(array_fill_keys(DB::table('zenith_streak_protections')->where('user_id', $userId)
                ->whereBetween('protected_date', [$start->toDateString(), $end])->pluck('protected_date')->all(), true), $trained);
            $week = $this->calculator->week($start, $trained, $protected, $target->goal, $now->toDateString());
            $remaining = 0;
            for ($index = 0; $index < 7; $index++) {
                $day = $start->addDays($index);
                $key = $day->toDateString();
                // Días de calendario locales, no bloques de 24 horas: respeta los cambios de hora.
                if (! isset($trained[$key]) && ! isset($protected[$key]) && $now->lt($day->addDay()->setTime(23, 59, 59))) {
                    $remaining++;
                }
            }
            // Solo se declara la parte inevitable; al vencer el domingo no queda ningún día disponible.
            $shortfall = max(0, $week['effective_target'] - $week['training_days'] - $remaining);
            $status = $week['bridge'] ? 'protected' : ($week['completed'] ? 'met' : ($shortfall > 0 ? 'shortfall' : 'in_progress'));
            $state = WeeklyCompliance::query()->where('user_id', $userId)->where('week_start', $start->toDateString())->first() ?? new WeeklyCompliance;
            $previous = $state->exists ? $state->shortfall : 0;
            $state->fill(['user_id' => $userId, 'week_start' => $start->toDateString(), 'goal' => $target->goal,
                'protected_days' => $week['protected_days'], 'effective_target' => $week['effective_target'], 'training_days' => $week['training_days'],
                'shortfall' => $shortfall, 'status' => $status, 'evaluated_at' => $now->utc()]);
            // Aviso previo: queda tiempo, pero cada día disponible ya hace falta para cumplir.
            $atRisk = $status === 'in_progress' && $remaining > 0 && $remaining === $week['effective_target'] - $week['training_days'];
            $notify = $atRisk && $state->at_risk_notified_at === null;
            if ($notify) {
                $state->at_risk_notified_at = now()->utc();
            }
            $state->save();
            if ($notify) {
                $this->warn($userId, $week['effective_target'] - $week['training_days'], $start->toDateString());
            }
            if ($shortfall !== $previous) {
                $this->outbox->execute(
                    eventName: $shortfall > $previous ? 'zenith.compliance.shortfall_declared' : 'zenith.compliance.shortfall_resolved',
                    eventVersion: 1,
                    producer: 'zenith',
                    aggregateType: 'zenith.weekly_compliance',
                    aggregateId: $state->id,
                    payload: ['user_id' => $userId, 'week_start' => $start->toDateString(), 'shortfall' => $shortfall, 'previous_shortfall' => $previous,
                        'goal' => $target->goal, 'effective_target' => $state->effective_target, 'training_days' => $state->training_days,
                        'missed_dates' => $this->missedDates($userId, $start, $now, $trained, $protected, $shortfall)],
                    userId: $userId,
                );
            }

            return $state;
        });
    }

    /**
     * Los días del plan que se multan, como el worker antiguo de ZenithFit en modo semanal flexible: los
     * entrenamientos libres cubren primero los días programados más antiguos, así que quedan sin cubrir los
     * últimos días programados ya vencidos. Sirve para el concepto de cada multa, uno por unidad de déficit.
     *
     * @param  array<string, true>  $trained
     * @param  array<string, true>  $protected
     * @return list<string>
     */
    private function missedDates(string $userId, CarbonImmutable $start, CarbonImmutable $now, array $trained, array $protected, int $shortfall): array
    {
        if ($shortfall < 1) {
            return [];
        }
        $missed = array_values(array_filter($this->plannedDays->dates($userId, $start->toDateString()), fn (string $date): bool => ! isset($trained[$date]) && ! isset($protected[$date])
            && $now->gte(CarbonImmutable::parse($date, $now->timezone)->addDay()->setTime(23, 59, 59))));

        return array_slice($missed, -$shortfall);
    }

    private function warn(string $userId, int $needed, string $weekStart): void
    {
        $days = $needed === 1 ? 'el único día que queda' : 'cada uno de los '.$needed.' días que quedan';
        try {
            $this->notifications->execute(
                $userId, 'zenith.compliance.at_risk', 'Tu objetivo semanal está en el límite',
                'Para cumplir el objetivo de esta semana tienes que entrenar '.$days.'. Si fallas uno, la semana quedará incumplida.',
                context: ['week_start' => $weekStart, 'needed' => $needed],
            );
        } catch (NotificationRecipientNotFound) {
            // Una cuenta eliminada no recibe avisos; la evaluación sigue siendo válida.
        }
    }
}
