<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Models\Workout;
use Zenith\Workouts\WorkoutOperations;

uses(RefreshDatabase::class);

/** @param list<array<string, mixed>> $sets */
function mcpStrength(string $exerciseId, array $sets, string $start, string $end, string $name = 'Sesión'): array
{
    return ['name' => $name, 'started_at' => $start, 'completed_at' => $end,
        'exercises' => [['exercise_id' => $exerciseId, 'sets' => array_map(fn (array $set): array => ['set_type' => 'R', 'set_kind' => 'normal', ...$set], $sets)]]];
}

it('fusiona dos entrenamientos quedándose con la serie de más volumen', function () {
    $user = zenithUser();
    $write = mcpToken($user, 'zenith', true);
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $a = mcpJson(mcpTool($write, 'log_workout', mcpStrength($bench, [['weight_kg' => 50, 'reps' => 10], ['weight_kg' => 50, 'reps' => 8]], '2026-10-12T10:00:00Z', '2026-10-12T10:30:00Z', 'Mañana'), 'zenith'))['data'];
    $b = mcpJson(mcpTool($write, 'log_workout', mcpStrength($bench, [['weight_kg' => 60, 'reps' => 10]], '2026-10-12T10:20:00Z', '2026-10-12T11:00:00Z', 'Tarde'), 'zenith'))['data'];

    $merged = mcpJson(mcpTool($write, 'merge_workouts', ['workout_ids' => [$a['id'], $b['id']]], 'zenith'));
    expect($merged['data']['name'])->toBe('Mañana')
        ->and($merged['meta']['conflicts'])->toBe(1)
        ->and(collect($merged['data']['exercises'][0]['sets'])->pluck('weight_kg')->all())->toEqual([60, 50])
        ->and($merged['data']['started_at'])->toStartWith('2026-10-12T10:00:00')
        ->and($merged['data']['completed_at'])->toStartWith('2026-10-12T11:00:00')
        ->and(Workout::query()->where('user_id', $user->id)->count())->toBe(3);

    $again = mcpJson(mcpTool($write, 'merge_workouts', ['workout_ids' => [$a['id'], $b['id']], 'delete_originals' => true, 'name' => 'Junta'], 'zenith'));
    expect($again['meta']['deleted'])->toBe([$a['id'], $b['id']])
        ->and(Workout::query()->where('user_id', $user->id)->pluck('name')->sort()->values()->all())->toBe(['Junta', 'Mañana']);
});

it('no fusiona entrenamientos ajenos', function () {
    $user = zenithUser();
    $other = zenithUser();
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $mine = mcpJson(mcpTool(mcpToken($user, 'zenith', true), 'log_workout', mcpStrength($bench, [['weight_kg' => 50, 'reps' => 10]], '2026-10-12T10:00:00Z', '2026-10-12T10:30:00Z'), 'zenith'))['data'];
    $theirs = mcpJson(mcpTool(mcpToken($other, 'zenith', true), 'log_workout', mcpStrength($bench, [['weight_kg' => 50, 'reps' => 10]], '2026-10-12T10:00:00Z', '2026-10-12T10:30:00Z'), 'zenith'))['data'];
    $result = mcpTool(mcpToken($user, 'zenith', true), 'merge_workouts', ['workout_ids' => [$mine['id'], $theirs['id']], 'delete_originals' => true], 'zenith');
    expect($result->json('result.isError'))->toBeTrue()->and(Workout::query()->count())->toBe(2);
});

it('edita un entrenamiento por operaciones y respeta la versión', function () {
    $user = zenithUser();
    $write = mcpToken($user, 'zenith', true);
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $squat = Exercise::query()->where('system_key', '!=', 'bench-press')->whereNotNull('system_key')->orderBy('system_key')->firstOrFail()->id;
    $workout = mcpJson(mcpTool($write, 'log_workout', mcpStrength($bench, [['weight_kg' => 50, 'reps' => 10], ['weight_kg' => 50, 'reps' => 8]], '2026-10-12T10:00:00Z', '2026-10-12T10:30:00Z'), 'zenith'))['data'];

    $edited = mcpJson(mcpTool($write, 'edit_workout', ['workout' => $workout['id'], 'version' => $workout['version'], 'operations' => [
        ['op' => 'update_set', 'exercise_index' => 0, 'set_index' => 1, 'weight_kg' => 55],
        ['op' => 'add_exercise', 'exercise_id' => $squat, 'sets' => [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 80, 'reps' => 5]]],
        ['op' => 'move_exercise', 'from' => 1, 'to' => 0],
    ]], 'zenith'))['data'];
    expect(collect($edited['exercises'])->pluck('exercise_id')->all())->toBe([$squat, $bench])
        ->and($edited['exercises'][1]['sets'][1]['weight_kg'])->toEqual(55)
        ->and($edited['exercises'][1]['sets'][0]['weight_kg'])->toEqual(50)
        ->and($edited['exercises'][1]['id'])->toBe($workout['exercises'][0]['id']);

    $stale = mcpTool($write, 'edit_workout', ['workout' => $workout['id'], 'version' => $workout['version'], 'operations' => [['op' => 'remove_set', 'exercise_index' => 0, 'set_index' => 0]]], 'zenith');
    expect($stale->json('result.isError'))->toBeTrue();
    $invalid = mcpTool($write, 'edit_workout', ['workout' => $workout['id'], 'version' => $edited['version'], 'operations' => [['op' => 'remove_set', 'exercise_index' => 5, 'set_index' => 0]]], 'zenith');
    expect($invalid->json('result.isError'))->toBeTrue()->and($invalid->json('result.content.0.text'))->toContain('exercise_index');
});

