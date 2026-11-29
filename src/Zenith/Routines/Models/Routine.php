<?php

namespace Zenith\Routines\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;
use Zenith\Shared\Http\Validation;

/**
 * @property string $id
 * @property string $user_id
 * @property string $name
 * @property string|null $notes
 * @property bool $is_active
 * @property array<string, int>|null $rest
 * @property int $version
 * @property int $slots_count
 * @property int $sets_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, RoutineSlot> $slots
 */
class Routine extends Model
{
    use HasUuidV7, SoftDeletes;

    protected $table = 'zenith_routines';

    protected $fillable = ['name', 'notes', 'is_active'];

    protected $attributes = ['is_active' => true, 'version' => 1];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'rest' => 'array', 'version' => 'integer', 'slots_count' => 'integer', 'sets_count' => 'integer'];
    }

    /** @return HasMany<RoutineSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(RoutineSlot::class)->orderBy('position');
    }

    /** @return array<string, mixed> */
    public function payload(bool $summary = false): array
    {
        $result = [
            'id' => $this->id, 'name' => $this->name, 'notes' => $this->notes, 'rest' => Validation::restValue($this->rest),
            'is_active' => $this->is_active, 'version' => $this->version,
            'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString(),
        ];
        if ($summary) {
            $result += ['slots_count' => $this->slots_count, 'sets_count' => $this->sets_count];
        } else {
            $result['slots'] = $this->slots->map(fn (RoutineSlot $slot) => $slot->payload())->all();
        }

        return $result;
    }
}
