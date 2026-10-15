<?php

namespace Zenith\Compliance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property Carbon $week_start
 * @property int $goal
 */
class WeeklyTarget extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_weekly_targets';

    protected $fillable = ['user_id', 'week_start', 'goal'];

    protected function casts(): array
    {
        return ['week_start' => 'date', 'goal' => 'integer'];
    }
}
