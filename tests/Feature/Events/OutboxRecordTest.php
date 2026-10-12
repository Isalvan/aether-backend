<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Applications\Actions\GrantApplicationAccess;
use Platform\Applications\Models\UserApplication;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Correlation;
use Platform\Events\Models\OutboxMessage;
use Platform\Identity\Actions\CreateInvitation;
use Platform\Identity\Actions\CreateInvitedUser;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

afterEach(function () {
    Correlation::forget();
    $this->travelBack();
});

it('commits exactly one event with the business change and rolls both back on failure', function (bool $rollback) {
    $change = function () use ($rollback): void {
        DB::transaction(function () use ($rollback): void {
            $user = UserFactory::new()->create(['name' => 'Outbox transaction']);
            app(RecordOutboxMessage::class)->execute('platform.user.registered', 1, 'platform', 'user', $user->id, ['user_id' => $user->id], $user->id);
            if ($rollback) {
                throw new RuntimeException('Fallo del cambio de negocio.');
            }
        });
    };
    if ($rollback) {
        expect($change)->toThrow(RuntimeException::class, 'Fallo del cambio de negocio.');
    } else {
        $change();
    }
    expect(OutboxMessage::count())->toBe($rollback ? 0 : 1)
        ->and(User::where('name', 'Outbox transaction')->count())->toBe($rollback ? 0 : 1);
})->with([true, false]);

it('records the real registration and access grant once inside their business transactions', function () {
    $invitation = app(CreateInvitation::class)->execute('outbox.registration@aether.local');
    $user = app(CreateInvitedUser::class)->execute('Outbox user', 'outbox.registration@aether.local', 'a-very-secure-password', $invitation['token']);
    expect($invitation['invitation']->fresh()->accepted_at)->not->toBeNull();
    $registered = OutboxMessage::where('event_name', 'platform.user.registered')->sole();
    expect($registered->aggregate_type)->toBe('user')
        ->and($registered->aggregate_id)->toBe($user->id)
        ->and($registered->user_id)->toBe($user->id)
        ->and($registered->payload)->toBe(['user_id' => $user->id]);

    $actor = UserFactory::new()->admin()->create();
    $application = ApplicationFactory::new()->create();
    $grant = app(GrantApplicationAccess::class);
    $grant->execute($application, $user, $actor);
    $grant->execute($application, $user, $actor);
    $granted = OutboxMessage::where('event_name', 'platform.application.access_granted')->sole();
    expect($granted->aggregate_type)->toBe('application')
        ->and($granted->aggregate_id)->toBe($application->id)
        ->and($granted->user_id)->toBe($user->id)
        ->and($granted->payload)->toEqual([
            'user_id' => $user->id, 'application_id' => $application->id, 'application_key' => $application->key,
        ])->and(OutboxMessage::count())->toBe(2);
});

it('rolls back a real registration together with its event and invitation acceptance', function () {
    $invitation = app(CreateInvitation::class)->execute('outbox.rollback@aether.local');
    expect(function () use ($invitation): void {
        DB::transaction(function () use ($invitation): void {
            app(CreateInvitedUser::class)->execute('Rollback', 'outbox.rollback@aether.local', 'a-very-secure-password', $invitation['token']);
            throw new RuntimeException('Fallo posterior al registro.');
        });
    })->toThrow(RuntimeException::class);
    expect(OutboxMessage::count())->toBe(0)
        ->and(User::where('email', 'outbox.rollback@aether.local')->exists())->toBeFalse()
        ->and($invitation['invitation']->fresh()->isPending())->toBeTrue();
});

it('rolls back a real access grant together with its event', function () {
    $actor = UserFactory::new()->admin()->create();
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create();
    expect(function () use ($actor, $user, $application): void {
        DB::transaction(function () use ($actor, $user, $application): void {
            app(GrantApplicationAccess::class)->execute($application, $user, $actor);
            throw new RuntimeException('Fallo posterior a la concesión.');
        });
    })->toThrow(RuntimeException::class);
    expect(OutboxMessage::count())->toBe(0)->and(UserApplication::count())->toBe(0);
});

