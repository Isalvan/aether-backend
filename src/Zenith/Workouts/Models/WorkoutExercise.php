<?php

namespace Zenith\Workouts\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $workout_id
 * @property string $user_id
 * @property string|null $exercise_id
 * @property string|null $routine_slot_id
 * @property int $position
 * @property string $exercise_name_snapshot
 * @property string $muscle_code_snapshot
 * @property string $equipment_code_snapshot
 * @property string|null $notes
 * @property-read Collection<int, WorkoutSet> $allSets
 */
class WorkoutExercise extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_workout_exercises';

    protected $fillable = ['notes'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return HasMany<WorkoutSet, $this> */
    public function allSets(): HasMany
    {
        return $this->hasMany(WorkoutSet::class)->orderBy('position')->orderBy('id');
    }

    /** @return Collection<int, WorkoutSet> */
    public function mainSets(): Collection
    {
        return $this->allSets->whereNull('parent_set_id')->values();
    }

    public function volume(): float
    {
        return round($this->allSets->sum(fn (WorkoutSet $set) => $set->volume()), 2);
    }

    public function completedCount(): int
    {
        return $this->mainSets()->filter(fn (WorkoutSet $set) => $set->reps > 0)->count();
    }

    /** @return list<array<string, mixed>> */
    public function setsPayload(): array
    {
        $drops = $this->allSets->whereNotNull('parent_set_id')->groupBy('parent_set_id');

        return array_values($this->mainSets()->map(fn (WorkoutSet $set) => $set->payload(array_values($drops->get($set->id, collect())->map(fn (WorkoutSet $drop) => $drop->dropPayload())->all())))->all());
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'id' => $this->id, 'position' => $this->position, 'exercise_id' => $this->exercise_id,
            'routine_slot_id' => $this->routine_slot_id, 'name' => $this->exercise_name_snapshot,
            'muscle_code' => $this->muscle_code_snapshot, 'equipment_code' => $this->equipment_code_snapshot,
            'notes' => $this->notes, 'sets' => $this->setsPayload(),
        ];
    }
}
