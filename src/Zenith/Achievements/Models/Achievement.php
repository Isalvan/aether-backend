<?php

namespace Zenith\Achievements\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property string $achievement_code
 * @property int $level
 * @property array<string, mixed>|null $context
 * @property Carbon $achieved_at
 */
class Achievement extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'zenith_achievements';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['level' => 'integer', 'context' => 'array', 'achieved_at' => 'datetime'];
    }
}
