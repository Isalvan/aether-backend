<?php

use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Audit\Models\AuditEntry;
use Platform\Events\Broker\ConsumerWorker;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;
use Platform\Events\Models\ConsumedMessage;
use Platform\Events\Models\OutboxMessage;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

class FailedMessagesObservableConsumer implements EventConsumer
{
    public function handle(Envelope $envelope): void
    {
        app(RecordAuditEntry::class)->execute('tests.failed.handled', metadata: ['event_id' => $envelope->id]);
    }
}

function failedMessagesSignIn(User $user): void
{
    Auth::forgetGuards();
    test()->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
}

function failedMessagesEnvelope(): Envelope
{
    return new Envelope(
        id: (string) Str::uuid7(), name: 'tests.failed', version: 1, producer: 'platform',
        occurredAt: CarbonImmutable::now('UTC'), correlationId: (string) Str::uuid7(),
        aggregateType: 'test', aggregateId: (string) Str::uuid7(), userId: null,
        payload: ['synthetic' => 'payload-must-not-be-listed'],
    );
}

function failedMessagesPublish(Envelope $envelope, bool $dead = true, string $consumer = 'tests.failed'): void
{
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $channel->confirm_select();
        $channel->basic_publish(new AMQPMessage($envelope->toJson(), [
            'message_id' => $envelope->id, 'type' => $envelope->name, 'delivery_mode' => 2,
            'content_type' => 'application/json', 'app_id' => $envelope->producer,
            'correlation_id' => $envelope->correlationId,
            'application_headers' => new AMQPTable([
                'x-aether-version' => 1, 'x-aether-attempt' => 3,
                'x-aether-error' => 'RuntimeException: fallo sintético',
                'x-aether-failed-at' => now()->utc()->toISOString(), 'x-aether-reprocessed' => 1,
            ]),
        ]), '', $dead ? $connection->topology()->deadQueue($consumer) : $connection->topology()->queue($consumer));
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
            'tests.failed' => ['handler' => FailedMessagesObservableConsumer::class, 'events' => ['tests.failed']],
            'tests.other' => ['handler' => FailedMessagesObservableConsumer::class, 'events' => ['tests.other']],
        ],
    ]);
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
    }
});

it('returns failure metadata without the payload and leaves the queue intact', function () {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    $envelope = failedMessagesEnvelope();
    failedMessagesPublish($envelope);
    failedMessagesPublish(failedMessagesEnvelope(), consumer: 'tests.other');
    $response = $this->getJson('/api/v1/admin/events/failed?consumer=tests.failed')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.truncated', false)
        ->assertJsonPath('data.0.message_id', $envelope->id)->assertJsonPath('data.0.consumer', 'tests.failed')
        ->assertJsonPath('data.0.event_name', 'tests.failed')->assertJsonPath('data.0.event_version', 1)
        ->assertJsonPath('data.0.producer', 'platform')->assertJsonPath('data.0.user_id', null)
        ->assertJsonPath('data.0.correlation_id', $envelope->correlationId)
        ->assertJsonPath('data.0.attempts', 3)->assertJsonPath('data.0.reprocessed', 1)
        ->assertJsonPath('data.0.error', 'RuntimeException: fallo sintético');
    expect(array_keys($response->json('data.0')))->toBe([
        'message_id', 'consumer', 'event_name', 'event_version', 'producer', 'user_id', 'correlation_id',
        'occurred_at', 'failed_at', 'attempts', 'error', 'reprocessed',
    ])->and($response->getContent())->not->toContain('payload-must-not-be-listed');
    $this->getJson('/api/v1/admin/events/failed')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(2, 'data');
    expect(app(DeadLetters::class)->counts()['tests.failed']['failed'])->toBe(1)
        ->and(AuditEntry::count())->toBe(0);
});

