<?php

namespace Zenith\Routines\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Platform\System\Traits\HasUuidV7;
use Zenith\Exercises\Models\Exercise;

/**
 * @property string $id
 * @property string $routine_slot_id
 * @property string $exercise_id
 * @property int $position
 * @property-read Exercise $exercise
 */
class RoutineSlotOption extends Model
{
    use HasUuidV7;

    public const UPDATED_AT = null;

    protected $table = 'zenith_routine_slot_options';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<Exercise, $this> */
    public function exercise(): BelongsTo
    {
        // A deleted routine may still reference a subsequently soft-deleted exercise.
        return $this->belongsTo(Exercise::class)->withTrashed();
    }
}
