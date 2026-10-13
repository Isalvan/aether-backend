<?php

namespace Zenith\Routines\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Platform\System\Traits\HasUuidV7;

/**
 * @property string $id
 * @property string $routine_id
 * @property int $position
 * @property string|null $notes
 * @property-read Collection<int, RoutineSlotOption> $options
 * @property-read Collection<int, RoutineSet> $sets
 */
class RoutineSlot extends Model
{
    use HasUuidV7;

    protected $table = 'zenith_routine_slots';

    protected $fillable = ['notes'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return HasMany<RoutineSlotOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(RoutineSlotOption::class)->orderBy('position');
    }

    /** @return HasMany<RoutineSet, $this> */
    public function sets(): HasMany
    {
        return $this->hasMany(RoutineSet::class, 'routine_slot_id')->orderBy('position');
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'id' => $this->id, 'position' => $this->position, 'notes' => $this->notes,
            'options' => $this->options->map(fn (RoutineSlotOption $option) => ['id' => $option->id, 'position' => $option->position, 'exercise' => $option->exercise->payload(true)])->all(),
            'sets' => $this->sets->map(fn (RoutineSet $set) => $set->payload())->all(),
        ];
    }
}
