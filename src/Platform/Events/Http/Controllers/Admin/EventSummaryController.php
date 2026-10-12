<?php

namespace Platform\Events\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Exceptions\BrokerUnavailable;
use Platform\Events\Models\OutboxMessage;

class EventSummaryController
{
    #[OA\Get(
        path: '/api/v1/admin/events/summary',
        operationId: 'eventsSummary',
        summary: 'Consultar la bandeja de salida y las colas de eventos',
        description: 'Si el broker no responde, devuelve reachable=false y contadores de colas nulos.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Eventos'],
        responses: [
            new OA\Response(response: 200, description: 'Resumen operativo', content: new OA\JsonContent(ref: '#/components/schemas/EventSummaryResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function __invoke(DeadLetters $deadLetters, RabbitMqConnection $connection): JsonResponse
    {
        $reachable = true;
        try {
            $counts = $deadLetters->counts();
        } catch (BrokerUnavailable) {
            $reachable = false;
            $counts = [];
        }
        $topology = $connection->topology();
        $consumers = [];
        foreach ($topology->consumers() as $consumer) {
            $consumers[] = [
                'name' => $consumer,
                'events' => $topology->events($consumer),
                'queued' => $counts[$consumer]['queued'] ?? null,
                'failed' => $counts[$consumer]['failed'] ?? null,
            ];
        }

        return response()->json(['data' => [
            'broker' => ['reachable' => $reachable],
            'outbox' => [
                'pending' => OutboxMessage::query()->whereNull('published_at')->where('attempts', 0)->count(),
                'retrying' => OutboxMessage::query()->whereNull('published_at')->where('attempts', '>', 0)->count(),
                'published' => OutboxMessage::query()->whereNotNull('published_at')->count(),
            ],
            'consumers' => $consumers,
        ]]);
    }
}
