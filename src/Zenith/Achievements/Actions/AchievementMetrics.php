<?php

namespace Zenith\Achievements\Actions;

use Illuminate\Support\Facades\DB;
use Zenith\PersonalBests\Actions\EstimatedOneRepMax;
use Zenith\Streak\Actions\GetStreak;
use Zenith\Workouts\Actions\WorkoutAggregates;

class AchievementMetrics
{
    public function __construct(private GetStreak $streak) {}

    /** @return array<string, int|float> */
    public function execute(string $userId): array
    {
        $sessions = DB::table('zenith_workouts')->where('user_id', $userId)->where('status', 'completed')->count();
        $sets = DB::table('zenith_workouts as workouts')
            ->join('zenith_workout_exercises as exercises', 'exercises.workout_id', '=', 'workouts.id')
            ->join('zenith_workout_sets as sets', 'sets.workout_exercise_id', '=', 'exercises.id')
            ->where('workouts.user_id', $userId)->where('exercises.user_id', $userId)
            ->where('workouts.status', 'completed')->where('workouts.session_type', 'strength');
        $totals = (clone $sets)->selectRaw('COALESCE(SUM('.WorkoutAggregates::COMPLETED_SQL.'), 0) as completed_sets')
            ->selectRaw("COALESCE(MAX(CASE WHEN sets.parent_set_id IS NULL AND sets.set_type <> 'W' AND sets.weight_kg > 0 AND sets.reps > 0 THEN sets.weight_kg ELSE 0 END), 0) as max_weight")->first();
        $volumes = (clone $sets)->groupBy('workouts.id')->selectRaw('SUM('.WorkoutAggregates::VOLUME_SQL.') as volume');
        $maxVolume = DB::query()->fromSub($volumes, 'volumes')->max('volume') ?? 0;

        // Una fila por sesión/ejercicio. Como la fórmula limita reps a 30, basta conservar
        // el mayor peso de cada una de las 30 clases de repeticiones, sin cargar series.
        $repBucket = 'LEAST(sets.reps, 30)';
        $candidates = (clone $sets)->whereNull('sets.parent_set_id')->where('sets.set_type', '<>', 'W')
            ->where('sets.weight_kg', '>', 0)->where('sets.reps', '>', 0)->whereNotNull('exercises.exercise_id')
            ->groupBy('workouts.id', 'workouts.completed_at', 'exercises.exercise_id')->groupByRaw($repBucket)
            ->select('workouts.id as workout_id', 'workouts.completed_at', 'exercises.exercise_id')
            ->selectRaw($repBucket.' as reps, MAX(sets.weight_kg) as max_weight');
        $history = DB::query()->fromSub($candidates, 'candidates')->groupBy('workout_id', 'completed_at', 'exercise_id')
            ->select('workout_id', 'completed_at', 'exercise_id')->selectRaw('MAX(max_weight) as max_weight, jsonb_object_agg(reps, max_weight) as rm_candidates')
            ->orderBy('completed_at')->orderBy('workout_id')->orderBy('exercise_id')->get();
        $bests = [];
        $beaten = 0;
        foreach ($history as $row) {
            $weight = (float) $row->max_weight;
            $rm = 0.0;
            foreach (json_decode($row->rm_candidates, true, 512, JSON_THROW_ON_ERROR) as $reps => $candidateWeight) {
                $rm = max($rm, EstimatedOneRepMax::calculate((float) $candidateWeight, (int) $reps));
            }
            $previous = $bests[$row->exercise_id] ?? null;
            if ($previous === null || $weight > $previous['weight'] || $rm > $previous['rm']) {
                $beaten++;
            }
            $bests[$row->exercise_id] = ['weight' => max($weight, $previous['weight'] ?? 0), 'rm' => max($rm, $previous['rm'] ?? 0)];
        }

        return ['sessions_total' => $sessions, 'max_session_volume_kg' => round((float) $maxVolume, 2),
            'max_weight_lifted_kg' => (float) $totals->max_weight, 'completed_sets_total' => (int) $totals->completed_sets,
            'personal_bests_beaten' => $beaten, 'weekly_streak_best' => $this->streak->execute($userId)['best_weeks']];
    }
}
