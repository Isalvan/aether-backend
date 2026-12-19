<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Mcp\Tools\InternalApi;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Viernes 20 de noviembre de 2026.
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->user = zenithUser();
    $this->write = mcpToken($this->user, 'zenith', true);
    $this->read = mcpToken($this->user, 'zenith');
});

/** Llama a una herramienta de Zenith; devuelve [texto, structuredContent] o falla con el texto del error. */
function zenithExtra(string $token, string $name, array $arguments = []): array
{
    $response = mcpTool($token, $name, $arguments, 'zenith');
    expect($response->json('error'))->toBeNull();
    if ($response->json('result.isError') === true) {
        throw new RuntimeException($name.': '.$response->json('result.content.0.text'));
    }

    return [$response->json('result.content.0.text'), $response->json('result.structuredContent')];
}

function benchSession(string $date, float $weight, int $reps): array
{
    return ['name' => 'Pecho', 'date' => $date, 'startTime' => '18:00', 'endTime' => '19:00', 'exercises' => [
        ['exerciseId' => 'bench-press', 'sets' => [['weight' => 40, 'reps' => 10, 'setType' => 'W'], ['weight' => $weight, 'reps' => $reps], ['weight' => $weight - 5, 'reps' => $reps + 2]]],
    ]];
}

it('publica las herramientas propias del backend como de solo lectura', function () {
    $read = collect(mcpCall($this->read, 'tools/list', [], 'zenith')->json('result.tools'))->pluck('name');
    expect($read)->toContain('get_today_plan', 'get_weekly_compliance', 'get_training_summary', 'get_exercise_progress', 'get_current_workout');
});

it('dice qué toca hoy, cómo va la semana y el cumplimiento de semanas anteriores', function () {
    [, $routine] = zenithExtra($this->write, 'create_routine', ['name' => 'Torso', 'exercises' => [['exerciseId' => 'bench-press', 'name' => 'PRESS DE BANCA', 'sets' => [['reps' => 8]]]]]);
    $id = $routine['routine']['id'];
    zenithExtra($this->write, 'update_weekly_plan', ['weeksCount' => 1, 'weeks' => ['0' => ['5' => $id, '1' => $id]], 'startDate' => '2026-11-16']);
    zenithExtra($this->write, 'log_workout', benchSession('2026-11-16', 60, 8));

    [$text, $today] = zenithExtra($this->read, 'get_today_plan');
    expect($today['date'])->toBe('2026-11-20')->and($today['dayOfWeek'])->toBe(5)->and($today['routineId'])->toBe($id)
        ->and($today['routine']['name'])->toBe('Torso')->and($today['completed'])->toBeFalse()
        ->and($today['week']['trainingDays'])->toBe(1)->and($today['week']['weekStart'])->toBe('2026-11-16')
        ->and($text)->toContain('# 📅 Plan del viernes 2026-11-20')->toContain('**Toca:** <user_data>Torso</user_data>')->toContain('PRESS DE BANCA');
    [$rest, $saturday] = zenithExtra($this->read, 'get_today_plan', ['date' => '2026-11-21']);
    expect($saturday['routine'])->toBeNull()->and($rest)->toContain('**Toca:** descanso');
    expect(mcpTool($this->read, 'get_today_plan', ['date' => '21/11/2026'], 'zenith')->json('result.isError'))->toBeTrue();

    [$weeksText, $weeks] = zenithExtra($this->read, 'get_weekly_compliance', ['weeks' => 3]);
    expect($weeks['count'])->toBe(3)->and($weeks['weeks'][0]['weekStart'])->toBe('2026-11-16')->and($weeks['weeks'][0]['trainingDays'])->toBe(1)
        ->and($weeksText)->toContain('# 📆 Cumplimiento semanal (3 semanas)')->toContain('**Semana del 2026-11-16**');
});

it('resume el entrenamiento y la progresión de un ejercicio', function () {
    zenithExtra($this->write, 'log_workout', benchSession('2026-11-02', 60, 8));
    zenithExtra($this->write, 'log_workout', benchSession('2026-11-09', 62.5, 8));
    zenithExtra($this->write, 'log_workout', benchSession('2026-11-16', 65, 6));

    [$summaryText, $summary] = zenithExtra($this->read, 'get_training_summary', ['startDate' => '2026-11-01', 'endDate' => '2026-11-20']);
    expect($summary['workouts'])->toBe(3)->and($summary['strength'])->toBe(3)->and($summary['trainingDays'])->toBe(3)
        ->and($summary['byMuscle'][0]['muscle'])->toBe('PECHO')->and($summary['byWeek'])->toHaveCount(3)
        ->and($summaryText)->toContain('**Entrenos:** 3 (3 fuerza, 0 cardio) en 3 días');
    expect(mcpTool($this->read, 'get_training_summary', ['startDate' => '2026-11-20', 'endDate' => '2026-11-01'], 'zenith')->json('result.isError'))->toBeTrue();

    [$text, $progress] = zenithExtra($this->read, 'get_exercise_progress', ['exercise' => 'bench-press']);
    expect($progress['exerciseId'])->toBe('bench-press')->and($progress['sessions'])->toHaveCount(3)
        ->and(array_column($progress['sessions'], 'date'))->toBe(['2026-11-02', '2026-11-09', '2026-11-16'])
        ->and($progress['sessions'][0]['sets'])->toBe(2)
        ->and($progress['sessions'][0]['topSet'])->toMatchArray(['weight' => 60, 'reps' => 8])
        ->and($progress['trend']['firstE1rm'])->toEqual(74.5)->and($progress['trend']['lastE1rm'])->toEqual(75.5)
        ->and($progress['trend']['bestE1rm'])->toEqual(77.6)->and($progress['trend']['bestDate'])->toBe('2026-11-09')
        ->and($text)->toContain('# 📈 Progresión de <user_data>PRESS DE BANCA</user_data> (3 sesiones)');
    expect(zenithExtra($this->read, 'get_exercise_progress', ['exercise' => 'banca', 'limit' => 1])[1]['sessions'][0]['date'])->toBe('2026-11-16');
    expect(mcpTool($this->read, 'get_exercise_progress', ['exercise' => 'sentadilla'], 'zenith')->json('result.content.0.text'))->toBe('No hay series de ese ejercicio en el periodo.');
});

it('muestra el entreno en curso o dice que no hay', function () {
    [$none, $empty] = zenithExtra($this->read, 'get_current_workout');
    expect($none)->toBe('No hay ningún entreno en curso.')->and($empty['inProgress'])->toBeFalse();

    [, $routine] = zenithExtra($this->write, 'create_routine', ['name' => 'Torso', 'exercises' => [['exerciseId' => 'bench-press', 'name' => 'PRESS DE BANCA', 'sets' => [['reps' => 8], ['reps' => 8]]]]]);
    (new InternalApi($this->user))->call('POST', 'zenith/workouts', ['name' => 'Torso', 'routine_id' => $routine['routine']['id'], 'started_at' => '2026-11-20T09:30:00Z']);
    [$text, $current] = zenithExtra($this->read, 'get_current_workout');
    expect($current['inProgress'])->toBeTrue()->and($current['elapsedMinutes'])->toBe(30)->and($current['workout']['name'])->toBe('Torso')
        ->and($text)->toContain('# ⏱️ Entreno en curso: <user_data>Torso</user_data>')->toContain('(hace 30 min)');
});
