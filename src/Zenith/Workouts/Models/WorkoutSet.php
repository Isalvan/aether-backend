<?php

namespace Zenith\Workouts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $workout_exercise_id
 * @property string|null $parent_set_id
 * @property string|null $routine_set_id
 * @property int $position
 * @property string $set_type
 * @property string $set_kind
 * @property float|null $weight_kg
 * @property int|null $reps
 * @property float|null $rpe
 * @property float|null $target_rpe
 * @property Carbon|null $completed_at
 */
class WorkoutSet extends Model
{
    use HasUuidV7;

    public const VALUES = ['weight_kg', 'reps', 'rpe', 'target_rpe'];

    protected $table = 'zenith_workout_sets';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['set_type', 'set_kind', ...self::VALUES];

    protected $attributes = ['set_type' => 'R', 'set_kind' => 'normal'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'weight_kg' => 'float', 'reps' => 'integer', 'rpe' => 'float', 'target_rpe' => 'float', 'completed_at' => 'datetime'];
    }

    public function volume(): float
    {
        return $this->weight_kg > 0 && $this->reps > 0 ? round($this->weight_kg * $this->reps, 2) : 0.0;
    }

    /** @return array<string, mixed> */
    public function dropPayload(): array
    {
        return ['id' => $this->id, 'position' => $this->position, 'weight_kg' => $this->weight_kg, 'reps' => $this->reps, 'rpe' => $this->rpe, 'target_rpe' => $this->target_rpe];
    }

    /** @param list<array<string, mixed>> $drops
     * @return array<string, mixed>
     */
    public function payload(array $drops = []): array
    {
        return $this->dropPayload() + ['set_type' => $this->set_type, 'set_kind' => $this->set_kind, 'completed_at' => $this->completed_at?->toISOString(), 'routine_set_id' => $this->routine_set_id, 'drops' => $drops];
    }
}
