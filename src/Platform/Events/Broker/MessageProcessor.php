<?php

namespace Platform\Events\Broker;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Platform\Events\Correlation;
use Platform\Events\Envelope;
use Platform\Events\Exceptions\BrokerUnavailable;
use Platform\Events\Models\ConsumedMessage;
use Platform\Realtime\Actions\NotifyChange;
use Throwable;

class MessageProcessor
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const RETRIED = 'retried';

    public const DEAD = 'dead';

    public function __construct(private RabbitMqConnection $connection) {}

    public function process(string $consumer, AMQPMessage $message, AMQPChannel $channel): string
    {
        $topology = $this->connection->topology();
        // Validar antes de recibir o confirmar cualquier mensaje de un consumidor desconocido.
        $topology->handler($consumer);
        $headers = $message->has('application_headers')
            ? $message->get('application_headers')->getNativeData() : [];
        $attempt = max(1, (int) ($headers['x-aether-attempt'] ?? 1));

        try {
            $envelope = Envelope::fromJson($message->getBody());
        } catch (InvalidArgumentException $exception) {
            $this->publishFailure($topology->deadQueue($consumer), $message, $headers, $attempt, $exception);
            $channel->basic_ack($message->getDeliveryTag());

            return self::DEAD;
        }

        try {
            $result = DB::transaction(function () use ($consumer, $envelope, $topology): string {
                $inserted = ConsumedMessage::query()->insertOrIgnore([
                    'id' => (string) Str::uuid7(),
                    'message_id' => $envelope->id,
                    'consumer' => $consumer,
                    'processed_at' => now()->utc(),
                ]);
                if ($inserted === 0) {
                    return self::DUPLICATE;
                }

                Correlation::set($envelope->correlationId);
                try {
                    app($topology->handler($consumer))->handle($envelope);
                } finally {
                    Correlation::forget();
                }

                return self::PROCESSED;
            });
        } catch (Throwable $exception) {
            if ($attempt < $topology->maxAttempts()) {
                $headers['x-aether-attempt'] = $attempt + 1;
                $this->publish($topology->retryQueue($consumer, $attempt), $message, $headers);
                $result = self::RETRIED;
            } else {
                $this->publishFailure($topology->deadQueue($consumer), $message, $headers, $attempt, $exception);
                $result = self::DEAD;
            }
        }

        app(NotifyChange::class)->flush();

        // El commit y, en caso de fallo, la confirmación de publicación preceden al ack.
        $channel->basic_ack($message->getDeliveryTag());

        return $result;
    }

    /** @param  array<string, mixed>  $headers */
    private function publishFailure(string $queue, AMQPMessage $message, array $headers, int $attempt, Throwable $exception): void
    {
        $headers['x-aether-attempt'] = $attempt;
        $headers['x-aether-error'] = $this->error($exception);
        $headers['x-aether-failed-at'] = now()->utc()->toISOString();
        $this->publish($queue, $message, $headers);
    }

    /** @param  array<string, mixed>  $headers */
    private function publish(string $queue, AMQPMessage $message, array $headers): void
    {
        $properties = $message->get_properties();
        // Una caducidad heredada borraría la copia después del ack del original.
        unset($properties['expiration']);
        if (! Str::isUuid($properties['message_id'] ?? null)) {
            // Sin identificador utilizable el mensaje no podría reprocesarse ni descartarse desde administración.
            $properties['message_id'] = (string) Str::uuid7();
        }
        $properties['delivery_mode'] = AMQPMessage::DELIVERY_MODE_PERSISTENT;
        $properties['application_headers'] = new AMQPTable($headers);
        // Un canal propio aísla las confirmaciones y sus callbacks del canal de consumo.
        $channel = $this->connection->channel();
        try {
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
            // mandatory evita confirmar como entregada una publicación a una cola que desapareció.
            $channel->basic_publish(new AMQPMessage($message->getBody(), $properties), '', $queue, true);
            $channel->wait_for_pending_acks_returns((float) config('platform.events.connection.timeout', 3));
            if (! $confirmed || $rejected) {
                throw new BrokerUnavailable;
            }
        } catch (AMQPTimeoutException $exception) {
            throw new BrokerUnavailable($exception);
        } finally {
            $this->connection->closeChannel($channel);
        }
    }

    private function error(Throwable $exception): string
    {
        $class = preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', class_basename($exception)) ?? 'Throwable';
        if ($exception instanceof QueryException || $exception instanceof PDOException) {
            $state = $exception->errorInfo[0] ?? $exception->getCode();
            // No usar mensajes de SQL ni siquiera para intentar extraer el estado.
            $state = preg_match('/^[A-Z0-9]{5}$/i', (string) $state) === 1 ? (string) $state : 'unknown';

            return $class.' SQLSTATE '.$state;
        }

        $message = mb_convert_encoding($exception->getMessage(), 'UTF-8', 'UTF-8');
        $message = preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', $message) ?? '';

        return mb_substr($class.': '.mb_substr(trim($message), 0, 300), 0, 500);
    }
}
