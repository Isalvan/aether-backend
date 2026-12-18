<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Platform\Realtime\Events\ResourceChanged;
use Zenith\Health\Actions\PutHealthDays;
use Zenith\Health\Series\PutHealthMinutes;
use Zenith\Health\Series\PutSleepStages;
use Zenith\Workouts\Models\Workout;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->user = zenithUser();
    $this->write = mcpToken($this->user, 'zenith', true);
    $this->read = mcpToken($this->user, 'zenith');
});

/** Llama a la herramienta de Zenith; devuelve [texto, structuredContent] o falla con el texto del error. */
function zenithCall(string $token, string $name, array $arguments = []): array
{
    $response = mcpTool($token, $name, $arguments, 'zenith');
    expect($response->json('error'))->toBeNull();
    if ($response->json('result.isError') === true) {
        throw new RuntimeException($name.': '.$response->json('result.content.0.text'));
    }

    return [$response->json('result.content.0.text'), $response->json('result.structuredContent')];
}

function benchWorkout(array $changes = []): array
{
    return ['name' => 'Pecho', 'date' => '2026-11-19', 'startTime' => '18:00', 'endTime' => '19:00', 'exercises' => [
        ['exerciseId' => 'bench-press', 'sets' => [['weight' => 60, 'reps' => 8, 'rpe' => 8], ['weight' => 62.5, 'reps' => 6, 'setType' => 'F']]],
        ['name' => 'Press Landmine', 'muscle' => 'PECHO', 'type' => 'BARRA', 'sets' => [['weight' => 20, 'reps' => 12, 'setKind' => 'dropset', 'drops' => [['weight' => 10, 'reps' => 8]]]]],
    ], ...$changes];
}

it('publica las 32 herramientas y el prompt del Worker de Zenith, más las de Salud', function () {
    $contracts = json_decode(file_get_contents(resource_path('mcp/zenith-worker-tools.json')), true);
    $tools = collect(mcpCall($this->write, 'tools/list', [], 'zenith')->json('result.tools'));
    expect($tools->pluck('name')->all())->toBe(array_column($contracts['tools'], 'name'));
    $log = collect($contracts['tools'])->firstWhere('name', 'log_workout');
    expect($tools->firstWhere('name', 'log_workout')['inputSchema'])->toEqual($log['inputSchema'])
        ->and($tools->firstWhere('name', 'log_workout')['description'])->toBe($log['description']);
    expect(collect(mcpCall($this->read, 'tools/list', [], 'zenith')->json('result.tools'))->pluck('name'))
        ->toContain('get_fitness_history', 'get_weekly_plan')->not->toContain('log_workout', 'delete_routine');
    $prompt = mcpCall($this->read, 'prompts/get', ['name' => 'disenar_mesociclo'], 'zenith')->json('result.messages.0.content.text');
    expect($prompt)->toContain('get_muscle_volume (4 semanas)')->toContain('weeksCount, startDate y manualActiveWeek');
});

