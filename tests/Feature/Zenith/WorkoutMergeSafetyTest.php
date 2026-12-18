<?php

use Automation\Penalties\Consumers\FlowtPenaltyResultsConsumer;
use Automation\Penalties\Consumers\ZenithComplianceConsumer;
use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Flowt\Penalties\Consumers\PenaltiesConsumer;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;
use Platform\Events\Envelope;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;
use Zenith\Compliance\Actions\EvaluateWeek;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Exercises\Models\Exercise;
use Zenith\Workouts\Models\Workout;

require_once __DIR__.'/ComplianceFixtures.php';
require_once __DIR__.'/../Automation/Fixtures.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-13T12:00:00Z'));
});

$drainAll = static function (): void {
    $handlers = [
        'zenith.compliance.shortfall_declared' => ['automation.zenith_compliance', ZenithComplianceConsumer::class],
        'zenith.compliance.shortfall_resolved' => ['automation.zenith_compliance', ZenithComplianceConsumer::class],
        'automation.penalty.requested' => ['flowt.penalties', PenaltiesConsumer::class],
        'automation.penalty.refund_requested' => ['flowt.penalties', PenaltiesConsumer::class],
        'flowt.penalty.posted' => ['automation.penalty_results', FlowtPenaltyResultsConsumer::class],
        'flowt.penalty.voided' => ['automation.penalty_results', FlowtPenaltyResultsConsumer::class],
        'flowt.penalty.rejected' => ['automation.penalty_results', FlowtPenaltyResultsConsumer::class],
    ];
    while (($message = OutboxMessage::query()->whereIn('event_name', array_keys($handlers))
        ->whereNotIn('id', ConsumedMessage::query()->select('message_id'))->orderBy('id')->first()) !== null) {
        [$consumer, $handler] = $handlers[$message->event_name];
        DB::transaction(function () use ($message, $consumer, $handler): void {
            ConsumedMessage::query()->create(['message_id' => $message->id, 'consumer' => $consumer, 'processed_at' => now()->utc()]);
            app($handler)->handle(Envelope::fromOutbox($message));
        });
    }
};

it('does not refund an already posted penalty when logging a merge with replaces on another day of the same week', function () use ($drainAll) {
    $this->travelTo(CarbonImmutable::parse('2026-10-12T12:00:00Z'));
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'UTC', 'locale' => 'es-ES', 'theme' => 'system']);
    automationRule($user);
    complianceGoal($user, 2);

    $first = fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-10-12T08:00:00Z', 'completed_at' => '2026-10-12T09:00:00Z']);
    $second = fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-10-12T10:00:00Z', 'completed_at' => '2026-10-12T11:00:00Z']);

    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->shortfall)->toBe(1);
    $drainAll();
    expect(Penalty::query()->where('user_id', $user->id)->sole()->status)->toBe(Penalty::POSTED)
        ->and(Transaction::query()->where('user_id', $user->id)->sole()->status)->toBe('posted');

    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/log', [
        ...workoutDocument(),
        'started_at' => '2026-10-13T10:00:00Z',
        'completed_at' => '2026-10-13T11:00:00Z',
        'replaces' => [
            ['id' => $first->id, 'version' => $first->version],
            ['id' => $second->id, 'version' => $second->version],
        ],
    ])->assertCreated()->assertJsonPath('data.local_date', '2026-10-13');

    $drainAll();
    expect(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(0)
        ->and(WeeklyCompliance::query()->where('user_id', $user->id)->where('week_start', '2026-10-12')->sole()->shortfall)->toBe(1)
        ->and(Penalty::query()->where('user_id', $user->id)->sole()->status)->toBe(Penalty::POSTED)
        ->and(Transaction::query()->where('user_id', $user->id)->sole()->status)->toBe('posted');
});

