<?php

namespace Zenith\Compliance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Identity\Models\User;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Streak\Actions\StreakCalculator;

class EvaluateWeek
{
    public function __construct(private SnapshotWeeklyTarget $targets, private StreakCalculator $calculator, private RecordOutboxMessage $outbox) {}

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
            $state->save();
            if ($shortfall !== $previous) {
                $this->outbox->execute(
                    eventName: $shortfall > $previous ? 'zenith.compliance.shortfall_declared' : 'zenith.compliance.shortfall_resolved',
                    eventVersion: 1,
                    producer: 'zenith',
                    aggregateType: 'zenith.weekly_compliance',
                    aggregateId: $state->id,
                    payload: ['user_id' => $userId, 'week_start' => $start->toDateString(), 'shortfall' => $shortfall, 'previous_shortfall' => $previous,
                        'goal' => $target->goal, 'effective_target' => $state->effective_target, 'training_days' => $state->training_days],
                    userId: $userId,
                );
            }

            return $state;
        });
    }
}