it('rejects recording outside a transaction without touching the RefreshDatabase connection', function () {
    $default = DB::getDefaultConnection();
    config(['database.connections.outbox_without_transaction' => config('database.connections.'.$default)]);
    DB::setDefaultConnection('outbox_without_transaction');
    try {
        expect(DB::transactionLevel())->toBe(0);
        expect(fn () => app(RecordOutboxMessage::class)->execute('platform.system.test', 1, 'platform', 'user', (string) Str::uuid7()))
            ->toThrow(LogicException::class, 'El evento debe registrarse dentro de una transacción.');
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('outbox_without_transaction');
    }
    expect(OutboxMessage::count())->toBe(0);
});

it('rejects invalid event data with an argument exception', function (array $override) {
    $arguments = array_replace([
        'eventName' => 'platform.system.test', 'eventVersion' => 1, 'producer' => 'platform',
        'aggregateType' => 'user', 'aggregateId' => (string) Str::uuid7(), 'payload' => [], 'userId' => null,
    ], $override);
    expect(fn () => DB::transaction(fn () => app(RecordOutboxMessage::class)->execute(...$arguments)))
        ->toThrow(InvalidArgumentException::class);
    expect(OutboxMessage::count())->toBe(0);
})->with([
    'missing segments' => [['eventName' => 'platform']],
    'uppercase event' => [['eventName' => 'Platform.system.test']],
    'empty segment' => [['eventName' => 'platform..test']],
    'trailing newline' => [['eventName' => "platform.system.test\n"]],
    'long event' => [['eventName' => 'platform.'.str_repeat('a', 153)]],
    'zero version' => [['eventVersion' => 0]],
    'negative version' => [['eventVersion' => -1]],
    'invalid producer' => [['producer' => 'platform.test']],
    'empty producer' => [['producer' => '']],
    'long producer' => [['producer' => str_repeat('a', 61)]],
    'empty aggregate' => [['aggregateType' => '   ']],
    'long aggregate' => [['aggregateType' => str_repeat('a', 121)]],
    'invalid aggregate uuid' => [['aggregateId' => 'invalid']],
    'invalid user uuid' => [['userId' => 'invalid']],
    'password' => [['payload' => ['password_hash' => 'x']]],
    'token' => [['payload' => ['nested' => [['access_TOKEN' => 'x']]]]],
    'secret' => [['payload' => ['nested' => ['secret' => 'x']]]],
    'cookie' => [['payload' => ['cookies' => 'x']]],
    'authorization' => [['payload' => ['Authorization' => 'x']]],
    'email' => [['payload' => ['nested' => ['contact_email' => 'x']]]],
    'object key' => [['payload' => ['nested' => (object) ['email' => 'x']]]],
    'oversized payload' => [['payload' => ['value' => str_repeat('a', 16384)]]],
    'invalid utf8' => [['payload' => ['value' => "\xB1"]]],
    'not finite' => [['payload' => ['value' => INF]]],
]);

it('accepts the exact payload size boundary and copies the UTC time and correlation', function () {
    $this->travelTo(now()->utc()->startOfSecond());
    $correlation = (string) Str::uuid7();
    Correlation::set($correlation);
    // {"value":""} ocupa 12 bytes.
    $event = DB::transaction(fn () => app(RecordOutboxMessage::class)->execute(
        'platform.system.test', 1, 'platform', 'user', (string) Str::uuid7(), ['value' => str_repeat('a', 16384 - 12)]
    ));
    $event->refresh();
    expect($event->correlation_id)->toBe($correlation)
        ->and($event->occurred_at->toISOString())->toBe(now()->utc()->toISOString())
        ->and($event->available_at->equalTo($event->occurred_at))->toBeTrue()
        ->and($event->status())->toBe('pending')
        ->and(strlen(json_encode($event->payload, JSON_THROW_ON_ERROR)))->toBe(16384);
});
