<?php

namespace Zenith\Achievements\Actions;

use Carbon\CarbonImmutable;
use Platform\Accounts\Models\UserPreference;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Planning\Actions\GetPlan;
use Zenith\Planning\Models\PlanVersion;
use Zenith\Streak\Models\StreakProtection;
use Zenith\Workouts\Models\Workout;

/**
 * Historial completo del usuario con la forma que usa el motor de logros, la misma que
 * monta la aplicación desde la API (workoutFromApi, planFromApi, planVersionFromApi...).
 */
class AchievementHistory
{
    private const CARDIO_FROM_API = ['treadmill' => 'Cinta', 'running' => 'Correr', 'cycling' => 'Ciclismo', 'stationary_bike' => 'Bici Estática',
        'rowing' => 'Remo', 'elliptical' => 'Elíptica', 'walking' => 'Caminar', 'other' => 'Otro'];

    public function __construct(private GetPlan $plan) {}

    /** @return array{workouts: list<array<string, mixed>>, weightLogs: list<array<string, mixed>>, protections: list<array<string, mixed>>,
     *     weeklyPlan: array<string, mixed>|null, planVersions: list<array<string, mixed>>, now: string, timezone: string} */
    public function execute(string $userId): array
    {
        $timezone = UserPreference::forUser($userId)->timezone;
        $systemKeys = Exercise::query()->whereNotNull('system_key')->pluck('system_key', 'id')->all();
        $workouts = [];
        Workout::query()->where('user_id', $userId)->where('status', 'completed')->with(Workout::RELATIONS)->orderBy('id')
            ->chunk(200, function ($chunk) use (&$workouts, $systemKeys, $timezone): void {
                foreach ($chunk as $workout) {
                    $workouts[] = self::workout($workout->payload(), $systemKeys, $timezone);
                }
            });

        $plan = $this->plan->execute($userId);

        return [
            'workouts' => $workouts,
            'weightLogs' => BodyWeightEntry::query()->where('user_id', $userId)->orderBy('log_date')->get()
                ->map(fn (BodyWeightEntry $entry): array => ['date' => $entry->log_date->toDateString(), 'weight' => (float) $entry->weight_kg])->all(),
            'protections' => StreakProtection::query()->where('user_id', $userId)->orderBy('protected_date')->get()
                ->map(fn (StreakProtection $protection): array => ['date' => $protection->protected_date->toDateString()])->all(),
            // Sin plan guardado la API devuelve uno por defecto sin fecha: para la aplicación es «sin plan».
            'weeklyPlan' => ($plan['updated_at'] ?? null) === null && empty($plan['pending']) ? null : self::plan($plan, $timezone),
            'planVersions' => PlanVersion::query()->where('user_id', $userId)->orderBy('effective_from')->get()
                ->map(fn (PlanVersion $version): array => ['id' => $version->effective_from->toDateString(), ...self::planFields($version->payload(), $timezone)])->all(),
            'now' => now()->toISOString(),
            'timezone' => $timezone,
        ];
    }

    /** workoutFromApi + ids de la interfaz para los ejercicios del sistema. @return array<string, mixed> */
    private static function workout(array $w, array $systemKeys, string $timezone): array
    {
        $date = $w['started_at'] ?? $w['completed_at'] ?? now()->toISOString();
        $clock = fn (?string $instant): ?string => $instant ? CarbonImmutable::parse($instant)->setTimezone($timezone)->format('H:i') : null;
        $result = ['id' => $w['id'], 'sessionType' => $w['session_type'] ?? 'strength', 'date' => $date, 'createdAt' => $date,
            'localDate' => $w['local_date'] ?? null, 'startTime' => $clock($w['started_at'] ?? null), 'endTime' => $clock($w['completed_at'] ?? null)];
        if ($result['sessionType'] === 'cardio' && is_array($w['cardio'] ?? null)) {
            $cardio = $w['cardio'];
            $result['cardioStats'] = ['type' => self::CARDIO_FROM_API[$cardio['activity_type'] ?? ''] ?? 'Otro',
                'duration' => ($w['duration_seconds'] ?? 0) ? (int) round($w['duration_seconds'] / 60) : 0,
                'distance' => isset($cardio['distance_meters']) ? round($cardio['distance_meters'] / 10) / 100 : 0,
                'calories' => $cardio['calories'] ?? 0, 'heartRate' => $cardio['average_heart_rate'] ?? 0, 'steps' => $cardio['steps'] ?? 0];
        }
        $exercises = $w['exercises'] ?? [];
        usort($exercises, fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        $result['exercises'] = array_map(function (array $exercise) use ($systemKeys): array {
            $sets = $exercise['sets'] ?? [];
            usort($sets, fn (array $a, array $b): int => $a['position'] <=> $b['position']);

            return ['exerciseId' => $systemKeys[$exercise['exercise_id']] ?? $exercise['exercise_id'], 'name' => $exercise['name'],
                'sets' => array_map(function (array $set): array {
                    $drops = $set['drops'] ?? [];
                    usort($drops, fn (array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));

                    return ['setKind' => $set['set_kind'] ?? 'normal', 'setType' => $set['set_type'] ?? 'R', 'weight' => $set['weight_kg'] ?? 0,
                        'reps' => $set['reps'] ?? 0, 'rpe' => $set['rpe'] ?? null,
                        'drops' => array_map(fn (array $d): array => ['weight' => $d['weight_kg'] ?? 0, 'reps' => $d['reps'] ?? 0], $drops)];
                }, $sets)];
        }, $exercises);

        return $result;
    }

    /** planFromApi: el cambio que espera a un lunes futuro va en `pendingPlan`. @return array<string, mixed> */
    private static function plan(array $plan, string $timezone): array
    {
        $pending = $plan['pending'] ?? null;

        return self::planFields($plan, $timezone) + (is_array($pending) && ($pending['effective_from'] ?? null)
            ? ['pendingPlan' => ['plan' => self::planFields($pending, $timezone), 'effectiveFrom' => $pending['effective_from']]] : []);
    }

    /** Semanas de la API (lista; día → rutina) + semanas de descarga → mapa de semanas de la aplicación. @return array<string, mixed> */
    private static function planFields(array $plan, string $timezone): array
    {
        $deload = array_flip(is_array($plan['deload_weeks'] ?? null) ? $plan['deload_weeks'] : []);
        $weeks = [];
        foreach (array_values($plan['weeks'] ?? []) as $i => $week) {
            $week = (array) $week;
            $days = [];
            for ($d = 0; $d <= 6; $d++) {
                $value = $week[(string) $d] ?? $week[$d] ?? null;
                $days[(string) $d] = is_array($value) ? ($value['id'] ?? null) : (is_object($value) ? ($value->id ?? null) : $value);
            }
            if (isset($deload[$i])) {
                $days['deload'] = true;
            }
            $weeks[(string) $i] = $days;
        }
        if ($weeks === []) {
            $weeks['0'] = array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], null);
        }

        return ['weeksCount' => ($plan['weeks_count'] ?? 0) ?: count($weeks), 'startDate' => ($plan['start_date'] ?? null) ?: CarbonImmutable::now($timezone)->toDateString(),
            'manualActiveWeek' => is_int($plan['manual_active_week'] ?? null) ? $plan['manual_active_week'] : null, 'weeks' => $weeks];
    }
}
