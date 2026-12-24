<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Planning\Models\TrainingSchedule;
use Zenith\Planning\Models\TrainingScheduleDay;
use Zenith\Routines\Models\Routine;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23T12:00:00Z')); // miércoles
    $this->owner = zenithUser();
    zenithHubLogin($this, $this->owner);
});

function zenithHubLogin($test, User $user): void
{
    Auth::forgetGuards();
    $test->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

function hubRoutine(User $user, string $name): Routine
{
    return fixtureZenithRoutine($user, [...zenithDocument(), 'name' => $name]);
}

/** @param array<int, Routine> $days Rutina por day_of_week: 0 domingo … 6 sábado. */
function hubWeek(User $user, array $days): void
{
    $schedule = new TrainingSchedule;
    $schedule->user_id = $user->id;
    $schedule->kind = 'active';
    $schedule->fill(['weeks_count' => 1, 'start_date' => '2026-12-07']);
    $schedule->save();
    foreach ($days as $day => $routine) {
        $row = new TrainingScheduleDay;
        $row->schedule_id = $schedule->id;
        $row->week_index = 0;
        $row->day_of_week = $day;
        $row->routine_id = $routine->id;
        $row->save();
    }
}

/** @param list<int> $days */
function hubPlan(User $user, Routine $routine, array $days): void
{
    hubWeek($user, array_fill_keys($days, $routine));
}

function hubWorkout(User $user, string $date, string $status = 'completed', string $name = 'Pierna', string $type = 'strength', ?string $at = null, ?Routine $routine = null): Workout
{
    $workout = new Workout;
    $workout->forceFill([
        'user_id' => $user->id, 'routine_id' => $routine?->id, 'name' => $name, 'status' => $status, 'session_type' => $type, 'local_date' => $date,
        'effort_scale' => 'rpe', 'started_at' => $at ?? $date.' 10:00:00', 'completed_at' => $status === 'completed' ? ($at ?? $date.' 11:00:00') : null,
        'cancelled_at' => $status === 'cancelled' ? ($at ?? $date.' 11:00:00') : null,
    ])->save();

    return $workout;
}

it('en un día sin rutina descansa, con el aspecto de Zenith y la semana completa', function () {
    $response = $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.look', ['background' => ['#ff895b', '#f2512f'], 'ink' => '#2a0f06', 'button' => '#2a0f06',
            'button_ink' => '#ffffff', 'title_font' => 'condensed', 'size' => 'wide', 'art' => '/hub/zenith.svg'])
        ->assertJsonPath('data.label', 'Hoy')->assertJsonPath('data.title', 'Descanso')->assertJsonPath('data.title_private', false)
        ->assertJsonPath('data.action', ['label' => 'Abrir', 'path' => '/#home'])
        ->assertJsonMissingPath('data.detail');

    expect($response->json('data.days'))->toHaveCount(7)
        ->and(array_column($response->json('data.days'), 'label'))->toBe(['L', 'M', 'X', 'J', 'V', 'S', 'D'])
        ->and(array_column($response->json('data.days'), 'name'))->toBe(['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'])
        ->and(array_column($response->json('data.days'), 'state'))->toBe(array_fill(0, 7, 'rest'))
        ->and(array_column($response->json('data.days'), 'today'))->toBe([false, false, true, false, false, false, false]);
});

it('anuncia la rutina de hoy con sus ejercicios y series', function () {
    hubPlan($this->owner, fixtureZenithRoutine($this->owner), [3]);

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Hoy toca')->assertJsonPath('data.title', 'Rutina de prueba')
        ->assertJsonPath('data.detail', '2 ejercicios, 3 series')
        ->assertJsonPath('data.action', ['label' => 'Empezar', 'path' => '/#home']);
});

// Misma regla que `pending()` de zenith-fit (src/metrics.ts): el Hub propone lo mismo que la portada de Zenith.
it('propone la rutina pendiente más antigua de la semana antes que la de hoy', function () {
    hubWeek($this->owner, [1 => hubRoutine($this->owner, 'Torso A'), 2 => hubRoutine($this->owner, 'Pierna A'), 3 => hubRoutine($this->owner, 'Torso B')]);
    hubWorkout($this->owner, '2026-12-22', routine: Routine::query()->where('name', 'Pierna A')->sole());

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Pendiente del lunes')->assertJsonPath('data.title', 'Torso A')
        ->assertJsonPath('data.detail', '2 ejercicios, 3 series')
        ->assertJsonPath('data.action', ['label' => 'Empezar', 'path' => '/#home']);
});

it('propone lo pendiente también en un día de descanso', function () {
    hubWeek($this->owner, [2 => hubRoutine($this->owner, 'Pierna A'), 4 => hubRoutine($this->owner, 'Torso B')]);

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Pendiente del martes')->assertJsonPath('data.title', 'Pierna A');
});

it('un entreno cubre la rutina que se hizo, no el día en que se hizo', function () {
    $torso = hubRoutine($this->owner, 'Torso A');
    hubWeek($this->owner, [1 => $torso, 3 => hubRoutine($this->owner, 'Torso B')]);
    hubWorkout($this->owner, '2026-12-22', routine: $torso);

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Hoy toca')->assertJsonPath('data.title', 'Torso B');
});

it('un solo entreno cubre una sola aparición de la rutina, la más antigua', function () {
    $torso = hubRoutine($this->owner, 'Torso A');
    hubWeek($this->owner, [1 => $torso, 3 => $torso]);
    hubWorkout($this->owner, '2026-12-22', routine: $torso);

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.label', 'Hoy toca')->assertJsonPath('data.title', 'Torso A');
});

