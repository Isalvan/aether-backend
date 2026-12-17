<?php

namespace Zenith\Achievements\Actions;

use Carbon\CarbonImmutable;
use Platform\Accounts\Models\UserPreference;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Exercises\Models\Exercise;
use Zenith\Planning\Actions\GetPlan;
use Zenith\Settings\Actions\GetSettings;
use Zenith\Streak\Models\StreakProtection;
use Zenith\Workouts\Models\Workout;

/**
 * Historial completo de la cuenta con la forma de datos de la app (model.ts de zenith-fit),
 * la misma que monta la app desde la API, para el motor de logros.
 */
class AchievementHistory
{
    public function __construct(private GetPlan $plan, private GetSettings $settings) {}

    /** @return array{workouts: list<array<string, mixed>>, weights: list<array{date: string, kg: float}>, protections: list<array{date: string}>,
     *     plan: array{weeks: list<array{days: list<?string>, deload: bool}>, start: string, manual: ?int}, goal: int, today: string} */
    public function execute(string $userId): array
    {
        $timezone = UserPreference::forUser($userId)->timezone;
        $today = CarbonImmutable::now($timezone)->toDateString();
        $systemKeys = Exercise::withTrashed()->whereNotNull('system_key')->pluck('system_key', 'id')->all();
        $workouts = [];
        Workout::query()->where('user_id', $userId)->where('status', 'completed')->with(Workout::RELATIONS)->orderBy('id')
            ->chunk(200, function ($chunk) use (&$workouts, $systemKeys, $timezone): void {
                foreach ($chunk as $workout) {
                    $workouts[] = self::workout($workout->payload(), $systemKeys, $timezone);
                }
            });
        $settings = $this->settings->execute($userId);
        $days = $settings->getAttribute('available_days');

        return [
            'workouts' => $workouts,
            'weights' => BodyWeightEntry::query()->where('user_id', $userId)->orderBy('log_date')->get()
                ->map(fn (BodyWeightEntry $entry): array => ['date' => $entry->log_date->toDateString(), 'kg' => (float) $entry->weight_kg])->all(),
            'protections' => StreakProtection::query()->where('user_id', $userId)->orderBy('protected_date')->get()
                ->map(fn (StreakProtection $protection): array => ['date' => $protection->protected_date->toDateString()])->all(),
            'plan' => self::plan($this->plan->execute($userId), $today),
            // goal() de la app: días disponibles del perfil o, si no hay, el objetivo semanal.
            'goal' => is_array($days) && $days !== [] ? count($days) : (int) ($settings->getAttribute('weekly_workout_goal') ?: 4),
            'today' => $today,
        ];
    }

    /** Sesión de la API → Workout de la app. @return array<string, mixed> */
    private static function workout(array $w, array $systemKeys, string $timezone): array
    {
        $clock = fn (?string $instant): string => $instant ? CarbonImmutable::parse($instant)->setTimezone($timezone)->format('H:i') : '';
        $date = $w['local_date'] ?? CarbonImmutable::parse($w['started_at'] ?? $w['completed_at'])->setTimezone($timezone)->toDateString();
        $result = ['id' => $w['id'], 'date' => $date, 'start' => $clock($w['started_at'] ?? null), 'end' => $clock($w['completed_at'] ?? null),
            'routineId' => $w['routine_id'] ?? null, 'cardio' => null, 'moves' => []];
        if (($w['session_type'] ?? 'strength') === 'cardio' && is_array($w['cardio'] ?? null)) {
            $cardio = $w['cardio'];
            $result['cardio'] = ['minutes' => ($w['duration_seconds'] ?? 0) ? round($w['duration_seconds'] / 60) : 0,
                'km' => isset($cardio['distance_meters']) ? round($cardio['distance_meters'] / 10) / 100 : null,
                'kcal' => $cardio['calories'] ?? null, 'bpm' => $cardio['average_heart_rate'] ?? null, 'steps' => $cardio['steps'] ?? null];

            return $result;
        }
        $exercises = $w['exercises'] ?? [];
        usort($exercises, fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        $entry = fn (array $e): array => ['kg' => $e['weight_kg'] ?? null, 'reps' => $e['reps'] ?? null, 'rpe' => $e['rpe'] ?? null];
        foreach ($exercises as $exercise) {
            $sets = $exercise['sets'] ?? [];
            usort($sets, fn (array $a, array $b): int => $a['position'] <=> $b['position']);
            $result['moves'][] = [
                'exercise' => ['id' => $systemKeys[$exercise['exercise_id']] ?? $exercise['exercise_id'], 'name' => (string) $exercise['name']],
                'sets' => array_map(function (array $set) use ($entry): array {
                    $drops = $set['drops'] ?? [];
                    usort($drops, fn (array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));

                    return ['type' => $set['set_type'] ?? 'R', ...$entry($set), 'drops' => array_map($entry, $drops)];
                }, $sets),
            ];
        }

        return $result;
    }

    /**
     * Plan vigente de la API → ciclo de la app: semanas con siete días de lunes a domingo
     * (en la API el 0 es el domingo) y la marca de descarga.
     *
     * @return array{weeks: list<array{days: list<?string>, deload: bool}>, start: string, manual: ?int}
     */
    public static function plan(array $plan, string $today): array
    {
        $deload = array_flip(is_array($plan['deload_weeks'] ?? null) ? $plan['deload_weeks'] : []);
        $weeks = [];
        foreach (array_values($plan['weeks'] ?? []) as $i => $week) {
            $week = (array) $week;
            $days = [];
            for ($d = 0; $d < 7; $d++) {
                $value = $week[(string) (($d + 1) % 7)] ?? null;
                $days[] = is_array($value) ? ($value['id'] ?? null) : (is_object($value) ? ($value->id ?? null) : $value);
            }
            $weeks[] = ['days' => $days, 'deload' => isset($deload[$i])];
        }
        if ($weeks === []) {
            $weeks[] = ['days' => array_fill(0, 7, null), 'deload' => false];
        }
        $monday = CarbonImmutable::parse($today)->startOfWeek(CarbonImmutable::MONDAY)->toDateString();

        return ['weeks' => $weeks, 'start' => ($plan['start_date'] ?? null) ?: $monday,
            'manual' => is_int($plan['manual_active_week'] ?? null) ? $plan['manual_active_week'] : null];
    }
}
