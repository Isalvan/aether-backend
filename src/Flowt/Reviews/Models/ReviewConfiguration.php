<?php

namespace Flowt\Reviews\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Revisión de la configuración que usa la revisión asistida (sube con cada cambio de categoría → cartera).
 *
 * @property string $user_id
 * @property int $revision
 * @property string|null $last_changed_category_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ReviewConfiguration extends Model
{
    protected $table = 'flowt_review_configurations';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['user_id', 'revision', 'last_changed_category_id'];

    protected $attributes = ['revision' => 0];

    protected function casts(): array
    {
        return ['revision' => 'integer'];
    }

    public static function revisionFor(string $userId): int
    {
        return (int) (self::query()->whereKey($userId)->value('revision') ?? 0);
    }
}
