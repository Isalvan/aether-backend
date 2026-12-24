<?php

namespace Zenith\Health\Series;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Lectura de las series por minuto, agrupadas en tramos de N minutos. */
class HealthSeries
{
    /**
     * @return list<array{t: string, value: float, min: float|null, max: float|null, samples: int}>
     */
    public function read(string $userId, string $metric, CarbonInterface $from, CarbonInterface $to, int $bucketMinutes = 1): array
    {
        $value = Metric::summed($metric) ? 'sum(value)' : 'sum(value * samples) / sum(samples)';
        $rows = DB::table('zenith_health_minutes')
            ->where('user_id', $userId)->where('metric', $metric)
            ->where('minute', '>=', $from->copy()->utc())->where('minute', '<', $to->copy()->utc())
            ->selectRaw("date_bin(make_interval(mins => ?), minute, timestamptz '2000-01-01T00:00:00Z') as t", [$bucketMinutes])
            ->selectRaw("$value as value, min(coalesce(min, value)) as min, max(coalesce(max, value)) as max, sum(samples) as samples")
            ->groupBy('t')->orderBy('t')->get();

        return $rows->map(fn (object $r): array => [
            't' => Carbon::parse($r->t)->utc()->toISOString(),
            'value' => round((float) $r->value, 2),
            'min' => Metric::summed($metric) ? null : round((float) $r->min, 2),
            'max' => Metric::summed($metric) ? null : round((float) $r->max, 2),
            'samples' => (int) $r->samples,
        ])->all();
    }

    /**
     * @return list<array{start: string, end: string, stage: string}>
     */
    public function stages(string $userId, CarbonInterface $from, CarbonInterface $to): array
    {
        return DB::table('zenith_health_sleep_stages')->where('user_id', $userId)
            ->where('end', '>', $from->copy()->utc())->where('start', '<', $to->copy()->utc())
            ->orderBy('start')->get()
            ->map(fn (object $r): array => ['start' => Carbon::parse($r->start)->utc()->toISOString(),
                'end' => Carbon::parse($r->end)->utc()->toISOString(), 'stage' => (string) $r->stage])->all();
    }
}