it('registra, lee, edita por operaciones y borra entrenos con la forma del Worker', function () {
    [$text, $logged] = zenithCall($this->write, 'log_workout', [...benchWorkout(), 'requestId' => 'peticion-0001']);
    expect($text)->toBe('Entreno guardado: <user_data>Pecho</user_data>; fecha <user_data>'.$logged['workout']['date'].'</user_data>; 2 ejercicios.')
        ->and($logged['idempotentReplay'])->toBeFalse()
        ->and($logged['workout']['startTime'])->toBe('18:00')->and($logged['workout']['endTime'])->toBe('19:00')
        ->and($logged['workout']['exercises'][0]['exerciseId'])->toBe('bench-press')
        ->and($logged['workout']['exercises'][1]['name'])->toBe('PRESS LANDMINE')
        ->and($logged['workout']['exercises'][1]['sets'][0]['drops'][0]['weight'])->toEqual(10);
    // Reintento con el mismo requestId: no duplica.
    [, $replay] = zenithCall($this->write, 'log_workout', [...benchWorkout(), 'requestId' => 'peticion-0001']);
    expect($replay['idempotentReplay'])->toBeTrue()->and(Workout::query()->count())->toBe(1);

    [$history, $structured] = zenithCall($this->read, 'get_fitness_history', ['startDate' => '2026-11-01']);
    $id = $logged['workout']['id'];
    expect($structured['workouts'][0]['id'])->toBe($id)->and($structured['hasMore'])->toBeFalse()
        ->and($history)->toContain('# 🚀 ZenithFit Workout History')->toContain('- **workoutId:** `'.$id.'`')
        ->toContain('- [exerciseIndex 0] **<user_data>PRESS DE BANCA</user_data>** (PECHO | BARRA):')
        ->toContain('  - Serie 2 [setIndex 1] [Fallo]: 62.5kg x 6')
        ->toContain('    ↳ D1 [dropIndex 0]: 10kg x 8')
        ->toContain('**Volumen de la sesión:** 1175kg');

    [, $updated] = zenithCall($this->write, 'update_workout', ['workoutId' => $id, 'expectedUpdatedAt' => $structured['workouts'][0]['updatedAt'], 'operations' => [
        ['op' => 'update_set', 'exerciseIndex' => 0, 'setIndex' => 0, 'weight' => 65],
        ['op' => 'add_set', 'exerciseIndex' => 0, 'set' => ['weight' => 50, 'reps' => 10, 'setType' => 'W'], 'position' => 0],
    ]]);
    expect(array_column($updated['workout']['exercises'][0]['sets'], 'weight'))->toEqual([50, 65, 62.5])
        ->and($updated['workout']['exercises'][1]['sets'][0]['drops'])->toHaveCount(1);
    // Versión antigua: 409 del Worker.
    $stale = mcpTool($this->write, 'update_workout', ['workoutId' => $id, 'expectedUpdatedAt' => '2020-01-01T00:00:00Z', 'name' => 'Otro'], 'zenith');
    expect($stale->json('result.isError'))->toBeTrue()->and($stale->json('result.content.0.text'))->toContain('El entreno ha cambiado');
    // Una operación inválida no toca nada.
    expect(mcpTool($this->write, 'update_workout', ['workoutId' => $id, 'operations' => [['op' => 'remove_set', 'exerciseIndex' => 0, 'setIndex' => 9]]], 'zenith')->json('result.content.0.text'))
        ->toBe('Operación 0: setIndex fuera de rango.');

    [$deletedText] = zenithCall($this->write, 'delete_workout', ['workoutId' => $id]);
    expect($deletedText)->toStartWith('Entreno borrado:')->and(Workout::query()->whereKey($id)->exists())->toBeFalse();
});

it('registra y edita cardio con los tipos de la app', function () {
    [, $logged] = zenithCall($this->write, 'log_workout', ['sessionType' => 'cardio', 'name' => 'Carrera', 'date' => '2026-11-19', 'startTime' => '07:30',
        'cardioStats' => ['type' => 'Correr', 'duration' => 30, 'distance' => 5.2, 'heartRate' => 150]]);
    expect($logged['workout']['cardioStats'])->toMatchArray(['type' => 'Correr', 'duration' => 30, 'distance' => 5.2, 'heartRate' => 150]);
    [, $updated] = zenithCall($this->write, 'update_workout', ['workoutId' => $logged['workout']['id'], 'cardioStats' => ['duration' => 35]]);
    expect($updated['workout']['cardioStats']['duration'])->toBe(35)->and($updated['workout']['cardioStats']['distance'])->toEqual(5.2);
    [$history] = zenithCall($this->read, 'get_fitness_history');
    expect($history)->toContain('### 🏃 2026-11-19 - Cardio: <user_data>Carrera</user_data>')->toContain('- **Detalles:** 35 min | 5.2 km | 150 bpm');
});

