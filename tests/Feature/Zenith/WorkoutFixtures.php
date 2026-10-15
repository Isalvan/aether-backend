<?php

use Platform\Identity\Models\User;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Actions\LogWorkout;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/Fixtures.php';

/** @param list<array<string, mixed>>|null $sets
 * @return array<string, mixed>
 */
function workoutDocument(?string $exerciseId = null, ?array $sets = null): array
{
    $exerciseId ??= Exercise::query()->where('system_key', 'bench-press')->sole()->id;

    return [
        'name' => 'Sesión de prueba', 'notes' => 'Nota de prueba',
        'started_at' => '2026-10-12T10:00:00Z', 'completed_at' => '2026-10-12T11:00:00Z',
        'exercises' => [['exercise_id' => $exerciseId, 'notes' => 'Ejercicio de prueba', 'sets' => $sets ?? [
            ['set_type' => 'W', 'set_kind' => 'normal', 'weight_kg' => 10, 'reps' => 10],
            ['set_type' => 'R', 'set_kind' => 'dropset', 'weight_kg' => 50, 'reps' => 5, 'rpe' => 8.5, 'target_rpe' => 9, 'drops' => [
                ['weight_kg' => 40, 'reps' => 5, 'rpe' => 9], ['weight_kg' => 30, 'reps' => 10], [],
            ]],
            ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 70, 'reps' => null],
        ]]],
    ];
}

/** @param array<string, mixed>|null $document */
function fixtureWorkout(User $user, ?array $document = null): Workout
{
    return app(LogWorkout::class)->execute($user, $document ?? workoutDocument());
}

/** @param array<string, mixed> $resource
 * @return array<string, mixed>
 */
function workoutReplacement(array $resource): array
{
    return ['name' => $resource['name'], 'notes' => $resource['notes'], 'version' => $resource['version'], 'started_at' => $resource['started_at'], 'exercises' => $resource['exercises']];
}
