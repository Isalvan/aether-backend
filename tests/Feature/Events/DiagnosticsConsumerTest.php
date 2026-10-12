<?php

use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Events\Consumers\DiagnosticsConsumer;
use Platform\Events\Envelope;
use Platform\Notifications\Models\Notification;

uses(RefreshDatabase::class);

/** @param  array<string, mixed>  $payload */
function diagnosticsEnvelope(string $userId, array $payload, string $name = 'platform.system.test'): Envelope
{
    return new Envelope(
        id: (string) Str::uuid7(), name: $name, version: 1, producer: 'platform',
        occurredAt: CarbonImmutable::now('UTC'), correlationId: (string) Str::uuid7(),
        aggregateType: 'user', aggregateId: $userId, userId: $userId, payload: $payload,
    );
}

it('throws while fail_until is in the future without creating a notification', function () {
    $user = UserFactory::new()->create();
    $envelope = diagnosticsEnvelope($user->id, ['requested_by' => $user->id, 'fail_until' => CarbonImmutable::now('UTC')->addMinute()->toISOString()]);
    expect(fn () => app(DiagnosticsConsumer::class)->handle($envelope))
        ->toThrow(RuntimeException::class, 'Fallo simulado por el evento de prueba.');
    expect(Notification::count())->toBe(0);
});

it('creates the contracted notification once failure time has elapsed or is absent', function (string $mode) {
    $user = UserFactory::new()->create();
    $payload = ['requested_by' => $user->id];
    if ($mode === 'past') {
        $payload['fail_until'] = CarbonImmutable::now('UTC')->subMinute()->toISOString();
    } elseif ($mode === 'null') {
        $payload['fail_until'] = null;
    }
    $envelope = diagnosticsEnvelope($user->id, $payload);
    app(DiagnosticsConsumer::class)->handle($envelope);
    $notification = Notification::sole();
    expect($notification->user_id)->toBe($user->id)
        ->and($notification->type)->toBe('platform.system.test')
        ->and($notification->title)->toBe('Evento de prueba procesado')
        ->and($notification->body)->toBe('El evento de prueba recorrió la bandeja de salida, RabbitMQ y el consumidor.')
        ->and($notification->context)->toBe(['event_id' => $envelope->id])
        ->and($notification->application_id)->toBeNull()->and($notification->action_url)->toBeNull();
})->with(['absent', 'null', 'past']);

it('ignores other event names', function () {
    $user = UserFactory::new()->create();
    app(DiagnosticsConsumer::class)->handle(diagnosticsEnvelope($user->id, [], 'tests.ignored'));
    expect(Notification::count())->toBe(0);
});
