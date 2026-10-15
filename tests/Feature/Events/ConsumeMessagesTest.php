<?php

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Events\Broker\ConsumerWorker;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\MessageProcessor;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Commands\ConsumeEventsCommand;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Correlation;
use Platform\Events\Envelope;
use Platform\Events\Exceptions\BrokerUnavailable;
use Platform\Events\Models\ConsumedMessage;

uses(RefreshDatabase::class);

class ConsumeObservableConsumer implements EventConsumer
{
    public static int $calls = 0;

    public static int $failures = 0;

    public static bool $sqlFailure = false;

    public static bool $pdoFailure = false;

    public function handle(Envelope $envelope): void
    {
        self::$calls++;
        expect(Correlation::current())->toBe($envelope->correlationId);
        app(RecordAuditEntry::class)->execute('tests.event.handled', metadata: ['event_id' => $envelope->id]);
        if (self::$sqlFailure || self::$pdoFailure) {
            $previous = new PDOException('SQLSTATE[23505]: synthetic-private-value');
            $previous->errorInfo = ['23505', 7, 'synthetic-private-value'];
            if (self::$pdoFailure) {
                throw $previous;
            }
            throw new QueryException('pgsql', 'insert into synthetic_private_table values (?)', ['synthetic-private-value'], $previous);
        }
        if (self::$calls <= self::$failures) {
            throw new RuntimeException("Fallo\n\t".str_repeat('á', 400));
        }
    }
}

function consumeEnvelope(): Envelope
{
    return new Envelope(
        id: (string) Str::uuid7(), name: 'tests.observable', version: 1, producer: 'platform',
        occurredAt: CarbonImmutable::now('UTC'), correlationId: (string) Str::uuid7(),
        aggregateType: 'test', aggregateId: (string) Str::uuid7(), userId: null,
        payload: ['synthetic' => 'payload-must-not-be-listed'],
    );
}

/** @param  array<string, mixed>  $headers */
function consumePublish(Envelope $envelope, ?string $queue = null, array $headers = []): void
{
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $channel->confirm_select();
        $channel->basic_publish(new AMQPMessage($envelope->toJson(), [
            'message_id' => $envelope->id, 'type' => $envelope->name,
            'delivery_mode' => 2, 'content_type' => 'application/json',
            'app_id' => $envelope->producer, 'correlation_id' => $envelope->correlationId,
            'application_headers' => new AMQPTable(['x-aether-version' => 1, ...$headers]),
        ]), $queue === null ? $connection->topology()->exchange() : '', $queue ?? $envelope->name);
        $channel->wait_for_pending_acks(3);
    } finally {
        $connection->closeChannel($channel);
    }
}

beforeEach(function () {
    config([
        'platform.events.prefix' => config('platform.events.prefix'),
        'platform.events.retry_delays' => [0, 0],
        'platform.events.consumers' => [
            'tests.observable' => ['handler' => ConsumeObservableConsumer::class, 'events' => ['tests.observable']],
            'tests.other' => ['handler' => ConsumeObservableConsumer::class, 'events' => ['tests.other']],
        ],
    ]);
    ConsumeObservableConsumer::$calls = 0;
    ConsumeObservableConsumer::$failures = 0;
    ConsumeObservableConsumer::$sqlFailure = false;
    ConsumeObservableConsumer::$pdoFailure = false;
    $this->brokerPort = config('platform.events.connection.port');
    $connection = app(RabbitMqConnection::class);
    $connection->close();
    $connection->deleteTopology();
    $connection->declareTopology();
});

afterEach(function () {
    config(['platform.events.connection.port' => $this->brokerPort]);
    $connection = app(RabbitMqConnection::class);
    $connection->close();
    try {
        $connection->deleteTopology();
    } finally {
        $connection->close();
        Correlation::forget();
    }
});