it('no cubren lo pendiente el cardio, lo cancelado ni la semana anterior', function () {
    $torso = hubRoutine($this->owner, 'Torso A');
    hubWeek($this->owner, [1 => $torso]);
    hubWorkout($this->owner, '2026-12-22', type: 'cardio', routine: $torso);
    hubWorkout($this->owner, '2026-12-22', status: 'cancelled', routine: $torso);
    hubWorkout($this->owner, '2026-12-20', routine: $torso);

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.label', 'Pendiente del lunes');
});

it('no propone una rutina archivada ni una de días que aún no han llegado', function () {
    $old = hubRoutine($this->owner, 'Torso A');
    hubWeek($this->owner, [3 => $old, 4 => hubRoutine($this->owner, 'Torso B')]);
    $old->forceFill(['is_active' => false])->save();

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.label', 'Hoy')->assertJsonPath('data.title', 'Descanso');
});

it('sin nada en el plan propone la última rutina, como Zenith', function () {
    hubRoutine($this->owner, 'Torso B');
    hubRoutine($this->owner, 'Pierna A');

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Última rutina')->assertJsonPath('data.title', 'Torso B')
        ->assertJsonPath('data.action.label', 'Empezar');
});

it('escribe en singular y omite el detalle sin ejercicios', function () {
    $document = zenithDocument();
    $routine = fixtureZenithRoutine($this->owner, [...$document, 'slots' => [[...$document['slots'][1]]]]);
    hubPlan($this->owner, $routine, [3]);
    $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.detail', '1 ejercicio, 1 serie');

    $routine->slots()->delete();
    $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.label', 'Hoy toca')->assertJsonMissingPath('data.detail');
});

it('enseña el último entreno completado hoy, aunque sea cardio o tocase rutina', function () {
    hubPlan($this->owner, fixtureZenithRoutine($this->owner), [3]);
    hubWorkout($this->owner, '2026-12-23', name: 'Fuerza', at: '2026-12-23 08:00:00');
    hubWorkout($this->owner, '2026-12-23', name: 'Carrera', type: 'cardio', at: '2026-12-23 11:00:00');
    hubWorkout($this->owner, '2026-12-23', status: 'cancelled', name: 'Cancelado', at: '2026-12-23 11:30:00');

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Hecho')->assertJsonPath('data.title', 'Carrera')
        ->assertJsonPath('data.action', ['label' => 'Ver', 'path' => '/#home'])
        ->assertJsonMissingPath('data.detail')->assertJsonPath('data.days.2.state', 'done');
});

it('un entreno a medias gana a todo, sea del día que sea', function () {
    hubPlan($this->owner, fixtureZenithRoutine($this->owner), [3]);
    hubWorkout($this->owner, '2026-12-23');
    hubWorkout($this->owner, '2026-12-22', status: 'in_progress', name: 'Torso');

    $this->getJson('/api/v1/zenith/hub-card')->assertOk()
        ->assertJsonPath('data.label', 'Entreno a medias')->assertJsonPath('data.title', 'Torso')
        ->assertJsonPath('data.action', ['label' => 'Seguir', 'path' => '/#home'])->assertJsonPath('data.days.1.state', 'rest');
});

it('marca cada día como hecho, previsto o descanso', function () {
    hubPlan($this->owner, fixtureZenithRoutine($this->owner), [1, 2, 5, 0]); // lunes, martes, viernes, domingo
    hubWorkout($this->owner, '2026-12-21');
    hubWorkout($this->owner, '2026-12-24', type: 'cardio');
    hubWorkout($this->owner, '2026-12-20'); // semana anterior

    $days = $this->getJson('/api/v1/zenith/hub-card')->assertOk()->json('data.days');

    expect(array_column($days, 'state'))->toBe(['done', 'planned', 'rest', 'done', 'planned', 'rest', 'planned']);
});

it('usa el día y la semana de la zona horaria del usuario', function (string $timezone, string $label, int $today) {
    UserPreference::query()->updateOrCreate(['user_id' => $this->owner->id], ['timezone' => $timezone]);
    $this->travelTo(CarbonImmutable::parse('2026-12-27T23:30:00Z')); // domingo en UTC
    hubPlan($this->owner, fixtureZenithRoutine($this->owner), [1]);
    zenithHubLogin($this, $this->owner);

    $response = $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.label', $label);

    expect(array_search(true, array_column($response->json('data.days'), 'today'), true))->toBe($today);
})->with([
    ['Europe/Madrid', 'Hoy toca', 0],
    ['America/New_York', 'Pendiente del lunes', 6],
]);

it('no enseña nada de otra cuenta', function () {
    $other = zenithUser();
    hubPlan($other, fixtureZenithRoutine($other), [3]);
    hubWorkout($other, '2026-12-23');
    hubWorkout($other, '2026-12-23', status: 'in_progress');

    $response = $this->getJson('/api/v1/zenith/hub-card')->assertOk()->assertJsonPath('data.title', 'Descanso');

    expect(array_column($response->json('data.days'), 'state'))->toBe(array_fill(0, 7, 'rest'));
});

it('exige sesión y acceso a Zenith', function () {
    Auth::forgetGuards();
    $this->flushSession();
    $this->getJson('/api/v1/zenith/hub-card')->assertUnauthorized();
    zenithHubLogin($this, userWithoutZenith());
    $this->getJson('/api/v1/zenith/hub-card')->assertForbidden();
});
