<?php

namespace Zenith\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Platform\Realtime\Actions\NotifyChange;
use Symfony\Component\HttpFoundation\Response;

/**
 * Avisa por tiempo real (resource.changed, app zenith) tras cada escritura correcta, como hacía onSnapshot
 * con Firestore: los demás dispositivos vuelven a pedir el recurso. El recurso es el primer segmento de la
 * ruta de Zenith con guiones bajos (workouts, routines, plan, plan_templates, body_weight, settings…).
 * Fuera de /api/v1/zenith (por ejemplo, el servidor MCP) se avisa de todo con «*».
 */
class NotifyZenithChanges
{
    private const ACTIONS = ['POST' => 'created', 'PUT' => 'updated', 'PATCH' => 'updated', 'DELETE' => 'deleted'];

    public function __construct(private NotifyChange $notify) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $action = self::ACTIONS[$request->getMethod()] ?? null;
        $user = $request->user();
        if ($action === null || $user === null || ! $response->isSuccessful()) {
            return $response;
        }
        $segments = $request->segments();
        $resource = '*';
        if (array_slice($segments, 0, 3) === ['api', 'v1', 'zenith'] && isset($segments[3])) {
            $resource = str_replace('-', '_', $segments[3]);
            if ($resource === 'push') {
                // Dispositivos y alarmas de descanso: no cambian datos que muestre la aplicación.
                return $response;
            }
        } elseif ($request->isJson() && $request->input('method') !== 'tools/call') {
            // JSON-RPC del MCP: solo las llamadas a herramientas pueden escribir.
            return $response;
        }
        $id = $segments[4] ?? null;
        $this->notify->execute((string) $user->getAuthIdentifier(), 'zenith', $resource, $resource === '*' ? 'updated' : $action,
            is_string($id) && preg_match('/^[0-9a-f-]{36}$/D', $id) === 1 ? [$id] : []);

        return $response;
    }
}
