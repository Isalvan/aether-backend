<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Events\Actions\DiscardFailedMessage;
use Platform\Events\Actions\PruneEventRecords;
use Platform\Events\Actions\PublishPendingOutbox;
use Platform\Events\Actions\RecordOutboxMessage;
use Platform\Events\Broker\ConsumerWorker;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;
use Platform\Events\Exceptions\FailedMessageNotFound;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;

uses(RefreshDatabase::class);

class HardeningNoopConsumer implements EventConsumer
{
    public function handle(Envelope $envelope): void {}
}

beforeEach(function () {
    config(['platform.events.consumers' => [
        'tests.hardening' => ['handler' => HardeningNoopConsumer::class, 'events' => ['platform.system.test']],
    ]]);
    $connection = app(RabbitMqConnection::class);
    $connection->deleteTopology();
    $connection->declareTopology();
});

afterEach(function () {
    $connection = app(RabbitMqConnection::class);
    $connection->deleteTopology();
    $connection->close();
    $this->travelBack();
});

function hardeningEvent(): OutboxMessage
{
    return DB::transaction(fn () => app(RecordOutboxMessage::class)->execute('platform.system.test', 1, 'platform', 'user', (string) Str::uuid7()));
}

it('keeps the consumption record of an event that can still be published again', function () {
    config(['platform.events.retention_days' => 30]);
    $pending = hardeningEvent();
    $published = hardeningEvent();
    $published->published_at = now()->subDays(10);
    $published->save();
    foreach ([$pending, $published] as $event) {
        ConsumedMessage::create(['message_id' => $event->id, 'consumer' => 'tests.hardening', 'processed_at' => now()->subDays(60)]);
    }

    app(PruneEventRecords::class)->execute();

    expect(ConsumedMessage::where('message_id', $pending->id)->exists())->toBeTrue()
        ->and(ConsumedMessage::where('message_id', $published->id)->exists())->toBeFalse();
});

it('parks an unusable message without its expiration and with an identifier that administration can use', function () {
    $connection = app(RabbitMqConnection::class);
    $queue = $connection->topology()->queue('tests.hardening');
    $channel = $connection->channel();
    $channel->basic_publish(new AMQPMessage('esto no es un sobre', [
        'message_id' => 'no-es-un-uuid', 'expiration' => '60000', 'delivery_mode' => 2,
    ]), '', $queue);
    $connection->closeChannel($channel);

    expect(app(ConsumerWorker::class)->run(['tests.hardening'], maxMessages: 1, maxSeconds: 10, stopWhenEmpty: true))->toBe(1);

    $channel = $connection->channel();
    $parked = $channel->basic_get($connection->topology()->deadQueue('tests.hardening'), false);
    expect($parked)->not->toBeNull()
        ->and($parked->has('expiration'))->toBeFalse()
        ->and(Str::isUuid($parked->get('message_id')))->toBeTrue();
    $messageId = $parked->get('message_id');
    $connection->closeChannel($channel);

    expect(app(DeadLetters::class)->list('tests.hardening')['items'][0]['message_id'])->toBe($messageId)
        ->and(app(DeadLetters::class)->discard('tests.hardening', $messageId))->toBeTrue()
        ->and(app(DeadLetters::class)->list('tests.hardening')['total'])->toBe(0);
});

it('stops between messages of a batch and keeps what was already published', function () {
    hardeningEvent();
    hardeningEvent();
    hardeningEvent();
    $checks = 0;

    $published = app(PublishPendingOutbox::class)->execute(shouldStop: function () use (&$checks): bool {
        return ++$checks > 1;
    });

    expect($published)->toBe(1)
        ->and(OutboxMessage::whereNotNull('published_at')->count())->toBe(1)
        ->and(OutboxMessage::whereNull('published_at')->where('attempts', 0)->count())->toBe(2);
});

it('leaves an audited attempt when the broker fails during a discard', function () {
    $admin = UserFactory::new()->create();
    $connection = app(RabbitMqConnection::class);
    $id = (string) Str::uuid7();
    $channel = $connection->channel();
    $channel->basic_publish(new AMQPMessage('{}', ['message_id' => $id, 'type' => 'platform.system.test', 'delivery_mode' => 2]), '', $connection->topology()->deadQueue('tests.hardening'));
    $connection->closeChannel($channel);

    $deadLetters = new class($connection) extends DeadLetters
    {
        public function discard(string $consumer, string $messageId): bool
        {
            throw new RuntimeException('broker caído');
        }
    };
    $action = new DiscardFailedMessage($deadLetters, app(RecordAuditEntry::class));

    expect(fn () => $action->execute('tests.hardening', $id, $admin, '192.0.2.10'))->toThrow(RuntimeException::class);

    $entries = AuditEntry::where('action', 'events.message.discarded')->orderBy('created_at')->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('result')->sort()->values()->all())->toBe(['failure', 'success'])
        ->and($entries[0]->metadata['message_id'])->toBe($id);
    expect(app(DeadLetters::class)->list('tests.hardening')['total'])->toBe(1);
});

it('reports a message handled meanwhile as not found and records the failed attempt', function () {
    $admin = UserFactory::new()->create();
    $connection = app(RabbitMqConnection::class);
    $id = (string) Str::uuid7();
    $channel = $connection->channel();
    $channel->basic_publish(new AMQPMessage('{}', ['message_id' => $id, 'type' => 'platform.system.test', 'delivery_mode' => 2]), '', $connection->topology()->deadQueue('tests.hardening'));
    $connection->closeChannel($channel);

    $deadLetters = new class($connection) extends DeadLetters
    {
        public function discard(string $consumer, string $messageId): bool
        {
            return false;
        }
    };
    $action = new DiscardFailedMessage($deadLetters, app(RecordAuditEntry::class));

    expect(fn () => $action->execute('tests.hardening', $id, $admin))->toThrow(FailedMessageNotFound::class);
    expect(AuditEntry::where('action', 'events.message.discarded')->where('result', 'failure')->count())->toBe(1);
});
