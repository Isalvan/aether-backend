<?php

namespace Zenith\Exercises\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;
use Zenith\Shared\Http\Validation;

/**
 * @property string $id
 * @property string|null $owner_user_id
 * @property string|null $system_key
 * @property string $name
 * @property string $normalized_name
 * @property string $muscle_code
 * @property string $equipment_code
 * @property bool $is_active
 * @property array<string, int>|null $rest
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Exercise extends Model
{
    use HasUuidV7, SoftDeletes;

    public const MUSCLES = ['chest', 'back', 'legs', 'shoulders', 'arms', 'core', 'other'];

    public const EQUIPMENT = ['barbell', 'dumbbell', 'cable', 'machine', 'bodyweight', 'other'];

    public const MAX_NORMALIZED_LENGTH = 160;

    protected $table = 'zenith_exercises';

    protected $fillable = ['name', 'muscle_code', 'equipment_code', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'rest' => 'array'];
    }

    public static function normalize(string $name): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $name)), 'UTF-8');
    }

    /** @return Builder<Exercise> */
    public static function visibleTo(string $userId): Builder
    {
        return self::query()->where(function (Builder $query) use ($userId): void {
            $query->whereNull('owner_user_id')->orWhere('owner_user_id', $userId);
        });
    }

    /** @return array<string, mixed> */
    public function payload(bool $compact = false): array
    {
        $result = [
            'id' => $this->id, 'name' => $this->name,
            'muscle_code' => $this->muscle_code, 'equipment_code' => $this->equipment_code,
            'is_system' => $this->owner_user_id === null, 'is_active' => $this->is_active,
        ];
        if (! $compact) {
            $result += ['system_key' => $this->system_key, 'rest' => Validation::restValue($this->rest), 'created_at' => $this->created_at->toISOString(), 'updated_at' => $this->updated_at->toISOString()];
        }

        return $result;
    }
}
