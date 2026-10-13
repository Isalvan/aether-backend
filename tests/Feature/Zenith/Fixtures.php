<?php

use Illuminate\Support\Facades\Auth;
use Platform\Identity\Models\User;
use Tests\TestCase;
use Zenith\Exercises\Models\Exercise;
use Zenith\Routines\Actions\CreateRoutine;
use Zenith\Routines\Models\Routine;

function loginZenith(TestCase $test, User $user): void
{
    $test->withCredentials()->withHeader('Origin', 'http://localhost:3000');
    $test->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    $test->withCookie(config('session.cookie'), session()->getId());
    Auth::forgetGuards();
}

/** @param array<string, mixed> $attributes */
function customZenithExercise(User $user, array $attributes = []): Exercise
{
    $exercise = new Exercise(['name' => 'Ejercicio propio', 'muscle_code' => 'chest', 'equipment_code' => 'barbell', ...$attributes]);
    $exercise->owner_user_id = $user->id;
    $exercise->normalized_name = Exercise::normalize($exercise->name);
    $exercise->save();

    return $exercise;
}

/** @return array<string, mixed> */
function zenithDocument(?string $exerciseId = null): array
{
    $exerciseId ??= Exercise::query()->where('system_key', 'bench-press')->sole()->id;

    return [
        'name' => 'Rutina de prueba', 'notes' => 'Notas de prueba',
        'slots' => [
            ['notes' => 'Primer hueco', 'options' => [$exerciseId], 'sets' => [
                ['set_type' => 'W', 'target_weight_kg' => 12.25, 'target_reps' => 8, 'target_rpe' => 4.5, 'rest_seconds' => 60],
                ['set_type' => 'F', 'set_kind' => 'dropset', 'planned_drops' => 2, 'target_weight_kg' => 20],
            ]],
            ['notes' => 'Segundo hueco', 'options' => [$exerciseId], 'sets' => [[]]],
        ],
    ];
}

/** @param array<string, mixed>|null $document */
function fixtureZenithRoutine(User $user, ?array $document = null): Routine
{
    return app(CreateRoutine::class)->execute($user, $document ?? zenithDocument());
}

/** @param array<string, mixed> $resource
 * @return array<string, mixed>
 */
function zenithReplacement(array $resource): array
{
    return [
        'name' => $resource['name'], 'notes' => $resource['notes'], 'version' => $resource['version'],
        'slots' => array_map(static fn (array $slot) => [
            'id' => $slot['id'], 'notes' => $slot['notes'],
            'options' => array_column(array_column($slot['options'], 'exercise'), 'id'),
            'sets' => $slot['sets'],
        ], $resource['slots']),
    ];
}
