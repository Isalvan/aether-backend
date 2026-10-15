<?php

namespace Zenith\BodyWeight\Actions;

use Carbon\CarbonImmutable;
use Platform\Accounts\Models\UserPreference;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Settings\Actions\GetSettings;

class GetBodyWeightSummary
{
    public function __construct(private GetSettings $settings) {}

    /** @return array<string, mixed> */
    public function execute(string $userId): array
    {
        $query = BodyWeightEntry::query()->where('user_id', $userId);
        $statistics = (clone $query)->selectRaw('count(*) as count, min(weight_kg) as min_kg, max(weight_kg) as max_kg')->toBase()->first();
        $last = (clone $query)->orderByDesc('log_date')->limit(2)->get();
        $latest = $last->get(0);
        $previous = $last->get(1);
        $result = [
            'count' => (int) $statistics->count,
            'latest' => $latest?->payload(), 'previous' => $previous?->payload(),
            'delta_kg' => $previous === null ? null : round($latest->weight_kg - $previous->weight_kg, 2),
            'days_since_latest' => null, 'average_7d_kg' => null, 'month_first' => null, 'month_delta_kg' => null,
            'min_kg' => $statistics->min_kg === null ? null : (float) $statistics->min_kg,
            'max_kg' => $statistics->max_kg === null ? null : (float) $statistics->max_kg,
            'target_weight_kg' => $this->settings->execute($userId)->target_weight_kg,
        ];
        if ($latest === null) {
            return $result;
        }
        $timezone = UserPreference::forUser($userId)->timezone;
        $date = CarbonImmutable::parse($latest->log_date->toDateString(), $timezone);
        // Compare calendar dates in UTC so DST changes cannot turn a whole day into a fraction.
        $today = CarbonImmutable::now($timezone)->toDateString();
        $result['days_since_latest'] = (int) CarbonImmutable::parse($date->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($today, 'UTC'));
        $average = (clone $query)->whereBetween('log_date', [$date->subDays(6)->toDateString(), $date->toDateString()])->avg('weight_kg');
        $result['average_7d_kg'] = $average === null ? null : round((float) $average, 2);
        $monthFirst = (clone $query)->whereBetween('log_date', [$date->startOfMonth()->toDateString(), $date->toDateString()])->orderBy('log_date')->first();
        $result['month_first'] = $monthFirst?->payload();
        if ($monthFirst !== null && $monthFirst->id !== $latest->id) {
            $result['month_delta_kg'] = round($latest->weight_kg - $monthFirst->weight_kg, 2);
        }

        return $result;
    }
}