it('does not refund an already posted penalty when merging workouts with delete_originals after a timezone change', function () use ($drainAll) {
    $this->travelTo(CarbonImmutable::parse('2026-10-12T12:00:00Z'));
    $user = zenithUser();
    UserPreference::query()->create(['user_id' => $user->id, 'timezone' => 'Pacific/Auckland', 'locale' => 'es-ES', 'theme' => 'system']);
    automationRule($user);
    complianceGoal($user, 2);

    $first = fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-10-12T11:10:00Z', 'completed_at' => '2026-10-12T11:30:00Z']);
    $second = fixtureWorkout($user, [...workoutDocument(), 'started_at' => '2026-10-12T11:40:00Z', 'completed_at' => '2026-10-12T11:55:00Z']);
    expect($first->local_date->toDateString())->toBe('2026-10-13')
        ->and($second->local_date->toDateString())->toBe('2026-10-13');

    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
    expect(app(EvaluateWeek::class)->execute($user->id, '2026-10-12')->shortfall)->toBe(1);
    $drainAll();
    expect(Penalty::query()->where('user_id', $user->id)->sole()->status)->toBe(Penalty::POSTED);

    UserPreference::query()->whereKey($user->id)->update(['timezone' => 'UTC']);
    loginZenith($this, $user);
    $this->postJson('/api/v1/zenith/workouts/merge', [
        'workout_ids' => [$first->id, $second->id],
        'delete_originals' => true,
    ])->assertCreated()->assertJsonPath('data.local_date', '2026-10-12');

    $drainAll();
    expect(OutboxMessage::query()->where('event_name', 'zenith.compliance.shortfall_resolved')->count())->toBe(0)
        ->and(WeeklyCompliance::query()->where('user_id', $user->id)->where('week_start', '2026-10-12')->sole()->shortfall)->toBe(1)
        ->and(Penalty::query()->where('user_id', $user->id)->sole()->status)->toBe(Penalty::POSTED)
        ->and(Transaction::query()->where('user_id', $user->id)->sole()->status)->toBe('posted');
});

it('rejects logging a merge with stale replaces versions using the edit conflict format without writing or deleting', function () {
    $user = zenithUser();
    $first = fixtureWorkout($user);
    $second = fixtureWorkout($user);
    loginZenith($this, $user);

    $this->putJson('/api/v1/zenith/workouts/'.$first->id, [...workoutReplacement($first->payload()), 'name' => 'Editado'])
        ->assertOk()->assertJsonPath('data.version', 2);

    $this->postJson('/api/v1/zenith/workouts/log', [
        ...workoutDocument(),
        'replaces' => [
            ['id' => $first->id, 'version' => 1],
            ['id' => $second->id, 'version' => 1],
        ],
    ])->assertConflict()
        ->assertJsonPath('message', 'El entrenamiento ha cambiado. Recarga la versión actual.')
        ->assertJsonPath('data.current_version', 2);

    expect(Workout::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and($first->fresh()->version)->toBe(2)
        ->and($first->fresh()->name)->toBe('Editado')
        ->and($second->fresh()->version)->toBe(1);

    // Acepta {id, version} vigente mezclado con UUID suelto (clientes actuales).
    $created = $this->postJson('/api/v1/zenith/workouts/log', [
        ...workoutDocument(),
        'replaces' => [
            ['id' => strtoupper($first->id), 'version' => 2],
            $second->id,
        ],
    ])->assertCreated()->json('data.id');

    expect(Workout::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$created]);
});

