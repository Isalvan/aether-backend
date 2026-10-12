<?php

namespace Platform\Events\Consumers;

use Carbon\CarbonImmutable;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;
use Platform\Notifications\Actions\SendNotification;
use RuntimeException;

class DiagnosticsConsumer implements EventConsumer
{
    public function __construct(private SendNotification $notifications) {}

    public function handle(Envelope $envelope): void
    {
        if ($envelope->name !== 'platform.system.test') {
            return;
        }

        $failUntil = $envelope->payload['fail_until'] ?? null;
        if (is_string($failUntil) && CarbonImmutable::parse($failUntil)->isFuture()) {
            throw new RuntimeException('Fallo simulado por el evento de prueba.');
        }

        $this->notifications->execute(
            userId: $envelope->payload['requested_by'],
            type: 'platform.system.test',
            title: 'Evento de prueba procesado',
            body: 'El evento de prueba recorrió la bandeja de salida, RabbitMQ y el consumidor.',
            context: ['event_id' => $envelope->id],
        );
    }
}
