<?php

namespace Zenith\Planning\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Zenith\Compliance\Actions\SnapshotWeeklyTarget;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Routines\Models\Routine;
use Zenith\Shared\Exceptions\ZenithException;

class WriteScheduleDocument
{
    public function __construct(private SnapshotWeeklyTarget $targets) {}

    /** Ejecutar dentro de una transacción tras bloquear la cuenta propietaria.
     * @param  array<string, mixed>  $data
     */
    public function execute(TrainingSchedule $schedule, array $data): TrainingSchedule
    {
        $ids = [];
        foreach ($data['weeks'] as $week) {
            foreach ($week as $id) {
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }
        $owned = Routine::query()->where('user_id', $schedule->user_id)->whereIn('id', array_unique($ids))->pluck('id')->all();
        $rows = [];
        foreach ($data['weeks'] as $weekIndex => $week) {
            foreach ($week as $day => $id) {
                if ($id === null) {
                    continue;
                }
                if (! in_array($id, $owned, true)) {
                    throw ZenithException::invalid("weeks.{$weekIndex}.{$day}", 'La rutina no existe.');
                }
                $rows[] = ['id' => (string) Str::uuid7(), 'week_index' => $weekIndex, 'day_of_week' => $day, 'routine_id' => $id];
            }
        }
        // Punto común de guardado, aplicación de plantillas e importación del plan activo.
        // La semana en curso conserva el plan vigente antes de la primera escritura.
        if ($schedule->kind === 'active') {
            $this->targets->execute($schedule->user_id);
        }
        $schedule->weeks_count = $data['weeks_count'];
        // Sin deload_weeks se conservan las semanas de descarga que sigan dentro del ciclo.
        $deload = array_values(array_unique(array_filter(array_map('intval', $data['deload_weeks'] ?? $schedule->deload_weeks ?? []), static fn (int $week): bool => $week >= 0 && $week < $data['weeks_count'])));
        sort($deload);
        $schedule->deload_weeks = $deload;
        if ($schedule->kind === 'template') {
            $schedule->name = $data['name'];
            $schedule->manual_active_week = null;
        } else {
            $schedule->start_date = $data['start_date'] ?? $schedule->start_date;
            $schedule->manual_active_week = $data['manual_active_week'] ?? null;
            $schedule->effective_from = $schedule->kind === 'pending' ? $data['effective_from'] : null;
        }
        $schedule->save();
        $schedule->days()->delete();
        if ($rows !== []) {
            DB::table('zenith_training_schedule_days')->insert(array_map(fn (array $row) => $row + ['schedule_id' => $schedule->id], $rows));
        }

        return $schedule->load('days.routine');
    }
}