it('validates replaces entries when using objects and rejects cross-format duplicates', function () {
    loginZenith($this, zenithUser());
    $id = (string) Str::uuid7();

    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'replaces' => [['id' => $id]]])
        ->assertUnprocessable()->assertJsonValidationErrors('replaces.0');
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'replaces' => [['id' => $id, 'version' => '1']]])
        ->assertUnprocessable()->assertJsonValidationErrors('replaces.0');
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'replaces' => [['id' => $id, 'version' => 0]]])
        ->assertUnprocessable()->assertJsonValidationErrors('replaces.0');
    $this->postJson('/api/v1/zenith/workouts/log', [...workoutDocument(), 'replaces' => [$id, ['id' => strtoupper($id), 'version' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('replaces.1');
});

it('rejects merging workouts when the merged document exceeds editing limits without saving or deleting', function () {
    $user = zenithUser();
    $bench = Exercise::query()->where('system_key', 'bench-press')->sole()->id;
    $squat = Exercise::query()->where('system_key', 'squat')->sole()->id;
    $custom = customZenithExercise($user, ['name' => 'Ejercicio extra'])->id;
    loginZenith($this, $user);

    // 16 + 16 = 32 series en el mismo ejercicio al agrupar (> 30 por defecto).
    $sixteenSets = array_fill(0, 16, ['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 60, 'reps' => 8]);
    $a = fixtureWorkout($user, [
        ...workoutDocument(),
        'exercises' => [
            ['exercise_id' => $bench, 'sets' => $sixteenSets],
            ['exercise_id' => $bench, 'sets' => $sixteenSets],
        ],
    ]);
    $b = fixtureWorkout($user, workoutDocument($bench, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 60, 'reps' => 8]]));

    $this->postJson('/api/v1/zenith/workouts/merge', [
        'workout_ids' => [$a->id, $b->id],
        'delete_originals' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets');
    expect(Workout::query()->whereKey([$a->id, $b->id])->count())->toBe(2)
        ->and(Workout::query()->where('user_id', $user->id)->count())->toBe(2);

    // Límite de ejercicios por entrenamiento.
    $c = fixtureWorkout($user, [
        ...workoutDocument(),
        'exercises' => [
            ['exercise_id' => $bench, 'sets' => [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 50, 'reps' => 5]]],
            ['exercise_id' => $squat, 'sets' => [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 80, 'reps' => 5]]],
        ],
    ]);
    $d = fixtureWorkout($user, workoutDocument($custom, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 30, 'reps' => 10]]));
    config(['zenith.max_exercises_per_workout' => 2]);

    $this->postJson('/api/v1/zenith/workouts/merge', [
        'workout_ids' => [$c->id, $d->id],
        'delete_originals' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('exercises');
    expect(Workout::query()->whereKey([$c->id, $d->id])->count())->toBe(2)
        ->and(Workout::query()->where('user_id', $user->id)->count())->toBe(4);

    // Límite de descensos por serie.
    config(['zenith.max_exercises_per_workout' => 50]);
    $e = fixtureWorkout($user, workoutDocument($bench, [[
        'set_type' => 'F', 'set_kind' => 'dropset', 'weight_kg' => 50, 'reps' => 6,
        'drops' => [['weight_kg' => 40, 'reps' => 6], ['weight_kg' => 30, 'reps' => 8]],
    ]]));
    $f = fixtureWorkout($user, workoutDocument($custom, [['set_type' => 'R', 'set_kind' => 'normal', 'weight_kg' => 20, 'reps' => 10]]));
    config(['zenith.max_drops_per_set' => 1]);

    $this->postJson('/api/v1/zenith/workouts/merge', [
        'workout_ids' => [$e->id, $f->id],
        'delete_originals' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('exercises.0.sets.0.drops');
    expect(Workout::query()->whereKey([$e->id, $f->id])->count())->toBe(2)
        ->and(Workout::query()->where('user_id', $user->id)->count())->toBe(6);
});

it('does not duplicate a merge retried with the same client_id even when originals were deleted', function () {
    $user = zenithUser();
    $a = fixtureWorkout($user);
    $b = fixtureWorkout($user);
    loginZenith($this, $user);

    // Sin borrar originales: el reintento devuelve 200 con la misma sesión y no crea una cuarta.
    $keepPayload = ['workout_ids' => [$a->id, $b->id], 'delete_originals' => false, 'client_id' => 'merge_keep-1'];
    $first = $this->postJson('/api/v1/zenith/workouts/merge', $keepPayload)->assertCreated()
        ->assertJsonPath('data.client_id', 'merge_keep-1')->assertJsonPath('meta.deleted', [])->json('data');
    $this->postJson('/api/v1/zenith/workouts/merge', $keepPayload)->assertOk()
        ->assertJsonPath('data.id', $first['id'])->assertJsonPath('data.client_id', 'merge_keep-1')->assertJsonPath('meta.deleted', []);
    expect(Workout::query()->where('user_id', $user->id)->count())->toBe(3);

    // Borrando originales: el reintento sigue devolviendo 200 con la fusión aunque los originales ya no existan.
    $c = fixtureWorkout($user);
    $d = fixtureWorkout($user);
    $deletePayload = ['workout_ids' => [$c->id, $d->id], 'delete_originals' => true, 'client_id' => 'merge_del-1'];
    $second = $this->postJson('/api/v1/zenith/workouts/merge', $deletePayload)->assertCreated()
        ->assertJsonPath('data.client_id', 'merge_del-1')->assertJsonPath('meta.deleted', [$c->id, $d->id])->json('data');
    $this->postJson('/api/v1/zenith/workouts/merge', $deletePayload)->assertOk()
        ->assertJsonPath('data.id', $second['id'])->assertJsonPath('data.client_id', 'merge_del-1')->assertJsonPath('meta.deleted', []);
    expect(Workout::query()->whereKey([$c->id, $d->id])->count())->toBe(0)
        ->and(Workout::query()->where('user_id', $user->id)->count())->toBe(4);

    // Validación y aislamiento por cuenta.
    $this->postJson('/api/v1/zenith/workouts/merge', [...$keepPayload, 'client_id' => 'no valido'])
        ->assertUnprocessable()->assertJsonValidationErrors('client_id');
    $this->postJson('/api/v1/zenith/workouts/merge', [...$keepPayload, 'client_id' => str_repeat('a', 129)])
        ->assertUnprocessable()->assertJsonValidationErrors('client_id');

    $other = zenithUser();
    $oa = fixtureWorkout($other);
    $ob = fixtureWorkout($other);
    loginZenith($this, $other);
    $this->postJson('/api/v1/zenith/workouts/merge', ['workout_ids' => [$oa->id, $ob->id], 'client_id' => 'merge_keep-1'])
        ->assertCreated()->assertJsonPath('data.client_id', 'merge_keep-1');
});