it('commits the effect and consumed marker once for two copies of the same event', function () {
    $envelope = consumeEnvelope();
    consumePublish($envelope);
    consumePublish($envelope);
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $processor = app(MessageProcessor::class);
        expect($processor->process('tests.observable', $channel->basic_get($connection->topology()->queue('tests.observable'), false), $channel))
            ->toBe(MessageProcessor::PROCESSED);
        expect($processor->process('tests.observable', $channel->basic_get($connection->topology()->queue('tests.observable'), false), $channel))
            ->toBe(MessageProcessor::DUPLICATE);
    } finally {
        $connection->closeChannel($channel);
    }
    expect(ConsumeObservableConsumer::$calls)->toBe(1)
        ->and(AuditEntry::where('action', 'tests.event.handled')->count())->toBe(1)
        ->and(ConsumedMessage::where('message_id', $envelope->id)->where('consumer', 'tests.observable')->count())->toBe(1)
        ->and(Context::has('correlation_id'))->toBeFalse();
});

it('rolls back every failure and exhausts exactly the configured deliveries', function () {
    ConsumeObservableConsumer::$failures = PHP_INT_MAX;
    $envelope = consumeEnvelope();
    consumePublish($envelope);
    $attempts = app(RabbitMqConnection::class)->topology()->maxAttempts();
    expect(app(ConsumerWorker::class)->run(['tests.observable'], maxMessages: $attempts, maxSeconds: 10))->toBe($attempts);
    $result = app(DeadLetters::class)->list('tests.observable');
    expect(ConsumeObservableConsumer::$calls)->toBe($attempts)
        ->and(ConsumedMessage::count())->toBe(0)->and(AuditEntry::count())->toBe(0)
        ->and($result['total'])->toBe(1)->and($result['items'][0]['attempts'])->toBe($attempts)
        ->and($result['items'][0]['failed_at'])->not->toBeNull()
        ->and($result['items'][0]['error'])->toStartWith('RuntimeException: Fallo ')
        ->and(mb_strlen($result['items'][0]['error']))->toBeLessThanOrEqual(500)
        ->and(preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $result['items'][0]['error']))->toBe(0)
        ->and(Context::has('correlation_id'))->toBeFalse();
});

it('retries once then commits only the successful effect', function () {
    ConsumeObservableConsumer::$failures = 1;
    consumePublish(consumeEnvelope());
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $message = $channel->basic_get($connection->topology()->queue('tests.observable'), false);
        expect(app(MessageProcessor::class)->process('tests.observable', $message, $channel))->toBe(MessageProcessor::RETRIED);
    } finally {
        $connection->closeChannel($channel);
    }
    expect(app(ConsumerWorker::class)->run(['tests.observable'], maxMessages: 1, maxSeconds: 10))->toBe(1)
        ->and(ConsumeObservableConsumer::$calls)->toBe(2)
        ->and(AuditEntry::count())->toBe(1)->and(ConsumedMessage::count())->toBe(1)
        ->and(app(DeadLetters::class)->list('tests.observable')['total'])->toBe(0);
});

it('sends an invalid envelope straight to the failure queue', function () {
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $channel->confirm_select();
        $channel->basic_publish(new AMQPMessage('{invalid', ['message_id' => (string) Str::uuid7(), 'delivery_mode' => 2]), '', $connection->topology()->queue('tests.observable'));
        $channel->wait_for_pending_acks(3);
        $message = $channel->basic_get($connection->topology()->queue('tests.observable'), false);
        expect(app(MessageProcessor::class)->process('tests.observable', $message, $channel))->toBe(MessageProcessor::DEAD);
    } finally {
        $connection->closeChannel($channel);
    }
    $failed = app(DeadLetters::class)->list('tests.observable');
    expect($failed['total'])->toBe(1)->and($failed['items'][0]['attempts'])->toBe(1)
        ->and($failed['items'][0]['error'])->toStartWith('InvalidArgumentException:')
        ->and(ConsumeObservableConsumer::$calls)->toBe(0)->and(ConsumedMessage::count())->toBe(0);
});

it('does not expose SQL or bindings in failure headers', function (bool $pdo) {
    ConsumeObservableConsumer::$sqlFailure = ! $pdo;
    ConsumeObservableConsumer::$pdoFailure = $pdo;
    consumePublish(consumeEnvelope());
    app(ConsumerWorker::class)->run(['tests.observable'], maxMessages: 3, maxSeconds: 10);
    expect(app(DeadLetters::class)->list('tests.observable')['items'][0]['error'])->toBe(($pdo ? 'PDOException' : 'QueryException').' SQLSTATE 23505')
        ->and(AuditEntry::count())->toBe(0)->and(ConsumedMessage::count())->toBe(0);
})->with([false, true]);

