<?php

namespace Platform\Events\Broker;

use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Platform\Events\Envelope;
use RuntimeException;

class EventPublisher
{
    public function __construct(private RabbitMqConnection $connection) {}

    public function publish(Envelope $envelope): void
    {
        $channel = $this->connection->channel();

        try {
            $confirmed = false;
            $rejected = false;
            $channel->set_ack_handler(function (AMQPMessage $message) use (&$confirmed): void {
                $confirmed = true;
            });
            $channel->set_nack_handler(function (AMQPMessage $message) use (&$rejected): void {
                $rejected = true;
            });
            $channel->confirm_select();
            $channel->basic_publish(new AMQPMessage($envelope->toJson(), [
                'message_id' => $envelope->id,
                'type' => $envelope->name,
                'content_type' => 'application/json',
                'delivery_mode' => 2,
                'correlation_id' => $envelope->correlationId,
                'app_id' => $envelope->producer,
                'timestamp' => $envelope->occurredAt->getTimestamp(),
                'application_headers' => new AMQPTable([
                    'x-aether-version' => $envelope->version,
                    'x-aether-attempt' => 1,
                ]),
            ]), $this->connection->topology()->exchange(), $envelope->name);
            $channel->wait_for_pending_acks(max(0.1, (float) config('platform.events.connection.timeout', 3)));

            if (! $confirmed || $rejected) {
                throw new RuntimeException('El broker no confirmó la publicación del evento.');
            }
        } finally {
            $this->connection->closeChannel($channel);
        }
    }
}
