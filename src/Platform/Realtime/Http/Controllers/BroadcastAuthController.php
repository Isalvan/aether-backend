<?php

namespace Platform\Realtime\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpFoundation\Response;

class BroadcastAuthController
{
    /**
     * Firma la suscripción al canal privado de la propia cuenta. A diferencia de la ruta automática
     * de Laravel, solo admite POST con CSRF y el prefijo exacto del canal privado (ni presencia ni públicos).
     */
    public function __invoke(Request $request): mixed
    {
        $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/D'],
        ]);
        $channel = $request->input('channel_name');
        abort_unless(is_string($channel) && str_starts_with($channel, 'private-users.'), Response::HTTP_FORBIDDEN);

        return Broadcast::auth($request);
    }
}
