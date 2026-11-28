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
 * @property int $protected_days
 * @property int $effective_target
 * @property int $training_days
 * @property int $shortfall
 * @property string $status
 * @property Carbon $evaluated_at
 * @property Carbon|null $at_risk_notified_at
 */
class WeeklyCompliance extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_weekly_compliance';

    protected $fillable = ['user_id', 'week_start', 'goal', 'protected_days', 'effective_target', 'training_days', 'shortfall', 'status', 'evaluated_at'];

    protected function casts(): array
    {
        return ['week_start' => 'date', 'goal' => 'integer', 'protected_days' => 'integer', 'effective_target' => 'integer',
            'training_days' => 'integer', 'shortfall' => 'integer', 'evaluated_at' => 'datetime', 'at_risk_notified_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return ['week_start' => $this->week_start->toDateString(), 'goal' => $this->goal, 'protected_days' => $this->protected_days,
            'effective_target' => $this->effective_target, 'training_days' => $this->training_days, 'shortfall' => $this->shortfall,
            'status' => $this->status, 'evaluated_at' => $this->evaluated_at->toISOString()];
    }
}
