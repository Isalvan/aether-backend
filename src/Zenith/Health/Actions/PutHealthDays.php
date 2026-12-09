<?php

namespace Zenith\Health\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Health\Models\HealthDay;

/**
 * Guarda varios días de salud de una vez (lo que trae una sincronización de Health Connect).
 * Fusiona como Firestore con merge: un campo que no viene se conserva y uno que viene a null se borra.
 */
class PutHealthDays
{
    /** Campo anidado del contrato → columna. */
    private const NESTED = [
        'heart_rate' => ['avg' => 'heart_rate_avg', 'min' => 'heart_rate_min', 'max' => 'heart_rate_max'],
        'spo2' => ['avg' => 'spo2_avg', 'min' => 'spo2_min'],
        'sleep' => [
            'minutes' => 'sleep_minutes', 'in_bed_minutes' => 'sleep_in_bed_minutes',
            'deep_minutes' => 'sleep_deep_minutes', 'rem_minutes' => 'sleep_rem_minutes',
            'light_minutes' => 'sleep_light_minutes', 'awake_minutes' => 'sleep_awake_minutes',
            'start' => 'sleep_start', 'end' => 'sleep_end',
        ],
    ];

    private const FLAT = ['steps', 'distance_km', 'active_kcal', 'resting_heart_rate', 'hrv_ms', 'respiratory_rate', 'vo2max'];

    /**
     * @param  list<array<string, mixed>>  $days
     * @return list<HealthDay>
     */
    public function execute(User $user, array $days, string $source = 'health_connect'): array
    {
        return DB::transaction(function () use ($user, $days, $source): array {
            // Serializa las primeras inserciones de un mismo día desde dos dispositivos.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $saved = [];
            foreach ($days as $day) {
                $date = (string) $day['date'];
                $entry = HealthDay::query()->where('user_id', $user->id)->where('day', $date)->lockForUpdate()->first() ?? new HealthDay;
                $entry->user_id = $user->id;
                $entry->day = Carbon::parse($date);
                $entry->fill([...self::columns($day), 'source' => $source, 'synced_at' => now()]);
                $entry->save();
                $saved[] = $entry;
            }

            return $saved;
        });
    }

    /**
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    public static function columns(array $day): array
    {
        $columns = [];
        foreach (self::FLAT as $key) {
            if (array_key_exists($key, $day)) {
                $columns[$key] = $day[$key];
            }
        }
        foreach (self::NESTED as $group => $map) {
            if (! array_key_exists($group, $day)) {
                continue;
            }
            $values = $day[$group];
            foreach ($map as $key => $column) {
                // `sleep: null` borra el bloque entero; un bloque con claves sueltas solo toca esas.
                if ($values === null || (is_array($values) && array_key_exists($key, $values))) {
                    $columns[$column] = $values[$key] ?? null;
                }
            }
        }
        foreach (['sleep_start', 'sleep_end'] as $instant) {
            if (isset($columns[$instant])) {
                $columns[$instant] = Carbon::parse($columns[$instant])->utc()->startOfSecond();
            }
        }

        return $columns;
    }
}
