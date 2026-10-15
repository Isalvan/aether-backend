<?php

namespace Flowt\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Ajustes propios de Flowt de una cuenta. Los comunes (idioma, zona horaria, tema) están en Platform.
 *
 * @property string $user_id
 * @property string $base_currency
 * @property string $period_start
 * @property int|null $weekly_hours
 * @property int $small_purchase_threshold_minor
 * @property string|null $highlighted_figure
 * @property string|null $privacy_pin_hash
 * @property int $failed_pin_attempts
 * @property Carbon|null $pin_locked_until
 * @property Carbon $updated_at
 */
class FlowtSettings extends Model
{
    public const CREATED_AT = null;

    public const PERIOD_PAYROLL = 'payroll';

    public const MAX_PIN_ATTEMPTS = 5;

    public const PIN_LOCK_MINUTES = 5;

    public $incrementing = false;

    protected $table = 'flowt_user_settings';

    protected $primaryKey = 'user_id';

    protected $keyType = 'string';

    protected $fillable = [
        'user_id', 'base_currency', 'period_start', 'weekly_hours', 'small_purchase_threshold_minor', 'highlighted_figure',
    ];

    protected $hidden = ['privacy_pin_hash'];

    protected $attributes = [
        'period_start' => '1',
        'small_purchase_threshold_minor' => 1000,
        'failed_pin_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'weekly_hours' => 'integer',
            'small_purchase_threshold_minor' => 'integer',
            'failed_pin_attempts' => 'integer',
            'pin_locked_until' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Ajustes efectivos de una cuenta: los guardados o, si no hay fila, los de por defecto (sin guardarlos).
     */
    public static function forUser(string $userId): self
    {
        return self::query()->find($userId)
            ?? new self(['user_id' => $userId, 'base_currency' => config('flowt.currencies')[0]]);
    }
}
