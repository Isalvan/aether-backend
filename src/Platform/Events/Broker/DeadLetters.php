<?php

namespace Platform\Events\Broker;

use InvalidArgumentException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Platform\Events\Envelope;
use Platform\Events\Exceptions\BrokerUnavailable;

class DeadLetters
{
    public function __construct(private RabbitMqConnection $connection) {}

    /** @return array{items: list<array<string, mixed>>, total: int, truncated: bool} */
    public function list(?string $consumer = null, int $limitPerConsumer = 100): array
    {
        $topology = $this->connection->topology();
        $consumers = $consumer === null ? $topology->consumers() : [$consumer];
        foreach ($consumers as $name) {
            $topology->deadQueue($name);
        }

        return $this->withChannel(function (AMQPChannel $channel) use ($topology, $consumers, $limitPerConsumer): array {
            $items = [];
            $total = 0;
            foreach ($consumers as $name) {
                $queue = $topology->deadQueue($name);
                $count = $this->count($channel, $queue);
                $total += $count;
                for ($index = 0; $index < min($count, max(0, $limitPerConsumer)); $index++) {
                    $message = $channel->basic_get($queue, false);
                    if ($message === null) {
                        break;
                    }
                    $items[] = $this->item($name, $message);
                }
            }

            // Ningún ack: cerrar el canal devuelve las entregas a sus colas.
            return ['items' => $items, 'total' => $total, 'truncated' => count($items) < $total];
        });
    }

    public function reprocess(string $consumer, string $messageId): bool
    {
        return $this->remove($consumer, $messageId, true);
    }

    public function discard(string $consumer, string $messageId): bool
    {
        return $this->remove($consumer, $messageId, false);
    }

    /** @return array<string, array{queued: int, failed: int}> */
    public function counts(): array
    {
        $topology = $this->connection->topology();

        return $this->withChannel(function (AMQPChannel $channel) use ($topology): array {
            $counts = [];
            foreach ($topology->consumers() as $consumer) {
                $counts[$consumer] = [
                    'queued' => $this->count($channel, $topology->queue($consumer)),
                    'failed' => $this->count($channel, $topology->deadQueue($consumer)),
                ];
            }

            return $counts;
        });
    }

    private function remove(string $consumer, string $messageId, bool $reprocess): bool
    {
        $topology = $this->connection->topology();
        $queue = $topology->deadQueue($consumer);

        return $this->withChannel(function (AMQPChannel $channel) use ($topology, $consumer, $queue, $messageId, $reprocess): bool {
            $count = min(1000, $this->count($channel, $queue));
            for ($index = 0; $index < $count; $index++) {
                $message = $channel->basic_get($queue, false);
                if ($message === null) {
                    break;
                }
                if ($this->item($consumer, $message)['message_id'] !== $messageId) {
                    continue;
                }
                if ($reprocess) {
                    $headers = $this->headers($message);
                    $headers['x-aether-attempt'] = 1;
                    $headers['x-aether-reprocessed'] = max(0, (int) ($headers['x-aether-reprocessed'] ?? 0)) + 1;
                    unset($headers['x-aether-error'], $headers['x-aether-failed-at']);
                    $this->publish($channel, $topology->queue($consumer), $message, $headers);
                }
                $channel->basic_ack($message->getDeliveryTag());

                return true;
            }

            return false;
        });
    }

    private function count(AMQPChannel $channel, string $queue): int
    {
        $declaration = $channel->queue_declare($queue, true);

        return (int) $declaration[1];
    }

    /** @return array<string, mixed> */
    private function headers(AMQPMessage $message): array
    {
        return $message->has('application_headers') ? $message->get('application_headers')->getNativeData() : [];
    }

    /** @return array<string, mixed> */
    private function item(string $consumer, AMQPMessage $message): array
    {
        $headers = $this->headers($message);
        try {
            $envelope = Envelope::fromJson($message->getBody());
        } catch (InvalidArgumentException) {
            $envelope = null;
        }

        return [
            'message_id' => $envelope->id ?? ($message->has('message_id') ? $message->get('message_id') : null),
            'consumer' => $consumer,
            'event_name' => $envelope->name ?? ($message->has('type') ? $message->get('type') : null),
            'event_version' => $envelope->version ?? ($headers['x-aether-version'] ?? null),
            'producer' => $envelope->producer ?? ($message->has('app_id') ? $message->get('app_id') : null),
            'user_id' => $envelope?->userId,
            'correlation_id' => $envelope->correlationId ?? ($message->has('correlation_id') ? $message->get('correlation_id') : null),
            'occurred_at' => $envelope?->occurredAt->toISOString(),
            'failed_at' => $headers['x-aether-failed-at'] ?? null,
            'attempts' => max(1, (int) ($headers['x-aether-attempt'] ?? 1)),
            'error' => $headers['x-aether-error'] ?? null,
            'reprocessed' => max(0, (int) ($headers['x-aether-reprocessed'] ?? 0)),
        ];
    }

    /** @param  array<string, mixed>  $headers */
    private function publish(AMQPChannel $channel, string $queue, AMQPMessage $message, array $headers): void
    {
        $properties = $message->get_properties();
        unset($properties['expiration']);
        $properties['delivery_mode'] = AMQPMessage::DELIVERY_MODE_PERSISTENT;
        $properties['application_headers'] = new AMQPTable($headers);
        $confirmed = false;
        $rejected = false;
        $channel->confirm_select();
        $channel->set_ack_handler(function () use (&$confirmed): void {
            $confirmed = true;
        });
        $channel->set_nack_handler(function () use (&$rejected): void {
            $rejected = true;
        });
        $channel->set_return_listener(function () use (&$rejected): void {
            $rejected = true;
        });
        $channel->basic_publish(new AMQPMessage($message->getBody(), $properties), '', $queue, true);
        $channel->wait_for_pending_acks_returns((float) config('platform.events.connection.timeout', 3));
        if (! $confirmed || $rejected) {
            throw new BrokerUnavailable;
        }
    }

    /**
     * @template T
     *
     * @param  callable(AMQPChannel): T  $operation
     * @return T
     */
    private function withChannel(callable $operation): mixed
    {
        $channel = null;
        try {
            $channel = $this->connection->channel();

            return $operation($channel);
        } catch (AMQPExceptionInterface|BrokerUnavailable $exception) {
            $this->connection->close();

            throw new BrokerUnavailable($exception);
        } finally {
            if ($channel !== null) {
                $this->connection->closeChannel($channel);
            }
        }
    }
}
