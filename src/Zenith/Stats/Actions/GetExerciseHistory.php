<?php

namespace Zenith\Stats\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Zenith\Exercises\Exceptions\ExerciseNotFound;
use Zenith\Exercises\Models\Exercise;
use Zenith\PersonalBests\Actions\EstimatedOneRepMax;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\Models\WorkoutExercise;

class GetExerciseHistory
{
    public function ensureVisible(string $userId, string $exerciseId): void
    {
        if (! Str::isUuid($exerciseId) || ! Exercise::visibleTo($userId)->withTrashed()->whereKey($exerciseId)->exists()) {
            throw new ExerciseNotFound;
        }
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function execute(string $userId, string $exerciseId, int $perPage): LengthAwarePaginator
    {
        $this->ensureVisible($userId, $exerciseId);
        $query = $this->query($userId, $exerciseId);

        $page = $query->paginate($perPage);

        return new LengthAwarePaginator(
            $page->getCollection()->map(fn (Workout $workout) => $this->payload($workout)),
            $page->total(), $page->perPage(), $page->currentPage(), $page->getOptions(),
        );
    }

    /** @return array<string, mixed>|null */
    public function last(string $userId, string $exerciseId): ?array
    {
        $this->ensureVisible($userId, $exerciseId);
        $workout = $this->query($userId, $exerciseId)->first();

        return $workout === null ? null : $this->payload($workout);
    }

    /** @return Builder<Workout> */
    private function query(string $userId, string $exerciseId): Builder
    {
        return Workout::query()->where('user_id', $userId)->where('status', 'completed')
            ->whereHas('exercises', fn ($query) => $query->where('exercise_id', $exerciseId))
            ->with(['exercises' => fn ($query) => $query->where('exercise_id', $exerciseId), 'exercises.allSets'])
            ->orderByDesc('completed_at')->orderByDesc('id');
    }

    /** @return array<string, mixed> */
    private function payload(Workout $workout): array
    {
        $best = null;
        $bestRm = 0.0;
        // An exercise can occur in several routine slots; history combines them in document order.
        $sets = $workout->exercises->flatMap(fn (WorkoutExercise $exercise) => $exercise->mainSets());
        foreach ($sets as $set) {
            if ($set->set_type === 'W' || $set->reps <= 0 || $set->weight_kg <= 0) {
                continue;
            }
            $rm = EstimatedOneRepMax::calculate($set->weight_kg, $set->reps);
            if ($best === null || $rm > $bestRm) {
                $best = $set;
                $bestRm = $rm;
            }
        }

        return [
            'workout_id' => $workout->id, 'local_date' => $workout->local_date->toDateString(),
            'sets' => $workout->exercises->flatMap(fn (WorkoutExercise $exercise) => $exercise->setsPayload())->values()->all(),
            'volume_kg' => round($workout->exercises->sum(fn (WorkoutExercise $exercise) => $exercise->volume()), 2),
            'best_set' => $best === null ? null : ['weight_kg' => $best->weight_kg, 'reps' => $best->reps, 'estimated_1rm_kg' => $bestRm],
        ];
    }
}