it('gestiona rutinas, ejercicios propios y el catálogo', function () {
    [$created, $exercise] = zenithCall($this->write, 'create_custom_exercise', ['name' => 'Remo Kroc Prueba', 'muscle' => 'ESPALDA', 'type' => 'BARRA', 'requestId' => 'ejercicio-01']);
    expect($created)->toStartWith('Ejercicio creado: <user_data>REMO KROC PRUEBA</user_data>')->and($exercise['exercise']['exerciseDocId'])->toBeString();
    expect(mcpTool($this->write, 'create_custom_exercise', ['name' => 'remo  kroc prueba', 'muscle' => 'ESPALDA', 'type' => 'BARRA'], 'zenith')->json('result.content.0.text'))
        ->toBe('Ya existe un ejercicio con ese nombre.');
    expect(mcpTool($this->write, 'update_custom_exercise', ['exerciseDocId' => 'bench-press', 'name' => 'X'], 'zenith')->json('result.content.0.text'))->toContain('Los ejercicios base no se pueden editar');
    zenithCall($this->write, 'update_custom_exercise', ['exerciseDocId' => $exercise['exercise']['exerciseDocId'], 'type' => 'MANCUERNA']);
    [$catalog, $found] = zenithCall($this->read, 'get_exercise_catalog', ['search' => 'kroc prueba']);
    expect($found['total'])->toBe(1)->and($catalog)->toContain('[Personalizado]; exerciseDocId: <user_data>'.$exercise['exercise']['exerciseDocId'].'</user_data>')
        ->and($found['exercises'][0]['type'])->toBe('MANCUERNA');
    expect(zenithCall($this->read, 'get_exercise_catalog', ['category' => 'pecho'])[1]['exercises'][0]['muscle'])->toBe('PECHO');

    [$text, $routine] = zenithCall($this->write, 'create_routine', ['requestId' => 'rutina-0001', 'name' => 'Torso', 'exercises' => [
        ['exerciseId' => 'bench-press', 'name' => 'PRESS DE BANCA', 'alternatives' => [['exerciseId' => 'flat-db-press', 'name' => 'PRESS PLANO MANCUERNAS']],
            'sets' => [['reps' => '8-10', 'targetRpe' => 8], ['reps' => 8, 'setKind' => 'dropset', 'drops' => [['reps' => 6]]]]],
        ['name' => 'REMO KROC PRUEBA', 'muscle' => 'ESPALDA', 'type' => 'MANCUERNA', 'sets' => [['reps' => 12]]],
    ]]);
    $id = $routine['routine']['id'];
    expect($text)->toBe("✅ Rutina '<user_data>Torso</user_data>' creada exitosamente con ID [".$id.'] y 2 ejercicios.');
    expect(zenithCall($this->write, 'create_routine', ['requestId' => 'rutina-0001', 'name' => 'Torso', 'exercises' => []])[1]['idempotentReplay'])->toBeTrue();
    [$list, $routines] = zenithCall($this->read, 'get_routines');
    expect($routines['total'])->toBe(1)->and($routines['routines'][0]['exercises'][0]['sets'][0]['reps'])->toBe('8-10')
        ->and($list)->toContain('## ID: '.$id.' | <user_data>Torso</user_data>')->toContain('(+1 alternativa):')
        ->toContain('  - Serie 1 [Normal, R]: Principal 8-10 reps @RPE8')->toContain('  - Serie 2 [Dropset (2 entradas), R]: Principal 8 reps ')->toContain('    ↳ D1: 6 reps ');

    [$updatedText] = zenithCall($this->write, 'update_routine', ['routineId' => $id, 'expectedUpdatedAt' => $routines['routines'][0]['updatedAt'], 'name' => 'Torso A',
        'exercises' => [['exerciseId' => 'bench-press', 'name' => 'PRESS DE BANCA', 'sets' => [['reps' => 5]]]]]);
    expect($updatedText)->toBe("✅ Rutina '<user_data>Torso A</user_data>' (".$id.') actualizada con éxito.');
    [$deleted] = zenithCall($this->write, 'delete_routine', ['routineId' => $id]);
    expect($deleted)->toStartWith('Rutina borrada: <user_data>Torso A</user_data>');
    zenithCall($this->write, 'delete_custom_exercise', ['exerciseDocId' => $exercise['exercise']['exerciseDocId']]);
});

