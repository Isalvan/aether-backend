<?php

namespace Platform\Events\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use Platform\Events\Broker\ConsumerWorker;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Exceptions\BrokerUnavailable;

class ConsumeEventsCommand extends Command
{
    /** @var string */
    protected $signature = 'aether:events:consume {consumer?*} {--once} {--max-messages=0} {--max-time=0}';

    /** @var string */
    protected $description = 'Consume eventos de integración con idempotencia y reintentos limitados.';

    public function handle(ConsumerWorker $worker, RabbitMqConnection $connection): int
    {
        $limits = ['messages' => $this->option('max-messages'), 'seconds' => $this->option('max-time')];
        if (Validator::make($limits, ['messages' => ['required', 'integer', 'min:0'], 'seconds' => ['required', 'integer', 'min:0']])->fails()) {
            $this->error('Los límites deben ser números enteros mayores o iguales a cero.');

            return self::FAILURE;
        }
        $topology = $connection->topology();
        $consumers = array_values(array_unique((array) $this->argument('consumer')));
        $consumers = $consumers === [] ? $topology->consumers() : $consumers;
        foreach ($consumers as $consumer) {
            if (! $topology->hasConsumer($consumer)) {
                $this->error("El consumidor [{$consumer}] no está registrado.");

                return self::FAILURE;
            }
        }

        $stop = false;
        $this->trap([SIGTERM, SIGINT], function () use (&$stop): void {
            $stop = true;
        });
        try {
            $count = $worker->run(
                $consumers,
                maxMessages: (int) $limits['messages'],
                maxSeconds: (int) $limits['seconds'],
                stopWhenEmpty: (bool) $this->option('once'),
                shouldStop: function () use (&$stop): bool {
                    return $stop;
                },
            );
        } catch (AMQPExceptionInterface|BrokerUnavailable) {
            $this->error('El broker de mensajes no está disponible.');

            return self::FAILURE;
        }
        $this->info("Mensajes atendidos: {$count}.");

        return self::SUCCESS;
    }
}
