<?php

namespace Zenith\Workouts\Models;

use Illuminate\Database\Eloquent\Model;

/** @property string $workout_id */
class CardioDetail extends Model
{
    public const FIELDS = ['activity_type', 'duration_seconds', 'distance_meters', 'calories', 'average_heart_rate', 'steps'];

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'workout_id';

    protected $keyType = 'string';

    protected $table = 'zenith_cardio_details';

    protected $fillable = self::FIELDS;

    protected function casts(): array
    {
        return ['duration_seconds' => 'integer', 'distance_meters' => 'integer', 'calories' => 'integer', 'average_heart_rate' => 'integer', 'steps' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->only(self::FIELDS);
    }
}
