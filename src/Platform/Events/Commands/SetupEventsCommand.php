<?php

namespace Platform\Events\Commands;

use Illuminate\Console\Command;
use Platform\Events\Broker\RabbitMqConnection;
use Throwable;

class SetupEventsCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:events:setup {--fresh : Elimina previamente las colas y todos sus mensajes}';

    /** @var string */
    protected $description = 'Declara el exchange y las colas de los eventos de integración.';

    public function handle(RabbitMqConnection $connection): int
    {
        try {
            if ($this->option('fresh')) {
                $connection->deleteTopology();
            }
            $connection->declareTopology();
            $this->info('Topología de eventos preparada.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('El broker de mensajes no está disponible.');

            return self::FAILURE;
        } finally {
            $connection->close();
        }
    }
}
