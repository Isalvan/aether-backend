<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;
use Platform\Events\Actions\PublishPendingOutbox;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Broker\EventPublisher;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Commands\PublishOutboxCommand;
use Platform\Events\Commands\SetupEventsCommand;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;
use Platform\Events\Models\OutboxMessage;

uses(RefreshDatabase::class);

// La prueba lee con basic_get; no depende de los consumidores de los agentes B/C.
class OutboxProbeConsumer implements EventConsumer
{
    public function handle(Envelope $envelope): void {}
}

beforeEach(function () {
    $this->brokerSettings = config('platform.events.connection');
    config([
        'platform.events.prefix' => config('platform.events.prefix'),
        'platform.events.retry_delays' => [0, 0],
        'platform.events.consumers' => [
            'outbox.probe' => ['handler' => OutboxProbeConsumer::class, 'events' => ['platform.system.test']],
        ],
    ]);
    $connection = app(RabbitMqConnection::class);
    $connection->deleteTopology();
    $connection->declareTopology();
    Artisan::registerCommand(app(PublishOutboxCommand::class));
    Artisan::registerCommand(app(SetupEventsCommand::class));
    $this->recordOutbox = fn (): OutboxMessage => DB::transaction(fn () => app(RecordOutboxMessage::class)->execute(
        'platform.system.test', 1, 'platform', 'user', (string) Str::uuid7(), ['fail_until' => null]
    ))->refresh();
});

afterEach(function () {
    $this->travelBack();
    config(['platform.events.connection' => $this->brokerSettings]);
    $connection = app(RabbitMqConnection::class);
    $connection->close();
    try {
        $connection->deleteTopology();
    } finally {
        $connection->close();
    }
});

it('publishes a real persistent message with the envelope, properties and headers exactly once', function () {
    $event = ($this->recordOutbox)();
    $envelope = Envelope::fromOutbox($event);
    $publish = app(PublishPendingOutbox::class);
    expect($publish->execute())->toBe(1)
        ->and($event->fresh()->status())->toBe('published')
        ->and($publish->execute())->toBe(0);

    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $message = $channel->basic_get($connection->topology()->queue('outbox.probe'), true);
        expect($message)->toBeInstanceOf(AMQPMessage::class);
        expect($message->getBody())->toBe($envelope->toJson())
            ->and($message->get('message_id'))->toBe($event->id)
            ->and($message->get('type'))->toBe($event->event_name)
            ->and($message->get('content_type'))->toBe('application/json')
            ->and($message->get('delivery_mode'))->toBe(2)
            ->and($message->get('correlation_id'))->toBe($event->correlation_id)
            ->and($message->get('app_id'))->toBe('platform')
            ->and($message->get('timestamp'))->toBe($event->occurred_at->getTimestamp())
            ->and($message->get('application_headers')->getNativeData())->toEqualCanonicalizing(['x-aether-version' => 1, 'x-aether-attempt' => 1])
            ->and($message->getRoutingKey())->toBe('platform.system.test')
            ->and($channel->basic_get($connection->topology()->queue('outbox.probe'), true))->toBeNull();
    } finally {
        $connection->closeChannel($channel);
    }
});

it('commits a broker failure without throwing and publishes after the retry delay', function () {
    $event = ($this->recordOutbox)();
    config(['platform.events.connection.port' => 1, 'platform.events.connection.timeout' => 0.5]);
    $connection = app(RabbitMqConnection::class);
    $connection->close();
    $publish = app(PublishPendingOutbox::class);
    expect($publish->execute())->toBe(0);
    $event->refresh();
    expect($event->status())->toBe('retrying')
        ->and($event->attempts)->toBe(1)
        ->and($event->last_error)->not->toBeNull()
        ->and(mb_strlen($event->last_error))->toBeLessThanOrEqual(500)
        ->and($event->last_error)->not->toContain("\n", "\r", (string) $this->brokerSettings['password'])
        ->and($event->available_at->isFuture())->toBeTrue()
        ->and($publish->execute())->toBe(0);

    config(['platform.events.connection' => $this->brokerSettings]);
    $connection->close();
    $this->travel((int) config('platform.events.outbox.retry_base_seconds') + 1)->seconds();
    expect($publish->execute())->toBe(1)->and($event->fresh()->status())->toBe('published');
    $channel = $connection->channel();
    try {
        expect($channel->basic_get($connection->topology()->queue('outbox.probe'), true)->get('message_id'))->toBe($event->id);
    } finally {
        $connection->closeChannel($channel);
    }
});

