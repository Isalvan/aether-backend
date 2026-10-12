<?php

namespace Platform\Events\Actions;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Events\Broker\EventPublisher;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Envelope;
use Platform\Events\Models\OutboxMessage;
use Throwable;

class PublishPendingOutbox
{
    private ?string $lastFailure = null;

    public function __construct(private EventPublisher $publisher, private RabbitMqConnection $connection) {}

    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }

    /**
     * @param  (callable(): bool)|null  $shouldStop  Se consulta entre mensajes para atender una parada ordenada.
     */
    public function execute(?int $limit = null, ?callable $shouldStop = null): int
    {
        $this->lastFailure = null;
        $limit ??= (int) config('platform.events.outbox.batch', 50);
        if ($limit < 1) {
            throw new InvalidArgumentException('El tamaño del lote debe ser al menos 1.');
        }

        return DB::transaction(function () use ($limit, $shouldStop): int {
            $messages = OutboxMessage::query()
                ->whereNull('published_at')->where('available_at', '<=', now()->utc())
                ->orderBy('occurred_at')->orderBy('id')->limit($limit)
                // SKIP LOCKED: dos publicadores simultáneos nunca toman la misma fila.
                ->lock('for update skip locked')->get();
            $published = 0;
            $declared = false;

            foreach ($messages as $message) {
                if ($shouldStop !== null && $shouldStop()) {
                    // Lo ya publicado se confirma; el resto queda pendiente para el siguiente arranque.
                    break;
                }
                $envelope = Envelope::fromOutbox($message);
                try {
                    if (! $declared) {
                        $this->connection->declareTopology();
                        $declared = true;
                    }
                    $this->publisher->publish($envelope);
                } catch (Throwable $exception) {
                    $message->attempts++;
                    $message->last_error = $this->sanitizeError($exception);
                    $this->lastFailure = $message->last_error;
                    $base = max(1, (int) config('platform.events.outbox.retry_base_seconds', 5));
                    $maximum = max(1, (int) config('platform.events.outbox.retry_max_seconds', 300));
                    $delay = (int) min($maximum, $base * (2 ** min($message->attempts - 1, 1023)));
                    $message->available_at = now()->utc()->addSeconds($delay);
                    $message->save();
                    $this->connection->close();

                    // Salir normalmente confirma también el fallo y conserva los demás pendientes.
                    break;
                }

                // Al menos una vez: morir tras el ACK y antes del COMMIT provoca una nueva publicación.
                $message->published_at = now()->utc();
                $message->save();
                $published++;
            }

            return $published;
        });
    }

    private function sanitizeError(Throwable $exception): string
    {
        $error = class_basename($exception).': '.$exception->getMessage();
        $password = (string) config('platform.events.connection.password', '');
        if ($password !== '') {
            $error = str_replace(array_unique([$password, rawurlencode($password), urlencode($password)]), '[oculto]', $error);
        }

        return mb_substr(str_replace(["\r", "\n", "\0"], ' ', $error), 0, 500);
    }
}
