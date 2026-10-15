<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Models\OutboxMessage;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Planning\Actions\SavePlan;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/ComplianceFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

it('resuelve parcialmente y totalmente con entrenamientos añadidos años después sin esperar al comando', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    $evaluate = app(EvaluateWeek::class);
    expect($evaluate->execute($user->id, '2020-01-06')->shortfall)->toBe(4);
    loginZenith($this, $user);
    foreach (['2020-01-06', '2020-01-07', '2020-01-08', '2020-01-09'] as $index => $date) {
        $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'started_at' => $date.'T10:00:00Z', 'completed_at' => $date.'T11:00:00Z'])->assertCreated();
        $state = WeeklyCompliance::query()->sole();
        expect($state->shortfall)->toBe(3 - $index)->and($state->training_days)->toBe($index + 1);
        $event = OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->where('payload->shortfall', 3 - $index)->sole();
        expect($event->payload)->toMatchArray(['week_start' => '2020-01-06', 'previous_shortfall' => 4 - $index, 'shortfall' => 3 - $index]);
    }
    expect(WeeklyCompliance::query()->sole()->status)->toBe('met');
    $evaluate->execute($user->id, '2020-01-06');
    expect(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(4);
});

it('resuelve con un justificante tardío sin límite y vuelve a declarar al borrarlo', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    app(EvaluateWeek::class)->execute($user->id, '1900-01-01');
    loginZenith($this, $user);
    $route = '/api/v1/zenith/streak-protections/1900-01-01';
    $this->putJson($route, ['reason' => 'sick'])->assertCreated();
    expect(WeeklyCompliance::query()->sole()->payload())->toMatchArray(['shortfall' => 0, 'status' => 'protected']);
    expect(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->sole()->payload)
        ->toMatchArray(['previous_shortfall' => 1, 'shortfall' => 0]);
    $events = OutboxMessage::query()->count();
    $this->putJson($route, ['reason' => 'vacation', 'notes' => 'Cambio sintético'])->assertOk();
    expect(OutboxMessage::query()->count())->toBe($events);
    $this->deleteJson($route)->assertNoContent();
    expect(WeeklyCompliance::query()->sole()->shortfall)->toBe(1)
        ->and(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_declared')->count())->toBe(2);
});

it('reevalúa al completar y borrar una sesión y no cuenta el borrador antes de completarla', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    $workout = complianceWorkout($user, '2026-10-12', 'in_progress');
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->shortfall)->toBe(1);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/workouts/'.$workout->id, [...workoutDocument(), 'version' => 1])->assertOk();
    expect(WeeklyCompliance::query()->sole()->shortfall)->toBe(1);
    $this->postJson('/api/v1/zenith/workouts/'.$workout->id.'/complete', ['version' => 2, 'completed_at' => '2026-10-12T11:00:00Z'])->assertOk();
    expect(WeeklyCompliance::query()->sole()->shortfall)->toBe(0);
    $this->deleteJson('/api/v1/zenith/workouts/'.$workout->id)->assertNoContent();
    expect(WeeklyCompliance::query()->sole()->shortfall)->toBe(1);
    expect(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(1)
        ->and(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_declared')->count())->toBe(2);
});

it('reevalúa ambas semanas cuando una corrección mueve un entrenamiento completado', function (string $type) {
    $user = zenithUser();
    complianceGoal($user, 1);
    $evaluate = app(EvaluateWeek::class);
    $evaluate->execute($user->id, '2026-10-05');
    $evaluate->execute($user->id, '2026-10-12');
    loginZenith($this, $user);
    if ($type === 'strength') {
        // El inicio puede moverse dentro del intervalo previo de la sesión, cruzando el lunes local.
        $created = $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'started_at' => '2026-10-11T21:30:00Z', 'completed_at' => '2026-10-11T23:00:00Z'])
            ->assertCreated()->json('data');
        $this->putJson('/api/v1/zenith/workouts/'.$created['id'], [...workoutReplacement($created), 'started_at' => '2026-10-11T22:30:00Z'])->assertOk();
    } else {
        $created = $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-11T21:30:00Z', 'duration_seconds' => 3600])
            ->assertCreated()->json('data');
        $this->putJson('/api/v1/zenith/workouts/'.$created['id'].'/cardio', ['activity_type' => 'running', 'version' => 1, 'started_at' => '2026-10-12T10:00:00Z', 'duration_seconds' => 3600])->assertOk();
    }
    expect(WeeklyCompliance::query()->where('week_start', '2026-10-05')->sole()->shortfall)->toBe(1)
        ->and(WeeklyCompliance::query()->where('week_start', '2026-10-12')->sole()->shortfall)->toBe(0)
        ->and(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(2);
})->with(['strength']);

it('el cardio no cuenta para el objetivo semanal', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/cardio', ['activity_type' => 'running', 'started_at' => '2026-10-12T10:00:00Z', 'duration_seconds' => 1800])->assertCreated();
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->training_days)->toBe(0);
});

it('usa la fecha local guardada incluso si cambia después la zona de la cuenta', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'started_at' => '2026-10-11T22:30:00Z', 'completed_at' => '2026-10-11T23:00:00Z'])->assertCreated();
    UserPreference::query()->updateOrCreate(['user_id' => $user->id], ['timezone' => 'America/New_York', 'locale' => 'es-ES', 'theme' => 'system']);
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->training_days)->toBe(1)
        ->and(app(EvaluateWeek::class)->execute($user->id, '2026-10-05')->training_days)->toBe(0);
});

it('no fija el objetivo de una semana futura al añadirle un justificante', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    loginZenith($this, $user);
    $this->putJson('/api/v1/zenith/streak-protections/2026-10-26', ['reason' => 'vacation'])->assertCreated();
    expect(WeeklyTarget::query()->count())->toBe(0)->and(WeeklyCompliance::query()->count())->toBe(0);
    $plan = TrainingSchedule::query()->where('user_id', $user->id)->where('kind', 'active')->with('days')->sole();
    app(SavePlan::class)->execute($user, ['weeks_count' => 1, 'weeks' => [array_fill(0, 2, $plan->days->first()->routine_id)]]);
    $this->travelTo(CarbonImmutable::parse('2026-10-26T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-26')->payload())->toMatchArray(['goal' => 2, 'protected_days' => 1, 'effective_target' => 1]);
});

it('revierte también el entrenamiento si falla la escritura del outbox', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    app(EvaluateWeek::class)->execute($user->id, '2026-10-12');
    $this->mock(RecordOutboxMessage::class)->shouldReceive('execute')->once()->andThrow(new RuntimeException('Fallo sintético del outbox.'));
    expect(fn () => fixtureWorkout($user))->toThrow(RuntimeException::class);
    expect(Workout::query()->count())->toBe(0)->and(WeeklyCompliance::query()->sole()->shortfall)->toBe(4)
        ->and(OutboxMessage::query()->count())->toBe(1);
});
