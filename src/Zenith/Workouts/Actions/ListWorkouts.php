<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Zenith\Workouts\Models\Workout;

class ListWorkouts
{
    public function __construct(private WorkoutAggregates $aggregates) {}

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function execute(string $userId, array $filters): LengthAwarePaginator
    {
        $query = Workout::query()->where('user_id', $userId)->where('status', 'completed')->with('cardio');
        foreach (['session_type', 'routine_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('local_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('local_date', '<=', $filters['to']);
        }
        if (isset($filters['exercise_id'])) {
            $query->whereHas('exercises', fn ($query) => $query->where('exercise_id', $filters['exercise_id']));
        }
        $page = $query->orderByDesc('completed_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20));
        $aggregates = $this->aggregates->execute($page->getCollection()->pluck('id')->all());

        return new LengthAwarePaginator(
            $page->getCollection()->map(fn (Workout $workout) => $workout->payload(Arr::only($aggregates[$workout->id] ?? WorkoutAggregates::EMPTY, array_keys(WorkoutAggregates::EMPTY)))),
            $page->total(), $page->perPage(), $page->currentPage(), $page->getOptions(),
        );
    }
}