it('aplica operaciones sin tocar el documento si una falla', function () {
    $workout = ['exercises' => [['id' => 'e1', 'exercise_id' => 'x', 'notes' => null, 'sets' => [['id' => 's1', 'set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 10, 'reps' => 5, 'drops' => []]]]]];
    expect(fn () => WorkoutOperations::apply($workout, [['op' => 'remove_set', 'exercise_index' => 0, 'set_index' => 3]]))->toThrow(InvalidArgumentException::class);
    $result = WorkoutOperations::apply($workout, [['op' => 'replace_exercise', 'exercise_index' => 0, 'exercise_id' => 'y']]);
    expect($result[0])->not->toHaveKey('id')->and($result[0]['exercise_id'])->toBe('y')->and($result[0]['sets'][0])->not->toHaveKey('id');
});

it('borra entrenamientos, rutinas, ejercicios propios y plantillas como el Worker', function () {
    $user = zenithUser();
    $read = mcpToken($user, 'zenith');
    $write = mcpToken($user, 'zenith', true);
    expect(collect(mcpCall($read, 'tools/list', application: 'zenith')->json('result.tools'))->pluck('name'))
        ->not->toContain('delete_workout', 'delete_routine', 'delete_exercise', 'delete_plan_template');

    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $workout = mcpJson(mcpTool($write, 'log_workout', mcpStrength($bench, [['weight_kg' => 50, 'reps' => 10]], '2026-10-12T10:00:00Z', '2026-10-12T10:30:00Z'), 'zenith'))['data'];
    expect(mcpTool($write, 'delete_workout', ['workout' => $workout['id']], 'zenith')->json('result.isError'))->toBeFalse()
        ->and(Workout::query()->whereKey($workout['id'])->exists())->toBeFalse();

    $exercise = mcpJson(mcpTool($write, 'create_exercise', ['name' => 'Press raro', 'muscle_code' => Exercise::query()->whereNotNull('system_key')->value('muscle_code'), 'equipment_code' => Exercise::query()->whereNotNull('system_key')->value('equipment_code')], 'zenith'))['data'];
    expect(mcpTool($write, 'delete_exercise', ['exercise' => $exercise['id']], 'zenith')->json('result.isError'))->toBeFalse();

    $routine = mcpJson(mcpTool($write, 'create_routine', ['name' => 'Empuje', 'slots' => [['options' => [$bench], 'sets' => [['set_type' => 'R']]]]], 'zenith'))['data'];
    expect(mcpTool($write, 'delete_routine', ['routine' => $routine['id']], 'zenith')->json('result.isError'))->toBeFalse();

    $template = mcpJson(mcpTool($write, 'create_plan_template', ['name' => 'Base', 'weeks_count' => 1, 'weeks' => [[null, null, null, null, null, null, null]]], 'zenith'))['data'];
    expect(mcpTool($write, 'delete_plan_template', ['template' => $template['id']], 'zenith')->json('result.isError'))->toBeFalse();
});

it('ofrece el prompt disenar_mesociclo del Worker', function () {
    $token = mcpToken(zenithUser(), 'zenith');
    expect(collect(mcpCall($token, 'prompts/list', application: 'zenith')->assertOk()->json('result.prompts'))->pluck('name'))->toContain('disenar_mesociclo');
    $prompt = mcpCall($token, 'prompts/get', ['name' => 'disenar_mesociclo'], 'zenith')->assertOk();
    expect($prompt->json('result.messages.0.role'))->toBe('user')
        ->and($prompt->json('result.messages.0.content.text'))->toContain('update_weekly_plan');
});
