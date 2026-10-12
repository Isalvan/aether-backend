<?php

namespace Platform\Events\Contracts;

use Platform\Events\Envelope;

interface EventConsumer
{
    /**
     * Aplica el efecto del evento. Se ejecuta dentro de una transacción de base de datos junto con el
     * registro de mensaje consumido: si lanza una excepción no queda ningún efecto y el mensaje se reintenta.
     * La entrega es "al menos una vez": no debe producir efectos fuera de la base de datos que no sean repetibles.
     */
    public function handle(Envelope $envelope): void;
}
