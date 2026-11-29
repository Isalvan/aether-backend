<?php

namespace Zenith\Routines\Models;

use Illuminate\Database\Eloquent\Model;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $routine_slot_id
 * @property int $position
 * @property int $planned_drops
 * @property array<string, string|null>|null $entry
 * @property list<array<string, string|null>>|null $drops
 */
class RoutineSet extends Model
{
    use HasUuidV7;

    public const FIELDS = ['set_type', 'set_kind', 'planned_drops', 'target_weight_kg', 'target_reps', 'target_rpe', 'rest_seconds', 'entry', 'drops'];

    protected $table = 'zenith_routine_sets';

    protected $fillable = self::FIELDS;

    protected $attributes = ['set_type' => 'R', 'set_kind' => 'normal', 'planned_drops' => 0];

    protected function casts(): array
    {
        return ['position' => 'integer', 'planned_drops' => 'integer', 'target_weight_kg' => 'float', 'target_reps' => 'integer', 'target_rpe' => 'float', 'rest_seconds' => 'integer', 'entry' => 'array', 'drops' => 'array'];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $result = ['id' => $this->id, 'position' => $this->position];
        foreach (self::FIELDS as $field) {
            $result[$field] = $this->getAttribute($field);
        }

        return $result;
    }
}
