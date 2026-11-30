<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Models\OutboxMessage;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Compliance\Models\WeeklyTarget;
use Zenith\Streak\Actions\PutProtection;

require_once __DIR__.'/ComplianceFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

it('cuenta días distintos de fuerza completados por local_date e ignora cardio, sesiones en curso y canceladas', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    complianceWorkout($user, '2026-10-12');
    complianceWorkout($user, '2026-10-12', type: 'cardio');
    complianceWorkout($user, '2026-10-13', type: 'cardio');
    complianceWorkout($user, '2026-10-14', 'in_progress');
    complianceWorkout($user, '2026-10-15', 'cancelled');
    complianceWorkout($user, '2026-10-19');
    $state = app(EvaluateWeek::class)->execute($user->id, '2026-10-12');
    expect($state->payload())->toMatchArray(['goal' => 4, 'training_days' => 1, 'protected_days' => 0,
        'effective_target' => 4, 'shortfall' => 3, 'status' => 'shortfall']);
});

it('reutiliza el descuento de justificantes sin duplicar días ya entrenados', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    complianceWorkout($user, '2026-10-12');
    app(PutProtection::class)->execute($user, '2026-10-12', ['reason' => 'sick']);
    app(PutProtection::class)->execute($user, '2026-10-13', ['reason' => 'sick']);
    $state = app(EvaluateWeek::class)->execute($user->id, '2026-10-12');
    expect($state->payload())->toMatchArray(['goal' => 4, 'training_days' => 1, 'protected_days' => 1, 'effective_target' => 3, 'shortfall' => 2]);
});

it('distingue una semana protegida de una semana cumplida con entrenamientos', function () {
    $user = zenithUser();
    complianceGoal($user, 2);
    app(PutProtection::class)->execute($user, '2026-10-12', ['reason' => 'vacation']);
    app(PutProtection::class)->execute($user, '2026-10-13', ['reason' => 'vacation']);
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->payload())
        ->toMatchArray(['protected_days' => 2, 'effective_target' => 0, 'shortfall' => 0, 'status' => 'protected']);
    complianceWorkout($user, '2026-10-14');
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->status)->toBe('met');
});

it('declara solo el déficit inevitable antes del vencimiento y cuenta la gracia del día anterior', function (string $instant, int $shortfall) {
    $this->travelTo(CarbonImmutable::parse($instant, 'Europe/Madrid'));
    $user = zenithUser();
    complianceGoal($user, 4);
    $state = app(EvaluateWeek::class)->execute($user->id, '2026-10-12');
    expect($state->shortfall)->toBe($shortfall)->and($state->status)->toBe($shortfall === 0 ? 'in_progress' : 'shortfall');
})->with([
    ['2026-10-15 23:59:58', 0],
    ['2026-10-15 23:59:59', 0],
    ['2026-10-16 23:59:58', 0],
    ['2026-10-16 23:59:59', 1],
    ['2026-10-18 12:00:00', 2],
    ['2026-10-19 12:00:00', 3],
    ['2026-10-19 23:59:59', 4],
]);

it('no declara el último entrenamiento pendiente antes de las 23:59:59 del lunes siguiente', function () {
    $user = zenithUser();
    complianceGoal($user, 1);
    $this->travelTo(CarbonImmutable::parse('2026-10-19 23:59:58', 'Europe/Madrid'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->shortfall)->toBe(0);
    expect(OutboxMessage::query()->count())->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2026-10-19 23:59:59', 'Europe/Madrid'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->shortfall)->toBe(1);
    expect(OutboxMessage::query()->sole()->event_name)->toBe('zenith.compliance.shortfall_declared');
});

it('publica solo las subidas del déficit entre vencimientos sucesivos', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    $evaluate = app(EvaluateWeek::class);
    foreach ([['2026-10-16 23:59:59', 1], ['2026-10-17 23:59:59', 2], ['2026-10-19 23:59:59', 4]] as [$instant, $shortfall]) {
        $this->travelTo(CarbonImmutable::parse($instant, 'Europe/Madrid'));
        expect($evaluate->execute($user->id, '2026-10-12')->shortfall)->toBe($shortfall);
        $evaluate->execute($user->id, '2026-10-12');
    }
    expect(OutboxMessage::query()->count())->toBe(3);
    expect(OutboxMessage::query()->where('payload->shortfall', 4)->sole()->payload)->toMatchArray(['previous_shortfall' => 2, 'shortfall' => 4]);
});

