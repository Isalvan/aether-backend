<?php

namespace Platform\Applications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;

/**
 * Las aplicaciones que no viven en este backend preguntan aquí antes de atender a alguien o de trabajar por su
 * cuenta para esa persona. Solo responde sí o no y no distingue por qué: hace falta conocer ya el UUID de la cuenta.
 */
class AccountAccessController
{
    #[OA\Get(
        path: '/api/v1/applications/{key}/access/{userId}',
        summary: 'Saber si una cuenta puede usar una aplicación',
        description: 'Para el servidor de la propia aplicación. Una cuenta o aplicación inexistente responde igual que sin acceso.',
        operationId: 'applicationsAccountAccess',
        tags: ['Aplicaciones'],
        parameters: [
            new OA\Parameter(name: 'key', in: 'path', required: true, description: 'Clave estable de la aplicación', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$')),
            new OA\Parameter(name: 'userId', in: 'path', required: true, description: 'UUID de la cuenta', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Respuesta', content: new OA\JsonContent(required: ['access'], properties: [new OA\Property(property: 'access', type: 'boolean')], type: 'object')),
            new OA\Response(response: 404, description: 'UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function __invoke(ApplicationAccess $access, string $key, string $userId): JsonResponse
    {
        $user = User::query()->find($userId);
        $application = Application::query()->where('key', $key)->first();

        return response()->json([
            'access' => $user !== null && $application !== null && $user->isActive() && $access->hasAccess($user, $application),
        ])->header('Cache-Control', 'no-store');
    }
}
