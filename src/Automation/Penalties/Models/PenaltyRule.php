<?php

namespace Automation\Penalties\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property bool $enabled
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $source_wallet_id
 * @property string|null $target_wallet_id
 * @property Carbon|null $activated_at
 * @property Carbon|null $activation_week_start
 */
class PenaltyRule extends Model
{
    use HasUuidV7;

    protected $table = 'automation_penalty_rules';

    protected $fillable = ['user_id', 'enabled', 'amount_minor', 'currency', 'source_wallet_id', 'target_wallet_id', 'activated_at', 'activation_week_start'];

    protected $attributes = ['enabled' => false, 'amount_minor' => 1000, 'currency' => 'EUR'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'amount_minor' => 'integer', 'activated_at' => 'datetime', 'activation_week_start' => 'date'];
    }

    public static function forUser(string $userId): self
    {
        return self::query()->where('user_id', $userId)->first() ?? new self(['user_id' => $userId]);
    }
}
