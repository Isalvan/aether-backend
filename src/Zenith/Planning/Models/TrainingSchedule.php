<?php

namespace Zenith\Planning\Models;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;
use Zenith\Planning\Actions\ActiveScheduleWeek;
use Zenith\Routines\Models\Routine;

/**
 * @property string $id
 * @property string $user_id
 * @property string $kind
 * @property string|null $name
 * @property int $weeks_count
 * @property Carbon|null $start_date
 * @property int|null $manual_active_week
 * @property list<int> $deload_weeks
 * @property Carbon|null $effective_from
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, TrainingScheduleDay> $days
 */
class TrainingSchedule extends Model
{
    use HasUuidV7, SoftDeletes;

    protected $table = 'zenith_training_schedules';

    protected $fillable = ['name', 'weeks_count', 'start_date', 'manual_active_week'];

    protected $attributes = ['deload_weeks' => '[]'];

    protected function casts(): array
    {
        return ['weeks_count' => 'integer', 'start_date' => 'date', 'manual_active_week' => 'integer', 'deload_weeks' => 'array', 'effective_from' => 'date'];
    }

    /** @return HasMany<TrainingScheduleDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(TrainingScheduleDay::class, 'schedule_id');
    }

    /**
     * Limita la carga de días a las asignaciones cuya rutina sigue viva y pertenece a la misma cuenta.
     *
     * @return array<string, Closure>
     */
    public static function validDaysRelation(string $userId): array
    {
        return ['days' => static function ($query) use ($userId): void {
            $query->whereHas('routine', static fn ($routine) => $routine->where('user_id', $userId));
        }];
    }

    /**
     * Asignaciones válidas del plan: dentro del ciclo y con una rutina viva de la misma cuenta.
     *
     * @return list<array{week_index: int, day_of_week: int, routine: Routine}>
     */
    public function validAssignments(): array
    {
        $assignments = [];
        foreach ($this->days as $day) {
            if ($day->week_index < $this->weeks_count && $day->routine !== null && $day->routine->user_id === $this->user_id) {
                $assignments[] = ['week_index' => $day->week_index, 'day_of_week' => $day->day_of_week, 'routine' => $day->routine];
            }
        }

        return $assignments;
    }

    /** @return list<array<int, string|null>> */
    public function routineWeeks(): array
    {
        $weeks = array_fill(0, $this->weeks_count, array_fill(0, 7, null));
        foreach ($this->validAssignments() as $assignment) {
            $weeks[$assignment['week_index']][$assignment['day_of_week']] = $assignment['routine']->id;
        }

        return $weeks;
    }

    /** @return list<int> */
    public function deloadWeeks(): array
    {
        return array_values(array_filter($this->deload_weeks ?? [], fn (int $week): bool => $week < $this->weeks_count));
    }

    /** Copia del plan para el historial de versiones (mismas claves que el cuerpo de PUT /plan).
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $pending = $this->kind === 'pending' ? ['effective_from' => $this->effective_from?->toDateString()] : [];

        return $pending + ['weeks_count' => $this->weeks_count, 'start_date' => $this->start_date?->toDateString(), 'manual_active_week' => $this->manual_active_week,
            'weeks' => $this->routineWeeks(), 'deload_weeks' => $this->deloadWeeks()];
    }

    /** @return array<string, mixed> */
    public function payload(string $date, bool $summary = false): array
    {
        $weeks = array_fill(0, $this->weeks_count, array_fill(0, 7, null));
        $assigned = 0;
        foreach ($this->validAssignments() as $assignment) {
            $weeks[$assignment['week_index']][$assignment['day_of_week']] = ['id' => $assignment['routine']->id, 'name' => $assignment['routine']->name];
            $assigned++;
        }
        if ($this->kind === 'template') {
            $result = ['id' => $this->id, 'name' => $this->name, 'weeks_count' => $this->weeks_count,
                'assigned_days_count' => $assigned, 'deload_weeks' => $this->deloadWeeks(), 'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString()];

            return $summary ? $result : $result + ['weeks' => array_map(static fn (array $week) => (object) $week, $weeks)];
        }

        $pending = $this->kind === 'pending' ? ['effective_from' => $this->effective_from?->toDateString()] : [];

        return $pending + ['weeks_count' => $this->weeks_count, 'start_date' => $this->start_date?->toDateString(),
            'manual_active_week' => $this->manual_active_week, 'weeks' => array_map(static fn (array $week) => (object) $week, $weeks),
            'deload_weeks' => $this->deloadWeeks(),
            'active_week_index' => ActiveScheduleWeek::calculate($this->start_date?->toDateString() ?? $date, $date, $this->weeks_count, $this->manual_active_week),
            'updated_at' => $this->updated_at->toISOString()];
    }
}
