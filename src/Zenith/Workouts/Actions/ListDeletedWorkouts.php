<?php

namespace Zenith\Workouts\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Sesiones borradas desde un instante, para la sincronización por cambios de la app. */
class ListDeletedWorkouts
{
    public const LIMIT = 1000;

    /** @return list<array{id: string, client_id: ?string, deleted_at: string}> */
    public function execute(string $userId, string $since): array
    {
        return DB::table('zenith_workout_deletions')
            ->where('user_id', $userId)
            ->where('deleted_at', '>=', CarbonImmutable::parse($since)->utc())
            ->orderBy('deleted_at')
            ->limit(self::LIMIT)
            ->get(['workout_id', 'client_id', 'deleted_at'])
            ->map(fn (object $row): array => [
                'id' => $row->workout_id,
                'client_id' => $row->client_id,
                'deleted_at' => CarbonImmutable::parse($row->deleted_at)->utc()->toIso8601ZuluString('microsecond'),
            ])
            ->all();
    }
}
