<?php

use Carbon\CarbonImmutable;
use Database\Factories\ApplicationFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Events\Envelope;
use Platform\Notifications\Consumers\NotificationsConsumer;
use Platform\Notifications\Models\Notification;

uses(RefreshDatabase::class);

/** @param array<string, mixed> $payload */
function notificationEnvelope(string $name, array $payload): Envelope
{
    return new Envelope(
        id: (string) Str::uuid7(), name: $name, version: 1, producer: 'platform',
        occurredAt: CarbonImmutable::now()->utc(), correlationId: (string) Str::uuid7(),
        aggregateType: 'user', aggregateId: (string) Str::uuid7(), userId: null, payload: $payload,
    );
}

it('converts a registration event into the exact welcome notification', function () {
    $user = UserFactory::new()->create();
    app(NotificationsConsumer::class)->handle(notificationEnvelope('platform.user.registered', ['user_id' => $user->id]));
    $notification = Notification::sole();
    expect($notification->user_id)->toBe($user->id)
        ->and($notification->type)->toBe('platform.welcome')
        ->and($notification->title)->toBe('Te damos la bienvenida a Aether')
        ->and($notification->body)->toBe('Tu cuenta está lista. Aquí verás los avisos de tus aplicaciones.')
        ->and($notification->application_id)->toBeNull()->and($notification->context)->toBe([]);
});

it('converts an access event using the catalog name and origin application', function () {
    $user = UserFactory::new()->create();
    $application = ApplicationFactory::new()->create(['name' => 'Flowt']);
    app(NotificationsConsumer::class)->handle(notificationEnvelope('platform.application.access_granted', [
        'user_id' => $user->id, 'application_id' => $application->id, 'application_key' => $application->key,
    ]));
    $notification = Notification::sole();
    expect($notification->user_id)->toBe($user->id)
        ->and($notification->type)->toBe('platform.application.access_granted')
        ->and($notification->title)->toBe('Tienes acceso a Flowt')
        ->and($notification->body)->toBe('Un administrador te ha dado acceso a Flowt.')
        ->and($notification->application_id)->toBe($application->id)
        ->and($notification->context)->toBe(['application_key' => $application->key]);
});

it('ignores recipients that no longer exist or have been deleted', function (string $event, bool $deleted) {
    $userId = (string) Str::uuid7();
    if ($deleted) {
        $user = UserFactory::new()->create();
        $userId = $user->id;
        $user->delete();
    }
    $application = ApplicationFactory::new()->create();
    app(NotificationsConsumer::class)->handle(notificationEnvelope($event, [
        'user_id' => $userId, 'application_id' => $application->id, 'application_key' => $application->key,
    ]));
    expect(Notification::count())->toBe(0);
})->with([
    ['platform.user.registered', false], ['platform.user.registered', true],
    ['platform.application.access_granted', false], ['platform.application.access_granted', true],
]);

it('ignores an application that is no longer in the catalog', function () {
    $user = UserFactory::new()->create();
    app(NotificationsConsumer::class)->handle(notificationEnvelope('platform.application.access_granted', [
        'user_id' => $user->id, 'application_id' => (string) Str::uuid7(), 'application_key' => 'missing',
    ]));
    expect(Notification::count())->toBe(0);
});

it('rejects malformed event payloads without creating notifications', function (string $event, array $payload) {
    expect(fn () => app(NotificationsConsumer::class)->handle(notificationEnvelope($event, $payload)))->toThrow(InvalidArgumentException::class);
    expect(Notification::count())->toBe(0);
})->with([
    ['platform.user.registered', []],
    ['platform.user.registered', ['user_id' => 'invalid']],
    ['platform.user.registered', ['user_id' => 123]],
    ['platform.user.registered', ['user_id' => ['nested']]],
    ['platform.application.access_granted', []],
    ['platform.application.access_granted', ['user_id' => '00000000-0000-7000-8000-000000000001']],
    ['platform.application.access_granted', ['user_id' => '00000000-0000-7000-8000-000000000001', 'application_id' => 'invalid', 'application_key' => 'flowt']],
    ['platform.application.access_granted', ['user_id' => '00000000-0000-7000-8000-000000000001', 'application_id' => '00000000-0000-7000-8000-000000000002', 'application_key' => '']],
    ['platform.application.access_granted', ['user_id' => '00000000-0000-7000-8000-000000000001', 'application_id' => '00000000-0000-7000-8000-000000000002', 'application_key' => []]],
]);

it('rejects inconsistent application identifiers', function () {
    $application = ApplicationFactory::new()->create();
    $user = UserFactory::new()->create();
    $envelope = notificationEnvelope('platform.application.access_granted', [
        'user_id' => $user->id, 'application_id' => (string) Str::uuid7(), 'application_key' => $application->key,
    ]);
    expect(fn () => app(NotificationsConsumer::class)->handle($envelope))->toThrow(InvalidArgumentException::class);
    expect(Notification::count())->toBe(0);
});

it('ignores unrelated events even with an empty payload', function () {
    app(NotificationsConsumer::class)->handle(notificationEnvelope('platform.system.test', []));
    expect(Notification::count())->toBe(0);
});
