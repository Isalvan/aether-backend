<?php

namespace Zenith\Health\Series;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Zenith\Health\Models\HealthDay;
use Zenith\Settings\Models\UserSettings;
use Zenith\Workouts\Models\Workout;

/**
 * Cruza cada entreno con las series por minuto de Health Connect: pulso (medio, mínimo, máximo, zonas, curva y
 * recuperación a los 2 minutos), pasos y kcal durante el entreno, y el resumen de ese día (sueño de la noche anterior,
 * pulso en reposo, HRV).
 */
class WorkoutHealth
{
    /** Puntos máximos de la curva de pulso por entreno. */
    private const CURVE_POINTS = 90;

    public function __construct(private readonly HealthSeries $series) {}

    /**
     * @param  array{workout_id?: string, from?: string, to?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     */
    public function execute(string $userId, array $filters): array
    {
        $query = Workout::query()->with('cardio')->where('user_id', $userId)->where('status', 'completed')->whereNotNull('completed_at');
        if (isset($filters['workout_id'])) {
            $query->whereKey($filters['workout_id']);
        }
        if (isset($filters['from'])) {
            $query->where('local_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('local_date', '<=', $filters['to']);
        }
        $workouts = $query->orderByDesc('started_at')->limit($filters['limit'] ?? 5)->get();
        if ($workouts->isEmpty()) {
            return [];
        }
        $days = HealthDay::query()->where('user_id', $userId)
            ->whereIn('day', $workouts->map(fn (Workout $w) => $w->local_date->toDateString())->unique()->values())
            ->get()->keyBy(fn (HealthDay $d) => $d->day->toDateString());
        $birth = UserSettings::query()->whereKey($userId)->value('birth_date');

        return $workouts->map(function (Workout $w) use ($userId, $days, $birth): array {
            $start = CarbonImmutable::parse($w->started_at)->utc();
            $end = CarbonImmutable::parse($w->completed_at)->utc();
            $hr = $this->series->read($userId, 'heart_rate', $start->startOfMinute(), $end->addMinute()->startOfMinute());
            $after = $this->series->read($userId, 'heart_rate', $end->startOfMinute()->addMinute(), $end->startOfMinute()->addMinutes(4));
            $maxHr = $this->maxHeartRate($userId, $birth, $w->local_date->toDateString());
            $minutes = max(1, (int) ceil($start->diffInMinutes($end)));
            $day = $days->get($w->local_date->toDateString());

            return [
                'workout' => [
                    'id' => $w->id, 'name' => $w->name, 'session_type' => $w->session_type, 'local_date' => $w->local_date->toDateString(),
                    'started_at' => $start->toISOString(), 'completed_at' => $end->toISOString(), 'duration_minutes' => $minutes,
                    'cardio' => $w->cardio?->payload(),
                ],
                'heart_rate' => $hr === [] ? null : [
                    'avg' => (int) round(array_sum(array_map(fn (array $p) => $p['value'] * $p['samples'], $hr)) / max(1, array_sum(array_column($hr, 'samples')))),
                    'min' => (int) round(min(array_column($hr, 'min'))),
                    'max' => (int) round(max(array_column($hr, 'max'))),
                    'minutes_with_data' => count($hr),
                    'coverage_pct' => (int) min(100, round(count($hr) * 100 / $minutes)),
                ],
                'zones' => $hr === [] ? null : $this->zones($hr, $maxHr),
                'recovery' => $this->recovery($hr, $after),
                'curve' => $this->curve($hr, $start),
                'steps' => $this->total($userId, 'steps', $start, $end),
                'active_kcal' => $this->total($userId, 'active_kcal', $start, $end),
                'day' => $day === null ? null : [
                    'resting_heart_rate' => $day->resting_heart_rate, 'hrv_ms' => $day->hrv_ms,
                    'sleep_minutes' => $day->sleep_minutes, 'sleep_deep_minutes' => $day->sleep_deep_minutes,
                    'sleep_rem_minutes' => $day->sleep_rem_minutes, 'sleep_awake_minutes' => $day->sleep_awake_minutes,
                    'sleep_start' => $day->sleep_start?->toISOString(), 'sleep_end' => $day->sleep_end?->toISOString(),
                    'steps' => $day->steps,
                ],
            ];
        })->all();
    }

    /**
     * Pulso máximo para las zonas: por edad (208 - 0,7 × edad, Tanaka) o, si el máximo visto en 180 días es mayor, ese.
     *
     * @return array{value: int, source: string}
     */
    private function maxHeartRate(string $userId, mixed $birth, string $date): array
    {
        $observed = (int) round((float) DB::table('zenith_health_minutes')->where('user_id', $userId)->where('metric', 'heart_rate')
            ->where('minute', '>=', CarbonImmutable::parse($date)->subDays(180))->max(DB::raw('coalesce(max, value)')));
        $byAge = $birth ? (int) round(208 - 0.7 * (int) floor(CarbonImmutable::parse((string) $birth)->diffInYears(CarbonImmutable::parse($date)))) : null;
        if ($byAge !== null && $byAge >= $observed) {
            return ['value' => $byAge, 'source' => 'edad'];
        }
        if ($observed >= 120) {
            return ['value' => $observed, 'source' => 'máximo registrado'];
        }

        return ['value' => $byAge ?? 190, 'source' => $byAge !== null ? 'edad' : 'estimado'];
    }

    /**
     * @param  list<array<string, mixed>>  $hr
     * @param  array{value: int, source: string}  $max
     * @return array<string, mixed>
     */
    private function zones(array $hr, array $max): array
    {
        $minutes = ['z1' => 0, 'z2' => 0, 'z3' => 0, 'z4' => 0, 'z5' => 0, 'below' => 0];
        foreach ($hr as $p) {
            $pct = $p['value'] / $max['value'];
            $zone = match (true) {
                $pct >= 0.9 => 'z5', $pct >= 0.8 => 'z4', $pct >= 0.7 => 'z3', $pct >= 0.6 => 'z2', $pct >= 0.5 => 'z1', default => 'below',
            };
            $minutes[$zone]++;
        }

        return ['max_heart_rate' => $max['value'], 'max_heart_rate_source' => $max['source'], 'minutes' => $minutes,
            'bounds' => ['z1' => '50-60%', 'z2' => '60-70%', 'z3' => '70-80%', 'z4' => '80-90%', 'z5' => '90-100%']];
    }

    /**
     * Recuperación: pico de los últimos 5 minutos frente al pulso medio 1-3 minutos después de acabar.
     *
     * @param  list<array<string, mixed>>  $hr
     * @param  list<array<string, mixed>>  $after
     * @return array<string, int>|null
     */
    private function recovery(array $hr, array $after): ?array
    {
        $last = array_slice($hr, -5);
        if ($last === [] || $after === []) {
            return null;
        }
        $peak = (int) round(max(array_column($last, 'max')));
        $then = (int) round(array_sum(array_column($after, 'value')) / count($after));

        return ['peak_last_5_min' => $peak, 'avg_1_to_3_min_after' => $then, 'drop_bpm' => $peak - $then];
    }

    /**
     * Curva de pulso como [minuto desde el inicio, media], con como mucho CURVE_POINTS puntos.
     *
     * @param  list<array<string, mixed>>  $hr
     * @return list<array{0: int, 1: int}>
     */
    private function curve(array $hr, CarbonImmutable $start): array
    {
        $step = max(1, (int) ceil(count($hr) / self::CURVE_POINTS));
        $curve = [];
        foreach (array_chunk($hr, $step) as $chunk) {
            $offset = (int) floor(CarbonImmutable::parse($chunk[0]['t'])->diffInMinutes($start->startOfMinute(), true));
            $curve[] = [$offset, (int) round(array_sum(array_column($chunk, 'value')) / count($chunk))];
        }

        return $curve;
    }

    private function total(string $userId, string $metric, CarbonImmutable $start, CarbonImmutable $end): ?int
    {
        $sum = DB::table('zenith_health_minutes')->where('user_id', $userId)->where('metric', $metric)
            ->where('minute', '>=', $start->startOfMinute())->where('minute', '<', $end->addMinute()->startOfMinute())->sum('value');

        return $sum > 0 ? (int) round((float) $sum) : null;
    }
}
