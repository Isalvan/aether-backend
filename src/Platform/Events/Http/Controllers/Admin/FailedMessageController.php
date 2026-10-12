<?php

namespace Platform\Events\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Events\Actions\DiscardFailedMessage;
use Platform\Events\Actions\ReprocessFailedMessage;
use Platform\Events\Broker\DeadLetters;
use Platform\Events\Broker\RabbitMqConnection;
use Platform\Events\Exceptions\BrokerUnavailable;
use Platform\Events\Exceptions\FailedMessageNotFound;
use Platform\Identity\Models\User;

class FailedMessageController
{
    #[OA\Get(
        path: '/api/v1/admin/events/failed',
        operationId: 'failedMessagesIndex',
        summary: 'Consultar mensajes fallidos sin retirarlos de sus colas',
        description: 'Hasta 100 mensajes por consumidor. No incluye el payload. Los contadores reflejan los mensajes listos para entrega al consultar.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Eventos'],
        parameters: [new OA\Parameter(name: 'consumer', in: 'query', description: 'Nombre de un consumidor registrado', schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Mensajes fallidos y total de colas', content: new OA\JsonContent(ref: '#/components/schemas/FailedMessageListResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Consumidor no válido', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'El broker de mensajes no está disponible.', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function index(Request $request, DeadLetters $deadLetters, RabbitMqConnection $connection): JsonResponse
    {
        $data = $request->validate([
            'consumer' => ['sometimes', 'string', Rule::in($connection->topology()->consumers())],
        ], ['consumer.in' => 'El consumidor seleccionado no existe.']);
        try {
            $result = $deadLetters->list($data['consumer'] ?? null);
        } catch (BrokerUnavailable $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return response()->json(['data' => $result['items'], 'meta' => [
            'total' => $result['total'], 'truncated' => $result['truncated'],
        ]]);
    }

    #[OA\Post(
        path: '/api/v1/admin/events/failed/{consumer}/{messageId}/reprocess',
        operationId: 'failedMessagesReprocess',
        summary: 'Reprocesar un mensaje fallido y auditar la operación',
        description: 'Busca hasta 1000 mensajes del consumidor. Reinicia las entregas a uno y conserva la idempotencia del consumidor.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Eventos'],
        parameters: [
            new OA\Parameter(name: 'consumer', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[a-z0-9_.-]+$')),
            new OA\Parameter(name: 'messageId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Mensaje devuelto a la cola de trabajo', content: new OA\JsonContent(ref: '#/components/schemas/FailedMessageReprocessResponse')),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Mensaje o consumidor inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 503, description: 'El broker de mensajes no está disponible.', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function reprocess(Request $request, string $consumer, string $messageId, ReprocessFailedMessage $action): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        try {
            $action->execute($consumer, $messageId, $actor, $request->ip());
        } catch (FailedMessageNotFound $exception) {
            return response()->json(['message' => $exception->getMessage()], 404);
        } catch (BrokerUnavailable $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return response()->json(['data' => ['message_id' => $messageId, 'consumer' => $consumer]]);
    }

    #[OA\Delete(
        path: '/api/v1/admin/events/failed/{consumer}/{messageId}',
        operationId: 'failedMessagesDiscard',
        summary: 'Descartar un mensaje fallido y auditar la operación',
        description: 'Busca hasta 1000 mensajes del consumidor y retira únicamente el seleccionado.',
        security: [['sessionCookie' => []]],
        tags: ['Admin · Eventos'],
        parameters: [
            new OA\Parameter(name: 'consumer', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[a-z0-9_.-]+$')),
            new OA\Parameter(name: 'messageId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Mensaje descartado'),
            new OA\Response(response: 401, description: 'Sesión no válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Permiso de administración requerido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Mensaje o consumidor inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 503, description: 'El broker de mensajes no está disponible.', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function discard(Request $request, string $consumer, string $messageId, DiscardFailedMessage $action): Response|JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        try {
            $action->execute($consumer, $messageId, $actor, $request->ip());
        } catch (FailedMessageNotFound $exception) {
            return response()->json(['message' => $exception->getMessage()], 404);
        } catch (BrokerUnavailable $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return response()->noContent();
    }
}
