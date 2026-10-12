<?php

namespace Platform\Events\Commands;

use Illuminate\Console\Command;
use Platform\Events\Actions\PublishPendingOutbox;
use Platform\Events\Broker\RabbitMqConnection;

class PublishOutboxCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:outbox:publish {--once : Publica todos los eventos disponibles y termina}';

    /** @var string */
    protected $description = 'Publica la bandeja de salida con confirmación del broker y reintentos recuperables.';

    public function handle(PublishPendingOutbox $publish, RabbitMqConnection $connection): int
    {
        $stop = false;
        $warned = false;
        $once = (bool) $this->option('once');
        if (! $once) {
            $this->trap([SIGTERM, SIGINT], function () use (&$stop): void {
                $stop = true;
            });
        }

        try {
            while (! $stop) {
                $count = $publish->execute(shouldStop: function () use (&$stop): bool {
                    return $stop;
                });
                $failure = $publish->lastFailure();
                if ($failure !== null) {
                    if (! $warned) {
                        $this->warn('No se pudo publicar en el broker; se reintentará. '.$failure);
                        $warned = true;
                    }
                    if ($once) {
                        return self::FAILURE;
                    }
                } elseif ($count > 0) {
                    $warned = false;
                }

                if ($failure !== null || $count === 0) {
                    $connection->close();
                    if ($once) {
                        return self::SUCCESS;
                    }
                    // @phpstan-ignore booleanNot.alwaysTrue (la señal cambia $stop por referencia)
                    if (! $stop) {
                        usleep(max(1, (int) config('platform.events.outbox.poll_milliseconds', 1000)) * 1000);
                    }
                }
            }

            return self::SUCCESS;
        } finally {
            $connection->close();
        }
    }
}