it('leaves the original unacknowledged when publication cannot be routed', function () {
    ConsumeObservableConsumer::$failures = PHP_INT_MAX;
    $envelope = consumeEnvelope();
    consumePublish($envelope);
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $channel->queue_delete($connection->topology()->retryQueue('tests.observable', 1));
        $message = $channel->basic_get($connection->topology()->queue('tests.observable'), false);
        expect(fn () => app(MessageProcessor::class)->process('tests.observable', $message, $channel))->toThrow(BrokerUnavailable::class);
    } finally {
        $connection->closeChannel($channel);
    }
    $connection->declareTopology();
    expect(app(DeadLetters::class)->counts()['tests.observable']['queued'])->toBe(1)
        ->and(AuditEntry::count())->toBe(0)->and(ConsumedMessage::count())->toBe(0);
});

it('does not repeat a committed effect when acknowledgement fails and the event is redelivered', function () {
    $envelope = consumeEnvelope();
    consumePublish($envelope);
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    $message = $channel->basic_get($connection->topology()->queue('tests.observable'), false);
    $channel->close();
    expect(fn () => app(MessageProcessor::class)->process('tests.observable', $message, $channel))->toThrow(Exception::class);
    expect(AuditEntry::count())->toBe(1)->and(ConsumedMessage::count())->toBe(1);
    expect(app(ConsumerWorker::class)->run(['tests.observable'], maxMessages: 1, maxSeconds: 10, stopWhenEmpty: true))->toBe(1)
        ->and(ConsumeObservableConsumer::$calls)->toBe(1)->and(AuditEntry::count())->toBe(1);
});

it('lists without removing messages, limits the snapshot and preserves other consumers', function () {
    $connection = app(RabbitMqConnection::class);
    consumePublish(consumeEnvelope(), $connection->topology()->deadQueue('tests.observable'));
    consumePublish(consumeEnvelope(), $connection->topology()->deadQueue('tests.observable'));
    consumePublish(consumeEnvelope(), $connection->topology()->deadQueue('tests.other'));
    $dead = app(DeadLetters::class);
    $result = $dead->list(limitPerConsumer: 1);
    expect($result['total'])->toBe(3)->and($result['items'])->toHaveCount(2)->and($result['truncated'])->toBeTrue()
        ->and($dead->list()['total'])->toBe(3)->and($dead->list()['items'])->toHaveCount(3)
        ->and(array_key_exists('payload', $result['items'][0]))->toBeFalse();
});

it('reprocesses with clean retry headers, applies once and preserves other failures', function () {
    $connection = app(RabbitMqConnection::class);
    $envelope = consumeEnvelope();
    $other = consumeEnvelope();
    $queue = $connection->topology()->deadQueue('tests.observable');
    consumePublish($other, $queue);
    consumePublish($envelope, $queue, [
        'x-aether-attempt' => 3, 'x-aether-error' => 'RuntimeException: synthetic',
        'x-aether-failed-at' => now()->utc()->toISOString(), 'x-aether-reprocessed' => 2,
    ]);
    $dead = app(DeadLetters::class);
    expect($dead->reprocess('tests.observable', $envelope->id))->toBeTrue();
    $channel = $connection->channel();
    try {
        $message = $channel->basic_get($connection->topology()->queue('tests.observable'), false);
        $headers = $message->get('application_headers')->getNativeData();
        expect($headers['x-aether-attempt'])->toBe(1)->and($headers['x-aether-reprocessed'])->toBe(3)
            ->and(array_key_exists('x-aether-error', $headers))->toBeFalse()
            ->and(array_key_exists('x-aether-failed-at', $headers))->toBeFalse();
        expect(app(MessageProcessor::class)->process('tests.observable', $message, $channel))->toBe(MessageProcessor::PROCESSED);
    } finally {
        $connection->closeChannel($channel);
    }
    // Una copia fallida de un evento ya aplicado conserva el registro de idempotencia.
    consumePublish($envelope, $queue);
    expect($dead->reprocess('tests.observable', $envelope->id))->toBeTrue();
    app(ConsumerWorker::class)->run(['tests.observable'], maxMessages: 1, maxSeconds: 10, stopWhenEmpty: true);
    expect(ConsumeObservableConsumer::$calls)->toBe(1)->and(AuditEntry::count())->toBe(1)
        ->and($dead->list('tests.observable')['items'][0]['message_id'])->toBe($other->id)
        ->and($dead->discard('tests.observable', $other->id))->toBeTrue()
        ->and($dead->discard('tests.observable', $other->id))->toBeFalse()
        ->and($dead->reprocess('tests.observable', $envelope->id))->toBeFalse()
        ->and($dead->list('tests.observable')['total'])->toBe(0);
});

