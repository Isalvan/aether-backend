<?php

namespace Platform\Events\Broker;

use InvalidArgumentException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use Platform\Events\Exceptions\BrokerUnavailable;

class ConsumerWorker
{
    public function __construct(private RabbitMqConnection $connection, private MessageProcessor $processor) {}

    /**
     * @param  list<string>  $consumers
     * @param  (callable(): bool)|null  $shouldStop
     */
    public function run(array $consumers, int $maxMessages = 0, int $maxSeconds = 0, bool $stopWhenEmpty = false, ?callable $shouldStop = null): int
    {
        $topology = $this->connection->topology();
        foreach ($consumers as $consumer) {
            if (! $topology->hasConsumer($consumer)) {
                throw new InvalidArgumentException("El consumidor [{$consumer}] no está registrado.");
            }
        }
        if ($consumers === []) {
            return 0;
        }

        $started = microtime(true);
        $processed = 0;
        $channel = null;
        $stop = function () use (&$processed, $maxMessages, $maxSeconds, $started, $shouldStop): bool {
            // @phpstan-ignore greaterOrEqual.alwaysFalse, booleanAnd.alwaysFalse ($processed se captura por referencia)
            return ($maxMessages > 0 && $processed >= $maxMessages)
                || ($maxSeconds > 0 && microtime(true) - $started >= $maxSeconds)
                || ($shouldStop !== null && $shouldStop());
        };

        try {
            while (! $stop()) {
                try {
                    if ($channel === null) {
                        $this->connection->declareTopology();
                        $channel = $this->connection->channel();
                    }
                    $empty = true;
                    foreach ($consumers as $consumer) {
                        if ($stop()) {
                            break;
                        }
                        $message = $channel->basic_get($topology->queue($consumer), false);
                        if ($message === null) {
                            continue;
                        }
                        $empty = false;
                        $this->processor->process($consumer, $message, $channel);
                        $processed++;
                    }
                    if ($empty) {
                        if ($stopWhenEmpty) {
                            break;
                        }
                        $this->pause(0.25, $stop);
                    }
                } catch (AMQPExceptionInterface|BrokerUnavailable $exception) {
                    $channel = null;
                    $this->connection->close();
                    if ($stopWhenEmpty) {
                        throw $exception;
                    }
                    $this->pause(2, $stop);
                }
            }
        } finally {
            if ($channel instanceof AMQPChannel) {
                $this->connection->closeChannel($channel);
            }
            $this->connection->close();
        }

        return $processed;
    }

    /** @param  callable(): bool  $shouldStop */
    private function pause(float $seconds, callable $shouldStop): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until && ! $shouldStop()) {
            usleep((int) (min(0.05, max(0, $until - microtime(true))) * 1_000_000));
        }
    }
}
