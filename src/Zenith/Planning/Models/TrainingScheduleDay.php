<?php

namespace Zenith\Planning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Platform\System\Traits\HasUuidV7;
use Zenith\Routines\Models\Routine;

/**
 * @property string $id
 * @property int $week_index
 * @property int $day_of_week
 * @property-read Routine|null $routine
 */
class TrainingScheduleDay extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'zenith_training_schedule_days';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['week_index' => 'integer', 'day_of_week' => 'integer'];
    }

    /** @return BelongsTo<Routine, $this> */
    public function routine(): BelongsTo
    {
        return $this->belongsTo(Routine::class);
    }
}
