<?php

namespace Zenith\Planning\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Planning\Models\TrainingSchedule;

/** Resuelve el plan activo efectivo a una fecha local, promoviendo un plan pendiente ya vencido. */
class EffectivePlan
{
    public function __construct(private PlannedDaysForWeek $plannedDays) {}

    /** Comprueba si hay un plan pendiente vencido a $date y lo promueve bajo el bloqueo de la cuenta. */
    public function promoteDue(string $userId, string $date): void
    {
        if (! TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'pending')->where('effective_from', '<=', $date)->exists()) {
            return;
        }
        $this->execute($userId, $date);
    }

    /** Abre transacción con bloqueo de la cuenta, promueve el pendiente vencido a $date y devuelve el plan activo. */
    public function execute(string $userId, string $date): ?TrainingSchedule
    {
        return DB::transaction(function () use ($userId, $date): ?TrainingSchedule {
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            return $this->resolveLocked($userId, $date);
        });
    }

    /**
     * Resuelve el plan efectivo a $date asumiendo que el llamante ya mantiene el bloqueo de la cuenta.
     * Si el plan pendiente ya venció, lo promueve a activo y fija la instantánea semanal con el plan entrante.
     */
    public function resolveLocked(string $userId, string $date): ?TrainingSchedule
    {
        $pending = TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'pending')->with('days.routine')->first();
        if ($pending !== null && $pending->effective_from !== null && $pending->effective_from->toDateString() <= $date) {
            return $this->promote($userId, $pending, $date);
        }

        return TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'active')->with('days.routine')->first();
    }

    private function promote(string $userId, TrainingSchedule $pending, string $asOf): TrainingSchedule
    {
        $active = TrainingSchedule::query()->where('user_id', $userId)->where('kind', 'active')->first() ?? new TrainingSchedule;
        $active->user_id = $userId;
        $active->kind = 'active';
        $active->weeks_count = $pending->weeks_count;
        $deload = $pending->deloadWeeks();
        sort($deload);
        $active->deload_weeks = $deload;
        $active->start_date = $pending->start_date;
        $active->manual_active_week = $pending->manual_active_week;
        $active->effective_from = null;
        $active->save();
        $active->days()->delete();
        // Las rutinas borradas mientras esperaba quedan como descanso.
        $rows = [];
        foreach ($pending->validAssignments() as $assignment) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'schedule_id' => $active->id,
                'week_index' => $assignment['week_index'],
                'day_of_week' => $assignment['day_of_week'],
                'routine_id' => $assignment['routine']->id,
            ];
        }
        if ($rows !== []) {
            DB::table('zenith_training_schedule_days')->insert($rows);
        }
        $pending->forceDelete();
        $active->load('days.routine');

        // La promoción fija el objetivo de la semana con el plan entrante, no con el sustituido.
        $now = CarbonImmutable::now(UserPreference::forUser($userId)->timezone);
        $weekStart = CarbonImmutable::parse($asOf, $now->timezone)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
        if ($weekStart->lte($now)) {
            WeeklyTarget::query()->firstOrCreate(
                ['user_id' => $userId, 'week_start' => $weekStart->toDateString()],
                ['goal' => $this->plannedDays->forSchedule($active, $weekStart->toDateString())],
            );
        }

        return $active;
    }
}