it('reprocesses and discards only the selected failure and audits without a target', function () {
    $admin = UserFactory::new()->admin()->create();
    failedMessagesSignIn($admin);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25']);
    $reprocess = failedMessagesEnvelope();
    $discard = failedMessagesEnvelope();
    $keep = failedMessagesEnvelope();
    foreach ([$keep, $reprocess, $discard] as $envelope) {
        failedMessagesPublish($envelope);
    }
    $this->postJson('/api/v1/admin/events/failed/tests.failed/'.$reprocess->id.'/reprocess')->assertOk()
        ->assertExactJson(['data' => ['message_id' => $reprocess->id, 'consumer' => 'tests.failed']]);
    $this->deleteJson('/api/v1/admin/events/failed/tests.failed/'.$discard->id)->assertNoContent();
    $entries = AuditEntry::orderBy('created_at')->orderBy('id')->get();
    expect($entries)->toHaveCount(2);
    foreach (['events.message.reprocessed' => $reprocess->id, 'events.message.discarded' => $discard->id] as $action => $id) {
        $entry = $entries->firstWhere('action', $action);
        expect($entry->actor_user_id)->toBe($admin->id)->and($entry->actor_type)->toBe('user')
            ->and($entry->target_type)->toBeNull()->and($entry->target_id)->toBeNull()
            ->and($entry->ip_address)->toBe('192.0.2.25')->and($entry->metadata)->toEqualCanonicalizing([
                'consumer' => 'tests.failed', 'message_id' => $id, 'event_name' => 'tests.failed',
            ]);
    }
    expect(app(DeadLetters::class)->list('tests.failed')['items'][0]['message_id'])->toBe($keep->id);
    app(ConsumerWorker::class)->run(['tests.failed'], maxMessages: 1, maxSeconds: 10, stopWhenEmpty: true);
    expect(ConsumedMessage::where('message_id', $reprocess->id)->count())->toBe(1)
        ->and(AuditEntry::where('action', 'tests.failed.handled')->count())->toBe(1);
});

it('limits the failure endpoint to one hundred items per consumer with the full queue total', function () {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    $connection = app(RabbitMqConnection::class);
    $channel = $connection->channel();
    try {
        $channel->confirm_select();
        for ($index = 0; $index < 101; $index++) {
            $envelope = failedMessagesEnvelope();
            $channel->basic_publish(new AMQPMessage($envelope->toJson(), [
                'message_id' => $envelope->id, 'delivery_mode' => 2,
            ]), '', $connection->topology()->deadQueue('tests.failed'));
        }
        $channel->wait_for_pending_acks(3);
    } finally {
        $connection->closeChannel($channel);
    }
    $this->getJson('/api/v1/admin/events/failed')->assertOk()->assertJsonCount(100, 'data')
        ->assertJsonPath('meta.total', 101)->assertJsonPath('meta.truncated', true);
    expect(app(DeadLetters::class)->counts()['tests.failed']['failed'])->toBe(101);
});

it('rejects unknown consumers and invalid list filters', function (mixed $consumer) {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    $this->getJson('/api/v1/admin/events/failed?'.http_build_query(['consumer' => $consumer]))
        ->assertUnprocessable()->assertJsonValidationErrors('consumer');
    expect(AuditEntry::count())->toBe(0);
})->with([['unknown'], [['tests.failed']]]);

it('returns 404 for an absent message or consumer and does not audit', function (string $method, string $consumer) {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    $url = '/api/v1/admin/events/failed/'.$consumer.'/'.Str::uuid7();
    if ($method === 'post') {
        $this->postJson($url.'/reprocess')->assertNotFound();
    } else {
        $this->deleteJson($url)->assertNotFound();
    }
    expect(AuditEntry::count())->toBe(0);
})->with([['post', 'tests.failed'], ['delete', 'tests.failed'], ['post', 'unknown'], ['delete', 'unknown']]);

it('restricts the route parameters to consumer names and UUIDs', function (string $consumer, string $id) {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    $url = '/api/v1/admin/events/failed/'.$consumer.'/'.$id;
    $this->postJson($url.'/reprocess')->assertNotFound();
    $this->deleteJson($url)->assertNotFound();
})->with([['tests.failed', 'not-a-uuid'], ['InvalidConsumer', '01900000-0000-7000-8000-000000000001']]);

