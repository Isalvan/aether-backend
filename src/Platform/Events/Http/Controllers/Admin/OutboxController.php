<?php

namespace Platform\Events\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Events\Actions\EmitTestEvent;
use Platform\Events\Models\OutboxMessage;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;

#[OA\Tag(name: 'Admin · Eventos', description: 'Administración de los eventos de integración')]
class OutboxController
{
    #[OA\Get(
        path: '/api/v1/admin/events/outbox',
        operationId: 'eventsOutboxIndex',
        summary: 'Consultar la bandeja de salida',
        description: 'Orden descendente por fecha e identificador. No expone el payload del evento.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Eventos'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pending', 'retrying', 'published'])),
            new OA\Parameter(name: 'event_name', in: 'query', description: 'Nombre exacto del evento', schema: new OA\Schema(type: 'string', maxLength: 160)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Bandeja paginada', content: new OA\JsonContent(ref: '#/components/schemas/OutboxListResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Filtros no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:pending,retrying,published'],
            'event_name' => ['sometimes', 'string', 'max:160'],
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = OutboxMessage::query();
        if (isset($data['event_name'])) {
            $query->where('event_name', $data['event_name']);
        }
        if (isset($data['status'])) {
            if ($data['status'] === OutboxMessage::STATUS_PUBLISHED) {
                $query->whereNotNull('published_at');
            } else {
                $query->whereNull('published_at');
                $query->where('attempts', $data['status'] === OutboxMessage::STATUS_PENDING ? '=' : '>', 0);
            }
        }
        $paginator = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (OutboxMessage $message): array => $this->payload($message))->all(),
            'meta' => Pagination::meta($paginator),
        ]);
    }

    #[OA\Post(
        path: '/api/v1/admin/events/test',
        operationId: 'eventsTestEmit',
        summary: 'Emitir un evento de prueba auditado',
        description: 'Registra el evento en la bandeja de salida; el publicador lo enviará posteriormente al broker.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Eventos'],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(ref: '#/components/schemas/OutboxTestRequest')),
        responses: [
            new OA\Response(response: 202, description: 'Evento registrado', content: new OA\JsonContent(ref: '#/components/schemas/OutboxTestResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'Protección CSRF no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Duración no válida', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function store(Request $request, EmitTestEvent $emit): JsonResponse
    {
        $data = $request->validate(['fail_for_seconds' => ['sometimes', 'integer', 'min:0', 'max:600']]);
        /** @var User $actor */
        $actor = $request->user();
        $message = $emit->execute($actor, (int) ($data['fail_for_seconds'] ?? 0), $request->ip());

        return response()->json(['data' => ['event_id' => $message->id]], 202);
    }

    /** @return array<string, mixed> */
    private function payload(OutboxMessage $message): array
    {
        return [
            'id' => $message->id,
            'event_name' => $message->event_name,
            'event_version' => $message->event_version,
            'producer' => $message->producer,
            'aggregate_type' => $message->aggregate_type,
            'aggregate_id' => $message->aggregate_id,
            'user_id' => $message->user_id,
            'correlation_id' => $message->correlation_id,
            'status' => $message->status(),
            'attempts' => $message->attempts,
            'last_error' => $message->last_error,
            'occurred_at' => $message->occurred_at->toISOString(),
            'available_at' => $message->available_at->toISOString(),
            'published_at' => $message->published_at?->toISOString(),
        ];
    }
}
