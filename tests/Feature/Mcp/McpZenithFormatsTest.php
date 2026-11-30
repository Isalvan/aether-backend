<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Platform\Realtime\Events\ResourceChanged;
use Zenith\Exercises\Models\Exercise;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $this->user = zenithUser();
    $this->write = mcpToken($this->user, 'zenith', true);
});

it('usa justificantes por lesión con zona', function () {
    $protection = mcpJson(mcpTool($this->write, 'put_streak_protection', ['date' => '2026-11-19', 'reason' => 'injury', 'zone' => 'Hombro derecho'], 'zenith'))['data'];
    expect($protection['reason'])->toBe('injury')->and($protection['zone'])->toBe('Hombro derecho');
    expect(mcpTool($this->write, 'put_streak_protection', ['date' => '2026-11-18', 'reason' => 'sick', 'zone' => 'Rodilla'], 'zenith')->json('result.isError'))->toBeTrue();
});

it('guarda descansos, objetivos en texto y drops en rutinas', function () {
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $routine = mcpJson(mcpTool($this->write, 'create_routine', [
        'name' => 'Empuje', 'rest' => ['W' => 60, 'R' => 120],
        'slots' => [['options' => [$bench], 'sets' => [
            ['set_type' => 'R', 'entry' => ['reps' => '8-10', 'target_rpe' => '8']],
            ['set_type' => 'R', 'set_kind' => 'dropset', 'planned_drops' => 2, 'drops' => [['reps' => '10'], ['reps' => '12']]],
        ]]],
    ], 'zenith'))['data'];
    expect($routine['rest'])->toBe(['W' => 60, 'R' => 120])
        ->and($routine['slots'][0]['sets'][0]['entry']['reps'])->toBe('8-10')
        ->and($routine['slots'][0]['sets'][1]['drops'])->toHaveCount(2);
});

it('programa un cambio de plan con descargas, lo lista y lo descarta', function () {
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $routine = mcpJson(mcpTool($this->write, 'create_routine', ['name' => 'A', 'slots' => [['options' => [$bench], 'sets' => [['set_type' => 'R']]]]], 'zenith'))['data'];
    $week = [null, $routine['id'], null, null, null, null, null];
    mcpJson(mcpTool($this->write, 'update_weekly_plan', ['weeks_count' => 2, 'weeks' => [$week, $week], 'deload_weeks' => [1]], 'zenith'));
    $plan = mcpJson(mcpTool($this->write, 'update_weekly_plan', ['weeks_count' => 1, 'weeks' => [$week], 'effective_from' => '2026-11-23'], 'zenith'))['data'];
    expect($plan['deload_weeks'])->toBe([1])->and($plan['pending']['effective_from'])->toBe('2026-11-23');
    expect(mcpJson(mcpTool($this->write, 'list_plan_versions', [], 'zenith'))['data'])->not->toBeEmpty();

    mcpTool($this->write, 'discard_pending_plan', [], 'zenith')->assertOk();
    expect(mcpJson(mcpTool($this->write, 'get_plan', [], 'zenith'))['data']['pending'])->toBeNull();
});

it('no duplica un cardio repetido con el mismo client_id', function () {
    $body = ['activity_type' => 'running', 'started_at' => '2026-11-19T18:00:00Z', 'duration_seconds' => 1800, 'client_id' => 'cardio-1'];
    $first = mcpJson(mcpTool($this->write, 'log_cardio', $body, 'zenith'))['data'];
    expect(mcpJson(mcpTool($this->write, 'log_cardio', $body, 'zenith'))['data']['id'])->toBe($first['id']);
});

it('avisa en tiempo real a la aplicación abierta cuando una herramienta escribe, no al leer ni si falla', function () {
    Event::fake([ResourceChanged::class]);
    mcpJson(mcpTool($this->write, 'get_plan', [], 'zenith'));
    expect(mcpTool($this->write, 'put_streak_protection', ['date' => '2026-11-18', 'reason' => 'sick', 'zone' => 'Rodilla'], 'zenith')->json('result.isError'))->toBeTrue();
    Event::assertNotDispatched(ResourceChanged::class);
    mcpJson(mcpTool($this->write, 'update_weekly_plan', ['weeks_count' => 1, 'weeks' => [[]]], 'zenith'));
    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->app === 'zenith' && $event->resource === '*'
        && $event->broadcastOn()[0]->name === 'private-users.'.$this->user->id);
});
