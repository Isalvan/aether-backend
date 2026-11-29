<?php

namespace Zenith\Workouts\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $routine_id
 * @property string|null $routine_name
 * @property string|null $client_id
 * @property string $session_type
 * @property string $status
 * @property string $name
 * @property string|null $notes
 * @property string $effort_scale
 * @property int $version
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon $local_date
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, WorkoutExercise> $exercises
 * @property-read CardioDetail|null $cardio
 */
class Workout extends Model
{
    use HasUuidV7;

    public const RELATIONS = ['exercises.allSets', 'cardio'];

    protected $table = 'zenith_workouts';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['name', 'notes'];

    protected $attributes = ['session_type' => 'strength', 'status' => 'in_progress', 'version' => 1];

    protected function casts(): array
    {
        return ['version' => 'integer', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime', 'local_date' => 'date'];
    }

    /** @return HasMany<WorkoutExercise, $this> */
    public function exercises(): HasMany
    {
        return $this->hasMany(WorkoutExercise::class)->orderBy('position');
    }

    /** @return HasOne<CardioDetail, $this> */
    public function cardio(): HasOne
    {
        return $this->hasOne(CardioDetail::class);
    }

    public function duration(): ?int
    {
        return $this->completed_at === null ? null : (int) $this->started_at->diffInSeconds($this->completed_at);
    }

    /** @param array<string, mixed>|null $aggregates
     * @return array<string, mixed>
     */
    public function payload(?array $aggregates = null): array
    {
        $result = [
            'id' => $this->id, 'session_type' => $this->session_type, 'name' => $this->name,
            'local_date' => $this->local_date->toDateString(), 'started_at' => $this->started_at->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(), 'duration_seconds' => $this->duration(),
            'cardio' => $this->cardio?->payload(),
            'routine_id' => $this->routine_id, 'routine_name' => $this->routine_name, 'client_id' => $this->client_id,
            'version' => $this->version, 'updated_at' => $this->updated_at->toISOString(),
        ];
        if ($aggregates !== null) {
            return $result + $aggregates;
        }

        return $result + [
            'status' => $this->status, 'notes' => $this->notes, 'effort_scale' => $this->effort_scale,
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'total_volume_kg' => round($this->exercises->sum(fn (WorkoutExercise $exercise) => $exercise->volume()), 2),
            'completed_sets_count' => $this->exercises->sum(fn (WorkoutExercise $exercise) => $exercise->completedCount()),
            'exercises' => $this->exercises->map(fn (WorkoutExercise $exercise) => $exercise->payload())->all(),
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
