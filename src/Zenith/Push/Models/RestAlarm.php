<?php

namespace Zenith\Push\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $user_id
 * @property Carbon $fire_at
 * @property string $exercise_name
 * @property int $target_seconds
 */
class RestAlarm extends Model
{
    protected $table = 'zenith_rest_alarms';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['fire_at' => 'datetime', 'target_seconds' => 'integer'];
    }
}