it('requires a valid session on every events endpoint', function (string $method, string $path) {
    Auth::forgetGuards();
    match ($method) {
        'get' => $this->getJson($path)->assertUnauthorized(),
        'post' => $this->postJson($path)->assertUnauthorized(),
        'delete' => $this->deleteJson($path)->assertUnauthorized(),
    };
})->with([
    ['get', '/api/v1/admin/events/summary'], ['get', '/api/v1/admin/events/failed'],
    ['post', '/api/v1/admin/events/failed/tests.failed/01900000-0000-7000-8000-000000000001/reprocess'],
    ['delete', '/api/v1/admin/events/failed/tests.failed/01900000-0000-7000-8000-000000000001'],
]);

it('forbids a non administrator on every events endpoint', function (string $method, string $path) {
    failedMessagesSignIn(UserFactory::new()->create());
    match ($method) {
        'get' => $this->getJson($path)->assertForbidden(),
        'post' => $this->postJson($path)->assertForbidden(),
        'delete' => $this->deleteJson($path)->assertForbidden(),
    };
})->with([
    ['get', '/api/v1/admin/events/summary'], ['get', '/api/v1/admin/events/failed'],
    ['post', '/api/v1/admin/events/failed/tests.failed/01900000-0000-7000-8000-000000000001/reprocess'],
    ['delete', '/api/v1/admin/events/failed/tests.failed/01900000-0000-7000-8000-000000000001'],
]);

it('responds with 503 without technical details when the broker is unavailable', function (string $method) {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    config(['platform.events.connection.port' => 1]);
    app(RabbitMqConnection::class)->close();
    $url = '/api/v1/admin/events/failed/tests.failed/'.Str::uuid7();
    $response = match ($method) {
        'get' => $this->getJson('/api/v1/admin/events/failed'),
        'post' => $this->postJson($url.'/reprocess'),
        'delete' => $this->deleteJson($url),
    };
    $response->assertStatus(503)->assertExactJson(['message' => 'El broker de mensajes no está disponible.']);
    expect(AuditEntry::count())->toBe(0);
})->with(['get', 'post', 'delete']);

it('summarizes outbox statuses and consumer queue counts', function () {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    $envelope = failedMessagesEnvelope();
    foreach ([[0, null], [1, null], [2, now()->utc()]] as [$attempts, $publishedAt]) {
        OutboxMessage::forceCreate([
            'id' => (string) Str::uuid7(), 'event_name' => $envelope->name, 'event_version' => 1,
            'producer' => 'platform', 'aggregate_type' => 'test', 'aggregate_id' => $envelope->aggregateId,
            'user_id' => null, 'correlation_id' => $envelope->correlationId, 'payload' => [],
            'occurred_at' => now()->utc(), 'available_at' => now()->utc(), 'published_at' => $publishedAt,
            'attempts' => $attempts,
        ]);
    }
    failedMessagesPublish($envelope);
    failedMessagesPublish(failedMessagesEnvelope(), dead: false);
    $this->getJson('/api/v1/admin/events/summary')->assertOk()->assertExactJson(['data' => [
        'broker' => ['reachable' => true],
        'outbox' => ['pending' => 1, 'retrying' => 1, 'published' => 1],
        'consumers' => [
            ['name' => 'tests.failed', 'events' => ['tests.failed'], 'queued' => 1, 'failed' => 1],
            ['name' => 'tests.other', 'events' => ['tests.other'], 'queued' => 0, 'failed' => 0],
        ],
    ]]);
});

it('returns a successful summary with unknown queue counts when the broker is unavailable', function () {
    failedMessagesSignIn(UserFactory::new()->admin()->create());
    config(['platform.events.connection.port' => 1]);
    app(RabbitMqConnection::class)->close();
    $this->getJson('/api/v1/admin/events/summary')->assertOk()->assertExactJson(['data' => [
        'broker' => ['reachable' => false],
        'outbox' => ['pending' => 0, 'retrying' => 0, 'published' => 0],
        'consumers' => [
            ['name' => 'tests.failed', 'events' => ['tests.failed'], 'queued' => null, 'failed' => null],
            ['name' => 'tests.other', 'events' => ['tests.other'], 'queued' => null, 'failed' => null],
        ],
    ]]);
});
