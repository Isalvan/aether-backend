<?php

namespace Zenith\BodyWeight\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $user_id
 * @property Carbon $log_date
 * @property float $weight_kg
 * @property string|null $note
 * @property Carbon|null $measured_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class BodyWeightEntry extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_body_weight_entries';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['weight_kg', 'note', 'measured_at'];

    protected function casts(): array
    {
        return ['log_date' => 'date', 'weight_kg' => 'float', 'measured_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'id' => $this->id, 'log_date' => $this->log_date->toDateString(),
            'weight_kg' => $this->weight_kg, 'note' => $this->note,
            'measured_at' => $this->measured_at?->toISOString(),
            'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
