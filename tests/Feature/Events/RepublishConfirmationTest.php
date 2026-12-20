<?php

use Illuminate\Support\Str;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\MessageProcessor;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Exceptions\BrokerUnavailable;

it('acknowledges the original only after a positive and routable republication', function (bool $reprocess, string $outcome) {
    $consumer = 'platform.diagnostics';
    $topology = app(RabbitMqConnection::class)->topology();
    $messageId = (string) Str::uuid7();
    $message = (new AMQPMessage('invalid event', ['message_id' => $messageId]))->setDeliveryTag(1);
    $source = Mockery::mock(AMQPChannel::class);
    $publisher = $reprocess ? $source : Mockery::mock(AMQPChannel::class);
    $queue = $reprocess ? $topology->queue($consumer) : $topology->deadQueue($consumer);

    $connection = Mockery::mock(RabbitMqConnection::class);
    $connection->shouldReceive('topology')->once()->andReturn($topology);
    $connection->shouldReceive('channel')->once()->andReturn($publisher);
    $connection->shouldReceive('closeChannel')->once()->with($publisher);
    if ($reprocess) {
        $source->shouldReceive('queue_declare')->with($topology->deadQueue($consumer), true)->once()
            ->andReturn([$topology->deadQueue($consumer), 1, 0]);
        $source->shouldReceive('basic_get')->with($topology->deadQueue($consumer), false)->once()->andReturn($message);
        $connection->shouldReceive('close')->times($outcome === 'ack' ? 0 : 1);
    }

    $handlers = [];
    foreach (['ack' => 'set_ack_handler', 'nack' => 'set_nack_handler', 'return' => 'set_return_listener'] as $name => $method) {
        $publisher->shouldReceive($method)->once()->andReturnUsing(function (callable $handler) use (&$handlers, $name): void {
            $handlers[$name] = $handler;
        });
    }
    $publisher->shouldReceive('confirm_select')->once();
    $publisher->shouldReceive('basic_publish')->once()->with(Mockery::type(AMQPMessage::class), '', $queue, true);
    $publisher->shouldReceive('wait_for_pending_acks_returns')->once()->globally()->ordered()
        ->andReturnUsing(function () use ($outcome, &$handlers): void {
            if ($outcome === 'timeout') {
                throw new AMQPTimeoutException('Tiempo de confirmación agotado.');
            }
            if ($outcome === 'return') {
                $handlers['return']();
                $handlers['ack']();
            } elseif (isset($handlers[$outcome])) {
                $handlers[$outcome]();
            }
        });
    $source->shouldReceive('basic_ack')->with(1)->times($outcome === 'ack' ? 1 : 0)->globally()->ordered();

    $republish = $reprocess
        ? fn () => (new DeadLetters($connection))->reprocess($consumer, $messageId)
        : fn () => (new MessageProcessor($connection))->process($consumer, $message, $source);

    if ($outcome === 'ack') {
        expect($republish())->toBe($reprocess ? true : MessageProcessor::DEAD);
    } else {
        expect($republish)->toThrow(BrokerUnavailable::class);
    }
})->with([
    'quarantine malformed event' => [false],
    'reprocess dead letter' => [true],
])->with(['ack', 'nack', 'return', 'missing', 'timeout']);