it('lee y cambia el plan semanal y sus plantillas', function () {
    [, $routine] = zenithCall($this->write, 'create_routine', ['name' => 'Pierna', 'exercises' => [['exerciseId' => 'bench-press', 'name' => 'PRESS DE BANCA', 'sets' => [['reps' => 5]]]]]);
    $id = $routine['routine']['id'];
    [$text, $plan] = zenithCall($this->write, 'update_weekly_plan', ['weeksCount' => 2, 'weeks' => ['0' => ['1' => $id], '1' => ['3' => $id, 'deload' => true]], 'startDate' => '2026-11-16']);
    expect($text)->toStartWith('Plan actualizado; ')->and($plan['plan']['weeksCount'])->toBe(2);
    [$read, $current] = zenithCall($this->read, 'get_weekly_plan');
    $effective = $current['plan']['pendingPlan']['plan'] ?? $current['plan'];
    expect($effective['weeks']['1']['deload'] ?? null)->toBeTrue()->and($effective['weeks']['0']['1'])->toBe($id);
    expect($read)->toContain('Plantillas:');

    [$saved, $template] = zenithCall($this->write, 'save_weekly_template', ['name' => 'Bloque A', 'requestId' => 'plantilla-01']);
    expect($saved)->toStartWith('Plantilla guardada: <user_data>Bloque A</user_data>');
    expect(zenithCall($this->write, 'save_weekly_template', ['name' => 'Bloque A', 'requestId' => 'plantilla-01'])[1]['idempotentReplay'])->toBeTrue();
    [$applied] = zenithCall($this->write, 'apply_weekly_template', ['templateId' => $template['template']['id']]);
    expect($applied)->toStartWith('Plantilla aplicada: <user_data>Bloque A</user_data>');
    [$deleted] = zenithCall($this->write, 'delete_weekly_template', ['templateId' => $template['template']['id']]);
    expect($deleted)->toContain('El plan activo se conserva.');
});

it('registra peso, perfil y protecciones de racha', function () {
    [$logged, $weight] = zenithCall($this->write, 'log_weight', ['weight' => 80.46, 'note' => 'En ayunas']);
    expect($logged)->toStartWith('Peso registrado.')->and($weight['document']['weight'])->toEqual(80.5)->and($weight['document']['date'])->toBe('2026-11-20');
    expect(mcpTool($this->write, 'log_weight', ['weight' => 80, 'date' => '2026-12-01'], 'zenith')->json('result.content.0.text'))->toBe('No se admiten pesajes futuros.');
    zenithCall($this->write, 'update_weight_entry', ['date' => '2026-11-20', 'note' => 'Tras entrenar']);
    [$history, $entries] = zenithCall($this->read, 'get_weight_history');
    expect($entries['entries'][0]['note'])->toBe('Tras entrenar')->and($entries['entries'][0]['weight'])->toEqual(80.5)->and($history)->toContain(': 80.5 kg - "<user_data>Tras entrenar</user_data>"');

    expect(mcpTool($this->write, 'update_user_profile', ['availableDays' => [1, 3]], 'zenith')->json('result.content.0.text'))->toBe('Envía weeklyTarget igual a la longitud de availableDays.');
    zenithCall($this->write, 'update_user_profile', ['availableDays' => [1, 3, 5], 'weeklyTarget' => 3, 'goal' => 'Fuerza', 'height' => 180, 'injuries' => 'Hombro']);
    [$profile, $data] = zenithCall($this->read, 'get_user_profile');
    expect($data['profile']['goal'])->toBe('Fuerza')->and($profile)->toContain('- **Peso Actual (Báscula):** 80.5 kg (registrado: 2026-11-20)')
        ->toContain('- **Días disponibles para entrenar:** Lunes, Miércoles, Viernes')->toContain('- **Lesiones / Molestias:** <user_data>Hombro</user_data>');

    [$range, $created] = zenithCall($this->write, 'add_streak_protection', ['date' => '2026-11-16', 'endDate' => '2026-11-18', 'reason' => 'injury', 'zone' => 'Rodilla']);
    expect($range)->toBe('Protecciones creadas para todo el rango.')->and($created['count'])->toBe(3);
    expect(mcpTool($this->write, 'add_streak_protection', ['date' => '2026-11-17', 'reason' => 'sick'], 'zenith')->json('result.isError'))->toBeTrue()
        ->and(mcpTool($this->write, 'add_streak_protection', ['date' => '2026-11-19', 'reason' => 'sick', 'zone' => 'Rodilla'], 'zenith')->json('result.content.0.text'))->toBe('zone solo se admite para injury.');
    zenithCall($this->write, 'update_streak_protection', ['date' => '2026-11-16', 'reason' => 'sick', 'notes' => 'Gripe']);
    [$streak, $protections] = zenithCall($this->read, 'get_streak_protections');
    expect($protections['protections'])->toHaveCount(3)->and($streak)->toContain('- **2026-11-16** [sick]: <user_data>Gripe</user_data>');
    [$deleted] = zenithCall($this->write, 'delete_streak_protection', ['date' => '2026-11-18']);
    expect($deleted)->toStartWith('Documento borrado (copia completa).');
    zenithCall($this->write, 'delete_weight_entry', ['date' => '2026-11-20']);
});

