<?php

namespace Zenith\Streak\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Platform\Accounts\Models\UserPreference;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Streak\Models\StreakProtection;

class ListProtections
{
    /** @param array<string, mixed> $filters
     * @return Collection<int, StreakProtection>
     */
    public function execute(string $userId, array $filters): Collection
    {
        $today = CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->toDateString();
        $to = CarbonImmutable::parse($filters['to'] ?? $today, 'UTC');
        $from = CarbonImmutable::parse($filters['from'] ?? $to->subDays(89)->toDateString(), 'UTC');
        if ($to->lt($from) || $from->diffInDays($to) > 399) {
            throw ZenithException::invalid('to', 'El rango debe estar ordenado y contener como máximo 400 días.');
        }

        return StreakProtection::query()->where('user_id', $userId)->whereBetween('protected_date', [$from->toDateString(), $to->toDateString()])->orderByDesc('protected_date')->get();
    }
}
