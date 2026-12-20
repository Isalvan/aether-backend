<?php

namespace Platform\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * La cuenta se ha deshabilitado o eliminado. Se despacha al confirmar la transacción, para que
 * los listeners (p. ej. desconectar Gmail, que llama a Google) no alarguen ni deshagan el cambio.
 */
final readonly class UserDeactivated implements ShouldDispatchAfterCommit
{
    public function __construct(public string $userId) {}
}
