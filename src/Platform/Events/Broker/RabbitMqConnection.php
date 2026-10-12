<?php

namespace Platform\Events\Broker;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * Conexión perezosa con RabbitMQ y declaración de la topología.
 *
 * La configuración se lee al conectar, no al construir: cerrar la conexión basta para
 * que el siguiente uso aplique una configuración distinta. Cualquier fallo del broker
 * sale como excepción de php-amqplib o de E/S; quien llama decide qué hacer.
 */
class RabbitMqConnection
{
    private ?AbstractConnection $connection = null;

    public function topology(): Topology
    {
        return Topology::fromConfig();
    }

    /**
     * Abre un canal nuevo. Quien lo pide es responsable de cerrarlo.
     */
    public function channel(): AMQPChannel
    {
        return $this->connection()->channel();
    }

    public function close(): void
    {
        $connection = $this->connection;
        $this->connection = null;

        try {
            $connection?->close();
        } catch (Throwable) {
            // La conexión ya estaba rota: no hay nada que cerrar.
        }
    }

    /**
     * Declara exchange, colas de trabajo, de espera y de fallos. Es idempotente
     * mientras no cambien los argumentos de las colas (por ejemplo las esperas).
     */
    public function declareTopology(): void
    {
        $topology = $this->topology();
        $channel = $this->channel();

        try {
            $channel->exchange_declare($topology->exchange(), 'topic', false, true, false);

            foreach ($topology->consumers() as $consumer) {
                $queue = $topology->queue($consumer);
                $channel->queue_declare($queue, false, true, false, false);
                foreach ($topology->events($consumer) as $event) {
                    $channel->queue_bind($queue, $topology->exchange(), $event);
                }

                foreach ($topology->retryDelays() as $index => $seconds) {
                    // Al caducar, el mensaje vuelve a la cola de trabajo por el exchange por defecto.
                    $channel->queue_declare($topology->retryQueue($consumer, $index + 1), false, true, false, false, false, new AMQPTable([
                        'x-message-ttl' => $seconds * 1000,
                        'x-dead-letter-exchange' => '',
                        'x-dead-letter-routing-key' => $queue,
                    ]));
                }

                $channel->queue_declare($topology->deadQueue($consumer), false, true, false, false);
            }
        } finally {
            $this->closeChannel($channel);
        }
    }

    /**
     * Elimina exchange y colas, con sus mensajes. Para pruebas y para aplicar un cambio de esperas.
     */
    public function deleteTopology(): void
    {
        $topology = $this->topology();
        $channel = $this->channel();

        try {
            foreach ($topology->consumers() as $consumer) {
                $channel->queue_delete($topology->queue($consumer));
                foreach (array_keys($topology->retryDelays()) as $index) {
                    $channel->queue_delete($topology->retryQueue($consumer, $index + 1));
                }
                $channel->queue_delete($topology->deadQueue($consumer));
            }
            $channel->exchange_delete($topology->exchange());
        } finally {
            $this->closeChannel($channel);
        }
    }

    public function closeChannel(AMQPChannel $channel): void
    {
        try {
            $channel->close();
        } catch (Throwable) {
            // Un canal roto se descarta con su conexión.
            $this->close();
        }
    }

    private function connection(): AbstractConnection
    {
        if ($this->connection !== null && $this->connection->isConnected()) {
            return $this->connection;
        }

        $settings = (array) config('platform.events.connection');
        $heartbeat = (int) ($settings['heartbeat'] ?? 0);
        $timeout = (float) ($settings['timeout'] ?? 3);

        $config = new AMQPConnectionConfig;
        $config->setHost((string) $settings['host']);
        $config->setPort((int) $settings['port']);
        $config->setUser((string) $settings['user']);
        $config->setPassword((string) $settings['password']);
        $config->setVhost((string) $settings['vhost']);
        $config->setConnectionTimeout($timeout);
        $config->setHeartbeat($heartbeat);
        // php-amqplib exige que la espera de lectura sea al menos el doble del latido.
        $config->setReadTimeout(max($timeout, $heartbeat * 2 + 1));
        $config->setWriteTimeout(max($timeout, $heartbeat * 2 + 1));

        return $this->connection = AMQPConnectionFactory::create($config);
    }
}
