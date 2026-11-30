<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Zenith\Exercises\Models\Exercise;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Routines\Models\Routine;

uses(RefreshDatabase::class);

it('crea rutinas, ejercicios propios y el plan semanal de Zenith', function () {
    $user = zenithUser();
    $write = mcpToken($user, 'zenith', true);
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $exercise = mcpJson(mcpTool($write, 'create_exercise', ['name' => 'Press en máquina', 'muscle_code' => 'chest', 'equipment_code' => 'machine'], 'zenith'))['data'];
    $routine = mcpJson(mcpTool($write, 'create_routine', [
        'name' => 'Empuje', 'slots' => [['options' => [$bench, $exercise['id']], 'sets' => [['set_type' => 'R', 'target_reps' => 8]]]],
    ], 'zenith'))['data'];
    expect(Routine::query()->where('user_id', $user->id)->count())->toBe(1);

    // El plan se envía como listas de 7 días y la herramienta lo convierte en el objeto que espera la API.
    $plan = mcpJson(mcpTool($write, 'update_weekly_plan', [
        'weeks_count' => 1, 'weeks' => [[null, $routine['id'], null, $routine['id'], null, null, null]],
    ], 'zenith'))['data'];
    expect($plan['weeks'][0]['1']['id'])->toBe($routine['id'])->and($plan['weeks'][0]['2'])->toBeNull();

    $template = mcpJson(mcpTool($write, 'save_plan_as_template', ['name' => 'Base'], 'zenith'))['data'];
    mcpJson(mcpTool($write, 'update_weekly_plan', ['weeks_count' => 1, 'weeks' => [[]]], 'zenith'));
    $applied = mcpJson(mcpTool($write, 'apply_plan_template', ['template' => $template['id']], 'zenith'))['data'];
    expect($applied['weeks'][0]['3']['id'])->toBe($routine['id'])
        ->and(TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'active')->count())->toBe(1);

    $archived = mcpJson(mcpTool($write, 'set_routine_active', ['routine' => $routine['id'], 'is_active' => false], 'zenith'))['data'];
    expect($archived['is_active'])->toBeFalse();
});
