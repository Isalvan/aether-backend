<?php

namespace Zenith\Streak\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property Carbon $protected_date
 * @property string $reason
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class StreakProtection extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_streak_protections';

    protected $fillable = ['reason', 'notes'];

    protected function casts(): array
    {
        return ['protected_date' => 'date'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return ['id' => $this->id, 'date' => $this->protected_date->toDateString(), 'reason' => $this->reason, 'notes' => $this->notes,
            'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString()];
    }
}
