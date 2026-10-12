<?php

namespace Platform\Notifications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Notifications\Actions\NotificationInbox;
use Platform\Notifications\Models\Notification;
use Platform\System\Http\Pagination;

#[OA\Tag(name: 'Notificaciones', description: 'Bandeja privada de notificaciones internas')]
class NotificationController
{
    public function __construct(private NotificationInbox $inbox) {}

    #[OA\Get(
        path: '/api/v1/notifications', operationId: 'notificationIndex',
        summary: 'Consultar las notificaciones propias no caducadas',
        security: [['sessionCookie' => []]], tags: ['Notificaciones'],
        parameters: [
            new OA\Parameter(name: 'unread', in: 'query', description: 'true: no leídas; false: leídas', schema: new OA\Schema(type: 'string', enum: ['true', 'false'])),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Resultados por página', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', description: 'Página solicitada', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Bandeja paginada, más recientes primero', content: new OA\JsonContent(ref: '#/components/schemas/NotificationListResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Filtros no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unread' => ['sometimes', 'string', 'in:true,false'],
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ], [
            'string' => 'El campo :attribute debe ser un texto.',
            'in' => 'El campo :attribute debe ser true o false.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'min' => 'El campo :attribute debe ser al menos :min.',
            'max' => 'El campo :attribute no puede superar :max.',
        ]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $query = $this->inbox->query($userId)->with('application');
        if (isset($data['unread'])) {
            if ($data['unread'] === 'true') {
                $query->whereNull('read_at');
            } else {
                $query->whereNotNull('read_at');
            }
        }
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (Notification $notification) => $this->payload($notification))->all(),
            'meta' => [...Pagination::meta($paginator), 'unread_count' => $this->inbox->query($userId)->whereNull('read_at')->count()],
        ]);
    }

    #[OA\Get(
        path: '/api/v1/notifications/unread-count', operationId: 'notificationUnreadCount',
        summary: 'Contar las notificaciones propias no leídas ni caducadas',
        security: [['sessionCookie' => []]], tags: ['Notificaciones'],
        responses: [
            new OA\Response(response: 200, description: 'Contador de no leídas', content: new OA\JsonContent(ref: '#/components/schemas/NotificationUnreadCountResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread_count' => $this->inbox->query((string) $request->user()->getAuthIdentifier())->whereNull('read_at')->count()]]);
    }

    #[OA\Post(
        path: '/api/v1/notifications/read-all', operationId: 'notificationReadAll',
        summary: 'Marcar como leídas todas las notificaciones propias no caducadas',
        security: [['sessionCookie' => []]], tags: ['Notificaciones'],
        responses: [
            new OA\Response(response: 204, description: 'Notificaciones marcadas como leídas'),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function readAll(Request $request): Response
    {
        $this->inbox->readAll((string) $request->user()->getAuthIdentifier());

        return response()->noContent();
    }

    #[OA\Post(
        path: '/api/v1/notifications/{notification}/read', operationId: 'notificationRead',
        summary: 'Marcar una notificación propia como leída de forma idempotente',
        security: [['sessionCookie' => []]], tags: ['Notificaciones'],
        parameters: [new OA\Parameter(name: 'notification', in: 'path', required: true, description: 'UUID de la notificación', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Notificación leída', content: new OA\JsonContent(ref: '#/components/schemas/NotificationResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Notificación no encontrada, ajena o caducada', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function read(Request $request, string $notification): JsonResponse
    {
        $model = $this->inbox->read((string) $request->user()->getAuthIdentifier(), $notification);
        if ($model === null) {
            return response()->json(['message' => 'Notificación no encontrada.'], 404);
        }

        return response()->json(['data' => $this->payload($model)]);
    }

    #[OA\Delete(
        path: '/api/v1/notifications/{notification}', operationId: 'notificationDestroy',
        summary: 'Eliminar una notificación propia no caducada',
        security: [['sessionCookie' => []]], tags: ['Notificaciones'],
        parameters: [new OA\Parameter(name: 'notification', in: 'path', required: true, description: 'UUID de la notificación', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 204, description: 'Notificación eliminada'),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Notificación no encontrada, ajena o caducada', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function destroy(Request $request, string $notification): Response|JsonResponse
    {
        if (! $this->inbox->delete((string) $request->user()->getAuthIdentifier(), $notification)) {
            return response()->json(['message' => 'Notificación no encontrada.'], 404);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function payload(Notification $notification): array
    {
        $application = $notification->application;

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'body' => $notification->body,
            'action_url' => $notification->action_url,
            'application' => $application === null ? null : ['key' => $application->key, 'name' => $application->name],
            'context' => (object) $notification->context,
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at->toISOString(),
            'expires_at' => $notification->expires_at?->toISOString(),
        ];
    }
}