it('calcula récords, volumen por músculo, series y logros sobre el historial', function () {
    zenithCall($this->write, 'log_workout', benchWorkout());
    zenithCall($this->write, 'log_workout', benchWorkout(['name' => 'Pecho 2', 'date' => '2026-11-12', 'exercises' => [['exerciseId' => 'bench-press', 'sets' => [['weight' => 70, 'reps' => 3]]]]]));
    [$text, $records] = zenithCall($this->read, 'get_personal_records', ['exercise' => 'bench-press']);
    expect($text)->toStartWith('Récords de todo el historial.')->and($records['records'][0]['maxWeight'])->toEqual(70)
        ->and($records['records'][0]['max1RM'])->toEqual(74.5)->and($records['workoutsScanned'])->toBe(2);
    [, $volume] = zenithCall($this->read, 'get_muscle_volume', ['weeks' => 2]);
    expect($volume['weeks'][1]['partial'])->toBeTrue()->and($volume['weeks'][1]['muscles']['PECHO']['effectiveSets'])->toBe(3)
        ->and($volume['weeks'][0]['muscles']['PECHO']['volume'])->toEqual(210);
    [, $sets] = zenithCall($this->read, 'find_sets', ['exercise' => 'press de banca', 'minWeight' => 61, 'limit' => 1]);
    expect($sets['sets'][0]['weight'])->toEqual(62.5)->and($sets['hasMore'])->toBeTrue();
    expect(zenithCall($this->read, 'find_sets', ['exercise' => 'press de banca', 'minWeight' => 61, 'cursor' => $sets['nextCursor']])[1]['sets'][0]['weight'])->toEqual(70);
    [, $achievements] = zenithCall($this->read, 'get_achievements');
    expect(collect($achievements['achievements'])->firstWhere('id', 'bench')['unlocked'])->toBeTrue()->and($achievements['achievements'])->toHaveCount(33)
        ->and($achievements['skillTree'])->toHaveCount(10);
});

it('fusiona dos entrenos como el modal de la app', function () {
    [, $a] = zenithCall($this->write, 'log_workout', benchWorkout(['notes' => 'Primera']));
    [, $b] = zenithCall($this->write, 'log_workout', benchWorkout(['name' => 'Tarde', 'startTime' => '20:00', 'endTime' => '20:30', 'notes' => 'Segunda',
        'exercises' => [['exerciseId' => 'bench-press', 'sets' => [['weight' => 80, 'reps' => 5]]]]]));
    [$text, $merged] = zenithCall($this->write, 'merge_workouts', ['workoutIds' => [$a['workout']['id'], $b['workout']['id']], 'requestId' => 'fusion-0001']);
    expect($text)->toStartWith('Entreno fusionado: <user_data>Pecho + Tarde</user_data>')
        ->and($merged['workout']['notes'])->toBe('Primera | Segunda')
        ->and($merged['workout']['startTime'])->toBe('18:00')->and($merged['workout']['endTime'])->toBe('20:30')
        ->and($merged['workout']['exercises'][0]['sets'][0]['weight'])->toEqual(60)
        ->and(Workout::query()->count())->toBe(3);
    expect(zenithCall($this->write, 'merge_workouts', ['workoutIds' => [$a['workout']['id'], $b['workout']['id']], 'requestId' => 'fusion-0001'])[1]['idempotentReplay'])->toBeTrue();
});

