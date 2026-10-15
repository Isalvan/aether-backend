<?php

namespace Zenith\PersonalBests\Models;

use Illuminate\Database\Eloquent\Model;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string $exercise_id
 * @property float|null $max_weight_kg
 * @property int|null $max_weight_reps
 * @property string|null $max_weight_set_id
 * @property float|null $max_estimated_1rm_kg
 * @property string|null $max_estimated_1rm_set_id
 * @property string|null $last_workout_exercise_id
 */
class PersonalBestProjection extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'zenith_personal_best_projections';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['max_weight_kg' => 'float', 'max_weight_reps' => 'integer', 'max_estimated_1rm_kg' => 'float', 'calculated_at' => 'datetime'];
    }
}
