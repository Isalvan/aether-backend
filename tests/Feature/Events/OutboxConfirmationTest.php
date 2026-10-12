<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use Platform\Events\Broker\EventPublisher;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Envelope;

it('requires a positive broker confirmation and always closes the publication channel', function (string $outcome) {
    $envelope = new Envelope(
        (string) Str::uuid7(), 'platform.system.test', 1, 'platform', CarbonImmutable::now()->utc(),
        (string) Str::uuid7(), 'user', (string) Str::uuid7(), null, []
    );
    $channel = Mockery::mock(AMQPChannel::class);
    $ack = null;
    $nack = null;
    $message = null;
    $channel->shouldReceive('set_ack_handler')->once()->andReturnUsing(function (callable $handler) use (&$ack): void {
        $ack = $handler;
    });
    $channel->shouldReceive('set_nack_handler')->once()->andReturnUsing(function (callable $handler) use (&$nack): void {
        $nack = $handler;
    });
    $channel->shouldReceive('confirm_select')->once();
    $channel->shouldReceive('basic_publish')->once()->andReturnUsing(function (AMQPMessage $published, string $exchange, string $routingKey) use (&$message, $envelope): void {
        $message = $published;
        expect($published->getBody())->toBe($envelope->toJson())
            ->and($routingKey)->toBe($envelope->name);
    });
    $channel->shouldReceive('wait_for_pending_acks')->once()->with(Mockery::on(fn ($timeout): bool => $timeout > 0))
        ->andReturnUsing(function () use ($outcome, &$ack, &$nack, &$message): void {
            if ($outcome === 'ack') {
                $ack($message);
            } elseif ($outcome === 'nack') {
                $nack($message);
            } elseif ($outcome === 'timeout') {
                throw new RuntimeException('Tiempo de confirmación agotado.');
            }
        });
    $connection = Mockery::mock(RabbitMqConnection::class);
    $connection->shouldReceive('channel')->once()->andReturn($channel);
    $connection->shouldReceive('topology')->once()->andReturn(app(RabbitMqConnection::class)->topology());
    $connection->shouldReceive('closeChannel')->once()->with($channel);
    $publish = fn () => (new EventPublisher($connection))->publish($envelope);
    if ($outcome === 'ack') {
        $publish();
    } else {
        expect($publish)->toThrow(RuntimeException::class);
    }
})->with(['ack', 'nack', 'missing', 'timeout']);
