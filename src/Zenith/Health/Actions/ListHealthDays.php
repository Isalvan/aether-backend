<?php

namespace Zenith\Health\Actions;

use Illuminate\Pagination\LengthAwarePaginator;
use Zenith\Health\Models\HealthDay;

class ListHealthDays
{
    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, HealthDay>
     */
    public function execute(string $userId, array $filters): LengthAwarePaginator
    {
        $query = HealthDay::query()->where('user_id', $userId);
        if (isset($filters['from'])) {
            $query->where('day', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('day', '<=', $filters['to']);
        }

        return $query->orderByDesc('day')->paginate((int) ($filters['per_page'] ?? 90));
    }
}
