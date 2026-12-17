<?php

namespace Zenith\Health\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\System\Traits\HasUuidV7;

/**
 * Resumen de salud de un día (Health Connect). Todas las métricas son opcionales.
 *
 * @property string $id
 * @property string $user_id
 * @property Carbon $day
 * @property int|null $steps
 * @property float|null $distance_km
 * @property int|null $active_kcal
 * @property int|null $heart_rate_avg
 * @property int|null $heart_rate_min
 * @property int|null $heart_rate_max
 * @property int|null $resting_heart_rate
 * @property int|null $hrv_ms
 * @property float|null $spo2_avg
 * @property float|null $spo2_min
 * @property float|null $respiratory_rate
 * @property float|null $vo2max
 * @property int|null $sleep_minutes
 * @property int|null $sleep_in_bed_minutes
 * @property int|null $sleep_deep_minutes
 * @property int|null $sleep_rem_minutes
 * @property int|null $sleep_light_minutes
 * @property int|null $sleep_awake_minutes
 * @property Carbon|null $sleep_start
 * @property Carbon|null $sleep_end
 * @property string $source
 * @property Carbon|null $synced_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class HealthDay extends Model
{
    use HasUuidV7;

    /** Columnas de métricas, en el orden del contrato. */
    public const METRICS = [
        'steps', 'distance_km', 'active_kcal', 'heart_rate_avg', 'heart_rate_min', 'heart_rate_max',
        'resting_heart_rate', 'hrv_ms', 'spo2_avg', 'spo2_min', 'respiratory_rate', 'vo2max',
        'sleep_minutes', 'sleep_in_bed_minutes', 'sleep_deep_minutes', 'sleep_rem_minutes',
        'sleep_light_minutes', 'sleep_awake_minutes', 'sleep_start', 'sleep_end',
    ];

    protected $table = 'zenith_health_days';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [...self::METRICS, 'source', 'synced_at'];

    protected function casts(): array
    {
        return [
            'day' => 'date',
            'steps' => 'integer', 'distance_km' => 'float', 'active_kcal' => 'integer',
            'heart_rate_avg' => 'integer', 'heart_rate_min' => 'integer', 'heart_rate_max' => 'integer',
            'resting_heart_rate' => 'integer', 'hrv_ms' => 'integer',
            'spo2_avg' => 'float', 'spo2_min' => 'float', 'respiratory_rate' => 'float', 'vo2max' => 'float',
            'sleep_minutes' => 'integer', 'sleep_in_bed_minutes' => 'integer', 'sleep_deep_minutes' => 'integer',
            'sleep_rem_minutes' => 'integer', 'sleep_light_minutes' => 'integer', 'sleep_awake_minutes' => 'integer',
            'sleep_start' => 'datetime', 'sleep_end' => 'datetime', 'synced_at' => 'datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'date' => $this->day->toDateString(),
            'steps' => $this->steps,
            'distance_km' => $this->distance_km,
            'active_kcal' => $this->active_kcal,
            'heart_rate' => ['avg' => $this->heart_rate_avg, 'min' => $this->heart_rate_min, 'max' => $this->heart_rate_max],
            'resting_heart_rate' => $this->resting_heart_rate,
            'hrv_ms' => $this->hrv_ms,
            'spo2' => ['avg' => $this->spo2_avg, 'min' => $this->spo2_min],
            'respiratory_rate' => $this->respiratory_rate,
            'vo2max' => $this->vo2max,
            'sleep' => [
                'minutes' => $this->sleep_minutes, 'in_bed_minutes' => $this->sleep_in_bed_minutes,
                'deep_minutes' => $this->sleep_deep_minutes, 'rem_minutes' => $this->sleep_rem_minutes,
                'light_minutes' => $this->sleep_light_minutes, 'awake_minutes' => $this->sleep_awake_minutes,
                'start' => $this->sleep_start?->toISOString(), 'end' => $this->sleep_end?->toISOString(),
            ],
            'source' => $this->source,
            'synced_at' => $this->synced_at?->toISOString(),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
