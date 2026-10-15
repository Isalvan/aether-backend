<?php

namespace Zenith\Exercises\Actions;

use Illuminate\Database\Eloquent\Collection;
use Zenith\Exercises\Models\Exercise;

class ListExercises
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Exercise>
     */
    public function execute(string $userId, array $filters): Collection
    {
        $query = Exercise::visibleTo($userId);
        $scope = $filters['scope'] ?? 'all';
        if ($scope === 'system') {
            $query->whereNull('owner_user_id');
        } elseif ($scope === 'custom') {
            $query->where('owner_user_id', $userId);
        }
        $status = $filters['status'] ?? 'active';
        if ($status !== 'all') {
            $query->where('is_active', $status === 'active');
        }
        foreach (['muscle' => 'muscle_code', 'equipment' => 'equipment_code'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $query->where($column, $filters[$filter]);
            }
        }
        if (isset($filters['search'])) {
            // strpos treats %, _ and backslashes as literal substring characters.
            $query->whereRaw('strpos(normalized_name, ?) > 0', [Exercise::normalize($filters['search'])]);
        }

        return $query->orderBy('normalized_name')->orderBy('id')->get();
    }
}