it('avisa a la aplicación abierta cuando una herramienta escribe, no al leer ni si falla', function () {
    Event::fake([ResourceChanged::class]);
    zenithCall($this->write, 'get_weekly_plan');
    expect(mcpTool($this->write, 'add_streak_protection', ['date' => '2026-11-18', 'reason' => 'sick', 'zone' => 'Rodilla'], 'zenith')->json('result.isError'))->toBeTrue();
    Event::assertNotDispatched(ResourceChanged::class);
    zenithCall($this->write, 'log_weight', ['weight' => 80]);
    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->app === 'zenith' && $event->resource === '*');
});

it('devuelve los datos de Salud sincronizados desde Health Connect', function () {
    app(PutHealthDays::class)->execute($this->user, [
        ['date' => '2026-11-18', 'steps' => 8500, 'distance_km' => 6.2, 'heart_rate' => ['avg' => 72, 'min' => 51, 'max' => 140], 'resting_heart_rate' => 55,
            'sleep' => ['minutes' => 452, 'deep_minutes' => 80, 'rem_minutes' => 95]],
        ['date' => '2026-11-19', 'steps' => 12000],
    ]);

    [$text, $structured] = zenithCall($this->read, 'get_health_data', ['startDate' => '2026-11-18', 'endDate' => '2026-11-18']);
    expect($structured['count'])->toBe(1)
        ->and($structured['days'][0]['date'])->toBe('2026-11-18')
        ->and($structured['days'][0]['restingHeartRate'])->toBe(55)
        ->and($structured['days'][0]['sleep']['minutes'])->toBe(452)
        ->and($text)->toContain('# ❤️ Datos de Salud (1 días)')
        ->toContain('Pasos: 8500')->toContain('Sueño: 7h 32m (profundo 1h 20m, REM 1h 35m)')->toContain('Pulso medio: 72 lpm (51–140)');

    [, $all] = zenithCall($this->read, 'get_health_data');
    expect(array_column($all['days'], 'date'))->toBe(['2026-11-19', '2026-11-18']);

    expect(mcpTool($this->read, 'get_health_data', ['startDate' => '19-11-2026'], 'zenith')->json('result.isError'))->toBeTrue();
});

it('cruza los entrenos con el pulso por minuto y da la serie intradía', function () {
    [, $logged] = zenithCall($this->write, 'log_workout', [...benchWorkout(), 'requestId' => 'peticion-salud1']);
    $id = $logged['workout']['id'];
    $workout = Workout::query()->findOrFail($id);
    $points = [];
    for ($t = CarbonImmutable::parse($workout->started_at)->startOfMinute(); $t < $workout->completed_at; $t = $t->addMinute()) {
        $points[] = [$t->toIso8601ZuluString(), 120];
    }
    app(PutHealthMinutes::class)->execute($this->user, [['metric' => 'heart_rate', 'points' => $points]]);
    app(PutSleepStages::class)->execute($this->user, '2026-11-18T20:00:00Z', '2026-11-19T12:00:00Z', [
        ['start' => '2026-11-18T23:00:00Z', 'end' => '2026-11-19T01:00:00Z', 'stage' => 'deep'],
    ]);

    [$text, $structured] = zenithCall($this->read, 'get_workout_health_data', ['workoutId' => $id]);
    expect($structured['count'])->toBe(1)->and($structured['workouts'][0]['heart_rate']['avg'])->toBe(120)
        ->and($text)->toContain('# 💓 Entrenos con datos de salud (1 entrenos)')->toContain('- **workoutId:** `'.$id.'`')
        ->toContain('- **Pulso:** media 120 · mín 120 · máx 120 lpm');

    [$timeline, $series] = zenithCall($this->read, 'get_health_timeline', ['date' => '2026-11-19', 'bucketMinutes' => 60]);
    expect($series['series']['heart_rate'])->toHaveCount(1)->and($series['series']['heart_rate'][0]['value'])->toEqual(120)
        ->and($series['sleepStages'])->toHaveCount(1)
        ->and($timeline)->toContain('## Pulso (lpm) (1 tramos)')->toContain('profundo');

    expect(mcpTool($this->read, 'get_health_timeline', ['date' => '2026-11-19', 'metrics' => ['glucose']], 'zenith')->json('result.isError'))->toBeTrue();
});
