<?php

namespace Zenith\Stats\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Actions\WorkoutAggregates;

class GetStatsSummary
{
    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function execute(string $userId, array $filters): array
    {
        $today = CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->toDateString();
        $from = CarbonImmutable::parse($filters['from'] ?? CarbonImmutable::parse($today)->subDays(27)->toDateString(), 'UTC');
        $to = CarbonImmutable::parse($filters['to'] ?? $today, 'UTC');
        if ($to->lt($from) || $from->diffInDays($to) > 365) {
            throw ZenithException::invalid('to', 'El rango debe estar ordenado y contener como máximo 366 días.');
        }
        $workouts = DB::table('zenith_workouts as workouts')->where('workouts.user_id', $userId)
            ->where('workouts.status', 'completed')->whereBetween('workouts.local_date', [$from->toDateString(), $to->toDateString()]);
        $totals = (clone $workouts)->leftJoin('zenith_cardio_details as cardio', 'cardio.workout_id', '=', 'workouts.id')
            ->selectRaw('COUNT(*) as workouts_count, COUNT(DISTINCT workouts.local_date) as training_days_count')
            ->selectRaw("COALESCE(SUM(CASE WHEN workouts.session_type = 'strength' THEN 1 ELSE 0 END), 0) as strength_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN workouts.session_type = 'cardio' THEN 1 ELSE 0 END), 0) as cardio_count")
            ->selectRaw('COALESCE(SUM(FLOOR(EXTRACT(EPOCH FROM (workouts.completed_at - workouts.started_at)))), 0) as total_duration_seconds')
            ->selectRaw('COALESCE(SUM(cardio.distance_meters), 0) as cardio_distance_meters')->first();
        $sets = (clone $workouts)->join('zenith_workout_exercises as exercises', 'exercises.workout_id', '=', 'workouts.id')
            ->join('zenith_workout_sets as sets', 'sets.workout_exercise_id', '=', 'exercises.id');
        $muscles = (clone $sets)->groupBy('exercises.muscle_code_snapshot')->orderBy('exercises.muscle_code_snapshot')
            ->select('exercises.muscle_code_snapshot as muscle_code')
            ->selectRaw('SUM('.WorkoutAggregates::COMPLETED_SQL.') as completed_sets_count')
            ->selectRaw('SUM('.WorkoutAggregates::EFFECTIVE_SQL.') as effective_sets_count')
            ->selectRaw('SUM('.WorkoutAggregates::VOLUME_SQL.') as volume_kg')->get();
        $volumes = (clone $sets)->groupBy('workouts.id')->select('workouts.id as workout_id')
            ->selectRaw('SUM('.WorkoutAggregates::VOLUME_SQL.') as volume_kg');
        // PostgreSQL date_trunc on the stored date groups Monday-Sunday across ISO year boundaries.
        $weekSql = "date_trunc('week', workouts.local_date::timestamp)::date";
        $weeks = (clone $workouts)->leftJoinSub($volumes, 'volumes', fn (JoinClause $join) => $join->on('volumes.workout_id', '=', 'workouts.id'))
            ->groupByRaw($weekSql)->orderByRaw($weekSql)
            ->selectRaw($weekSql.' as week_start, COUNT(*) as workouts_count, COUNT(DISTINCT workouts.local_date) as training_days_count')
            ->selectRaw('COALESCE(SUM(volumes.volume_kg), 0) as total_volume_kg')->get();

        return [
            'workouts_count' => (int) $totals->workouts_count, 'strength_count' => (int) $totals->strength_count,
            'cardio_count' => (int) $totals->cardio_count, 'training_days_count' => (int) $totals->training_days_count,
            'total_volume_kg' => round($muscles->sum(fn ($row) => (float) $row->volume_kg), 2),
            'completed_sets_count' => $muscles->sum(fn ($row) => (int) $row->completed_sets_count),
            'effective_sets_count' => $muscles->sum(fn ($row) => (int) $row->effective_sets_count),
            'total_duration_seconds' => (int) $totals->total_duration_seconds, 'cardio_distance_meters' => (int) $totals->cardio_distance_meters,
            'by_muscle' => $muscles->map(fn ($row) => ['muscle_code' => $row->muscle_code, 'effective_sets_count' => (int) $row->effective_sets_count, 'volume_kg' => (float) $row->volume_kg])->all(),
            'by_week' => $weeks->map(fn ($row) => ['week_start' => $row->week_start, 'workouts_count' => (int) $row->workouts_count, 'training_days_count' => (int) $row->training_days_count, 'total_volume_kg' => (float) $row->total_volume_kg])->all(),
        ];
    }
}