it('polls consumers in turns and respects max messages', function () {
    consumePublish(consumeEnvelope());
    consumePublish(consumeEnvelope());
    consumePublish(consumeEnvelope(), app(RabbitMqConnection::class)->topology()->queue('tests.other'));
    expect(app(ConsumerWorker::class)->run(['tests.observable', 'tests.other'], maxMessages: 2, maxSeconds: 10))->toBe(2);
    $counts = app(DeadLetters::class)->counts();
    expect($counts['tests.observable']['queued'])->toBe(1)->and($counts['tests.other']['queued'])->toBe(0);
});

it('keeps every dead letter if the reprocess publication cannot be routed', function () {
    $connection = app(RabbitMqConnection::class);
    $selected = consumeEnvelope();
    consumePublish(consumeEnvelope(), $connection->topology()->deadQueue('tests.observable'));
    consumePublish($selected, $connection->topology()->deadQueue('tests.observable'));
    $channel = $connection->channel();
    try {
        $channel->queue_delete($connection->topology()->queue('tests.observable'));
    } finally {
        $connection->closeChannel($channel);
    }
    expect(fn () => app(DeadLetters::class)->reprocess('tests.observable', $selected->id))->toThrow(BrokerUnavailable::class);
    $connection->declareTopology();
    expect(app(DeadLetters::class)->counts()['tests.observable'])->toBe(['queued' => 0, 'failed' => 2]);
});

it('bounds the dead letter search to one thousand messages without acknowledging the rest', function () {
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    $last = consumeEnvelope();
    try {
        $channel->confirm_select();
        for ($index = 0; $index < 1001; $index++) {
            $envelope = $index === 1000 ? $last : consumeEnvelope();
            $channel->basic_publish(new AMQPMessage($envelope->toJson(), [
                'message_id' => $envelope->id, 'delivery_mode' => 2,
            ]), '', $connection->topology()->deadQueue('tests.observable'));
        }
        $channel->wait_for_pending_acks(10);
    } finally {
        $connection->closeChannel($channel);
    }
    expect(app(DeadLetters::class)->reprocess('tests.observable', $last->id))->toBeFalse()
        ->and(app(DeadLetters::class)->counts()['tests.observable'])->toBe(['queued' => 0, 'failed' => 1001]);
});

it('stops on empty queues, elapsed time and a stop callback', function () {
    $worker = app(ConsumerWorker::class);
    expect($worker->run(['tests.observable'], maxSeconds: 2, stopWhenEmpty: true))->toBe(0);
    $started = microtime(true);
    expect($worker->run(['tests.observable'], maxSeconds: 1))->toBe(0)
        ->and(microtime(true) - $started)->toBeLessThan(2.0);
    expect($worker->run(['tests.observable'], shouldStop: fn (): bool => true))->toBe(0);
});

it('bounds reconnection attempts by elapsed time and rethrows in once mode', function () {
    config(['platform.events.connection.port' => 1]);
    app(RabbitMqConnection::class)->close();
    $worker = app(ConsumerWorker::class);
    expect($worker->run(['tests.observable'], maxSeconds: 1))->toBe(0);
    expect(fn () => $worker->run(['tests.observable'], maxSeconds: 1, stopWhenEmpty: true))->toThrow(Exception::class);
});

it('validates command consumers and limits and consumes once', function () {
    app(Kernel::class)->registerCommand(app(ConsumeEventsCommand::class));
    $this->artisan('aether:events:consume', ['consumer' => ['unknown'], '--once' => true])->assertFailed();
    $this->artisan('aether:events:consume', ['--max-messages' => '-1', '--once' => true])->assertFailed();
    consumePublish(consumeEnvelope());
    $this->artisan('aether:events:consume', ['consumer' => ['tests.observable'], '--once' => true])->assertSuccessful();
    expect(ConsumedMessage::count())->toBe(1);
});
