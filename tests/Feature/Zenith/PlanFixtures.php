<?php

require_once __DIR__.'/WorkoutFixtures.php';

/** @return array<string, mixed> */
function planDocument(?string $routineId = null): array
{
    return ['weeks_count' => 2, 'start_date' => '2026-10-12', 'manual_active_week' => null,
        'weeks' => [(object) ['1' => $routineId, '3' => $routineId], (object) ['0' => $routineId, '6' => $routineId]]];
}