it('respeta la zona de la cuenta y los dos cambios de hora al vencer una semana', function (string $timezone, string $week, string $before, string $deadline) {
    $user = zenithUser();
    complianceGoal($user, 1);
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => $timezone, 'locale' => 'es-ES', 'theme' => 'system']);
    $this->travelTo(CarbonImmutable::parse($before));
    expect(app(EvaluateWeek::class)->execute($user->id, $week)->shortfall)->toBe(0);
    $this->travelTo(CarbonImmutable::parse($deadline));
    expect(app(EvaluateWeek::class)->execute($user->id, $week)->shortfall)->toBe(1);
})->with([
    ['Europe/Madrid', '2026-03-23', '2026-03-30T21:59:58Z', '2026-03-30T21:59:59Z'],
    ['Europe/Madrid', '2026-10-19', '2026-10-26T22:59:58Z', '2026-10-26T22:59:59Z'],
    ['America/New_York', '2026-10-26', '2026-11-03T04:59:58Z', '2026-11-03T04:59:59Z'],
]);

it('publica un evento mínimo por transición y repetir la evaluación no lo duplica', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    $evaluate = app(EvaluateWeek::class);
    $first = $evaluate->execute($user->id, '2026-10-12');
    $this->travel(1)->hours();
    $second = $evaluate->execute($user->id, '2026-10-12');
    expect($first->id)->toBe($second->id)->and(WeeklyCompliance::query()->count())->toBe(1)->and(WeeklyTarget::query()->count())->toBe(1);
    $event = OutboxMessage::query()->sole();
    expect($event->payload)->toEqual(['user_id' => $user->id, 'week_start' => '2026-10-12', 'shortfall' => 4,
        'previous_shortfall' => 0, 'goal' => 4, 'effective_target' => 4, 'training_days' => 0,
        'missed_dates' => ['2026-10-12', '2026-10-13', '2026-10-14', '2026-10-18']]);
    expect($event->producer)->toBe('zenith')->and($event->aggregate_id)->toBe($first->id)->and($event->event_version)->toBe(1)
        ->and($second->evaluated_at->gt($first->evaluated_at))->toBeTrue();
});

it('revierte instantánea estado y outbox junto con la transacción del llamante', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    expect(function () use ($user) {
        DB::transaction(function () use ($user): void {
            app(EvaluateWeek::class)->execute($user->id, '2026-10-12');
            expect(OutboxMessage::query()->count())->toBe(1);
            throw new RuntimeException('Fallo sintético tras evaluar.');
        });
    })->toThrow(RuntimeException::class);
    expect(WeeklyCompliance::query()->count())->toBe(0)->and(WeeklyTarget::query()->count())->toBe(0)->and(OutboxMessage::query()->count())->toBe(0);
});

it('aísla entrenamientos justificantes objetivos estados y eventos por cuenta', function () {
    $a = zenithUser();
    complianceGoal($a, 4);
    $b = zenithUser();
    complianceGoal($b, 1);
    complianceWorkout($b, '2026-10-12');
    app(PutProtection::class)->execute($b, '2026-10-13', ['reason' => 'vacation']);
    expect(app(EvaluateWeek::class)->execute($a->id, '2026-10-12')->payload())
        ->toMatchArray(['goal' => 4, 'training_days' => 0, 'protected_days' => 0, 'shortfall' => 4]);
    expect(app(EvaluateWeek::class)->execute($b->id, '2026-10-12')->shortfall)->toBe(0);
    expect(OutboxMessage::query()->sole()->user_id)->toBe($a->id)->and(WeeklyTarget::query()->count())->toBe(2);
});

it('nombra como el worker antiguo los últimos días del plan sin cubrir, uno por unidad de déficit', function () {
    $user = zenithUser();
    complianceGoal($user, 4);
    // Un entrenamiento libre el jueves cubre el primer día programado; se multan los últimos.
    complianceWorkout($user, '2026-10-15');
    app(EvaluateWeek::class)->execute($user->id, '2026-10-12');
    expect(OutboxMessage::query()->sole()->payload['missed_dates'])->toBe(['2026-10-13', '2026-10-14', '2026-10-18']);
});
