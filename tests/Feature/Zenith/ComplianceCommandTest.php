<?php

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Applications\Models\UserApplication;
use Platform\Events\Models\OutboxMessage;
use Zenith\Compliance\Models\WeeklyCompliance;

require_once __DIR__.'/ComplianceFixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
});

it('evalúa las últimas semanas de cuentas activas con acceso y omite las demás', function () {
    $a = zenithUser();
    $b = zenithUser();
    complianceGoal($a, 4);
    complianceGoal($b, 4);
    $disabled = zenithUser(['status' => 'disabled']);
    $without = userWithoutZenith();
    $inactive = zenithUser();
    UserApplication::query()->where('user_id', $inactive->id)->update(['activated_at' => null]);
    $this->artisan('zenith:compliance:evaluate', ['--weeks' => 2])->assertExitCode(0);
    foreach ([$a, $b] as $user) {
        expect(WeeklyCompliance::query()->where('user_id', $user->id)->orderByDesc('week_start')->pluck('week_start')->map->toDateString()->all())
            ->toBe(['2026-10-19', '2026-10-12']);
    }
    foreach ([$disabled, $without, $inactive] as $user) {
        expect(WeeklyCompliance::query()->where('user_id', $user->id)->count())->toBe(0);
    }
    $events = OutboxMessage::query()->count();
    $this->artisan('zenith:compliance:evaluate', ['--weeks' => 2])->assertExitCode(0);
    expect(OutboxMessage::query()->count())->toBe($events);
});

it('filtra la cuenta por UUID o correo sin evaluar las otras', function (string $field) {
    $user = zenithUser();
    $other = zenithUser();
    $this->artisan('zenith:compliance:evaluate', ['--user' => $user->getAttribute($field), '--weeks' => 1])->assertExitCode(0);
    expect(WeeklyCompliance::query()->sole()->user_id)->toBe($user->id)
        ->and(WeeklyCompliance::query()->where('user_id', $other->id)->count())->toBe(0);
})->with(['id', 'email']);

it('usa ocho semanas por defecto y el lunes de la zona de cada cuenta', function () {
    $user = zenithUser();
    $this->travelTo(CarbonImmutable::parse('2026-10-18T22:30:00Z'));
    $this->artisan('zenith:compliance:evaluate', ['--user' => $user->id])->assertExitCode(0);
    expect(WeeklyCompliance::query()->count())->toBe(8)
        ->and(WeeklyCompliance::query()->orderByDesc('week_start')->firstOrFail()->week_start->toDateString())->toBe('2026-10-19');
});

it('rechaza semanas inválidas sin evaluar ninguna cuenta', function (string $weeks) {
    zenithUser();
    $this->artisan('zenith:compliance:evaluate', ['--weeks' => $weeks])->assertExitCode(2);
    expect(WeeklyCompliance::query()->count())->toBe(0);
})->with(['0', '-1', '105', '1.5', 'texto']);

it('informa de una cuenta seleccionada sin acceso', function () {
    $user = userWithoutZenith();
    $this->artisan('zenith:compliance:evaluate', ['--user' => $user->id])->assertExitCode(1);
    expect(WeeklyCompliance::query()->count())->toBe(0);
});

it('registra la evaluación cada hora sin solapamientos', function () {
    $events = array_values(array_filter(app(Schedule::class)->events(), static fn ($event): bool => str_contains($event->command ?? '', 'zenith:compliance:evaluate')));
    expect($events)->toHaveCount(1)->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()->and($events[0]->expiresAt)->toBe(30);
});
