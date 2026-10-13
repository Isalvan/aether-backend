<?php

namespace Zenith\BodyWeight\Actions;

use Illuminate\Pagination\LengthAwarePaginator;
use Zenith\BodyWeight\Models\BodyWeightEntry;

class ListBodyWeight
{
    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, BodyWeightEntry>
     */
    public function execute(string $userId, array $filters): LengthAwarePaginator
    {
        $query = BodyWeightEntry::query()->where('user_id', $userId);
        if (isset($filters['from'])) {
            $query->where('log_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('log_date', '<=', $filters['to']);
        }

        return $query->orderByDesc('log_date')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 50));
    }
}
