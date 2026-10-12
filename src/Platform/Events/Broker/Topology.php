<?php

namespace Platform\Events\Broker;

use InvalidArgumentException;
use Platform\Events\Contracts\EventConsumer;

/**
 * Nombres de exchange y colas de RabbitMQ. Toda la nomenclatura se decide aquí.
 *
 * Por cada consumidor existen: su cola de trabajo, una cola de espera por cada reintento
 * (el mensaje caduca en ella y vuelve a la cola de trabajo) y una cola de fallos.
 */
final readonly class Topology
{
    /**
     * @param  array<string, array{handler: class-string<EventConsumer>, events: list<string>}>  $consumers
     * @param  list<int>  $retryDelays  Segundos de espera antes de cada reintento.
     */
    public function __construct(
        private string $prefix,
        private array $consumers,
        private array $retryDelays,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) config('platform.events.prefix'),
            (array) config('platform.events.consumers', []),
            array_values(array_map(intval(...), (array) config('platform.events.retry_delays', []))),
        );
    }

    public function exchange(): string
    {
        return $this->prefix.'.events';
    }

    /** @return list<string> */
    public function consumers(): array
    {
        return array_keys($this->consumers);
    }

    public function hasConsumer(string $consumer): bool
    {
        return isset($this->consumers[$consumer]);
    }

    /** @return list<string> */
    public function events(string $consumer): array
    {
        return $this->definition($consumer)['events'];
    }

    /** @return class-string<EventConsumer> */
    public function handler(string $consumer): string
    {
        return $this->definition($consumer)['handler'];
    }

    public function queue(string $consumer): string
    {
        $this->definition($consumer);

        return $this->prefix.'.'.$consumer;
    }

    /**
     * Cola de espera tras fallar la entrega número $failedAttempt (1 = primera entrega).
     */
    public function retryQueue(string $consumer, int $failedAttempt): string
    {
        if ($failedAttempt < 1 || $failedAttempt > count($this->retryDelays)) {
            throw new InvalidArgumentException("No hay reintento tras la entrega {$failedAttempt}.");
        }

        return $this->queue($consumer).'.retry.'.$failedAttempt;
    }

    public function deadQueue(string $consumer): string
    {
        return $this->queue($consumer).'.dead';
    }

    /** @return list<int> */
    public function retryDelays(): array
    {
        return $this->retryDelays;
    }

    /**
     * Entregas totales de un mensaje antes de enviarlo a la cola de fallos.
     */
    public function maxAttempts(): int
    {
        return count($this->retryDelays) + 1;
    }

    /**
     * @return array{handler: class-string<EventConsumer>, events: list<string>}
     */
    private function definition(string $consumer): array
    {
        return $this->consumers[$consumer]
            ?? throw new InvalidArgumentException("El consumidor [{$consumer}] no está registrado.");
    }
}