it('sanitizes and caps broker errors, backs off exponentially and leaves the rest of the batch untouched', function () {
    $first = ($this->recordOutbox)();
    $first->occurred_at = now()->subMinute();
    $first->save();
    $second = ($this->recordOutbox)();
    $password = (string) config('platform.events.connection.password');
    $this->mock(EventPublisher::class, function ($mock) use ($password): void {
        $mock->shouldReceive('publish')->twice()->andThrow(new RuntimeException("Fallo {$password}\r\n".str_repeat('x', 700)));
    });
    config(['platform.events.outbox.retry_base_seconds' => 5, 'platform.events.outbox.retry_max_seconds' => 7]);
    $this->travelTo(now()->utc()->startOfSecond());
    $publish = app(PublishPendingOutbox::class);
    expect($publish->execute())->toBe(0);
    $first->refresh();
    expect($first->last_error)->toStartWith('RuntimeException: Fallo [oculto]')
        ->and($first->last_error)->not->toContain("\r", "\n", $password)
        ->and(mb_strlen($first->last_error))->toBe(500)
        ->and($first->available_at->toISOString())->toBe(now()->addSeconds(5)->toISOString())
        ->and($second->fresh()->attempts)->toBe(0);
    $this->travel(5)->seconds();
    expect($publish->execute())->toBe(0)
        ->and($first->fresh()->attempts)->toBe(2)
        ->and($first->fresh()->available_at->toISOString())->toBe(now()->addSeconds(7)->toISOString())
        ->and($second->fresh()->attempts)->toBe(0);
});

it('commits earlier confirmed publications when a later message in the batch fails', function () {
    $first = ($this->recordOutbox)();
    $first->occurred_at = now()->subMinute();
    $first->save();
    $second = ($this->recordOutbox)();
    $publisher = new EventPublisher(app(RabbitMqConnection::class));
    $this->mock(EventPublisher::class, function ($mock) use ($publisher, $first): void {
        $mock->shouldReceive('publish')->twice()->andReturnUsing(function (Envelope $envelope) use ($publisher, $first): void {
            if ($envelope->id !== $first->id) {
                throw new RuntimeException('Fallo del segundo mensaje.');
            }
            $publisher->publish($envelope);
        });
    });
    expect(app(PublishPendingOutbox::class)->execute())->toBe(1)
        ->and($first->fresh()->status())->toBe('published')
        ->and($second->fresh()->status())->toBe('retrying');
});

it('honors the batch size and does not publish events scheduled in the future', function () {
    $first = ($this->recordOutbox)();
    $second = ($this->recordOutbox)();
    $future = ($this->recordOutbox)();
    $future->available_at = now()->addHour();
    $future->save();
    config(['platform.events.outbox.batch' => 1]);
    $publish = app(PublishPendingOutbox::class);
    expect($publish->execute())->toBe(1)->and($publish->execute())->toBe(1)->and($publish->execute())->toBe(0)
        ->and($first->fresh()->status())->toBe('published')
        ->and($second->fresh()->status())->toBe('published')
        ->and($future->fresh()->status())->toBe('pending');
});

it('drains all available batches with once and succeeds when invoked again', function () {
    ($this->recordOutbox)();
    ($this->recordOutbox)();
    ($this->recordOutbox)();
    config(['platform.events.outbox.batch' => 1]);
    $this->artisan('aether:outbox:publish', ['--once' => true])->assertSuccessful();
    expect(OutboxMessage::whereNotNull('published_at')->count())->toBe(3);
    $this->artisan('aether:outbox:publish', ['--once' => true])->assertSuccessful();
});

it('returns failure from once on a broker outage and leaves the event recoverable', function () {
    $event = ($this->recordOutbox)();
    config(['platform.events.connection.port' => 1, 'platform.events.connection.timeout' => 0.5]);
    app(RabbitMqConnection::class)->close();
    $this->artisan('aether:outbox:publish', ['--once' => true])->assertExitCode(1);
    expect($event->fresh()->status())->toBe('retrying');
    config(['platform.events.connection' => $this->brokerSettings]);
    app(RabbitMqConnection::class)->close();
    $this->travel((int) config('platform.events.outbox.retry_base_seconds') + 1)->seconds();
    $this->artisan('aether:outbox:publish', ['--once' => true])->assertSuccessful();
    expect($event->fresh()->status())->toBe('published');
});

it('declares topology idempotently and fresh deletes queued messages', function () {
    ($this->recordOutbox)();
    expect(app(PublishPendingOutbox::class)->execute())->toBe(1);
    $this->artisan('aether:events:setup')->assertSuccessful();
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $declared = $channel->queue_declare($connection->topology()->queue('outbox.probe'), true);
        expect($declared[1])->toBe(1);
    } finally {
        $connection->closeChannel($channel);
    }
    $this->artisan('aether:events:setup', ['--fresh' => true])->assertSuccessful();
    $channel = $connection->channel();
    try {
        expect($channel->basic_get($connection->topology()->queue('outbox.probe'), true))->toBeNull();
    } finally {
        $connection->closeChannel($channel);
    }
});
