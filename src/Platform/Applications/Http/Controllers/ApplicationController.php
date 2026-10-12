<?php

namespace Platform\Applications\Http\Controllers;

use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Applications\Actions\ActivateApplication;
use Platform\Applications\Actions\DeactivateApplication;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Http\ApplicationPayload;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

#[OA\Tag(name: 'Aplicaciones', description: 'Aplicaciones disponibles y activación personal')]
class ApplicationController
{
    public function __construct(private ApplicationAccess $access, private ApplicationPayload $payload) {}

    #[OA\Get(
        path: '/api/v1/applications',
        summary: 'Listar las aplicaciones disponibles',
        description: 'Ordenadas por nombre, sin paginación. Las aplicaciones obligatorias disponibles están activadas de forma implícita.',
        operationId: 'applicationsIndex',
        tags: ['Aplicaciones'],
        security: [['sessionCookie' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/UserApplicationListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $applications = $this->access->availableFor($user)->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $applications->map(fn (Application $application): array => $this->payload->forUser($user, $application))->all()]);
    }

    #[OA\Post(
        path: '/api/v1/applications/{key}/activation',
        summary: 'Activar una aplicación',
        description: 'Idempotente. Solo se pueden activar aplicaciones disponibles para la cuenta.',
        operationId: 'applicationsActivate',
        tags: ['Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'key', in: 'path', required: true, description: 'Clave estable de la aplicación', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/UserApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function activate(Request $request, string $key, ActivateApplication $activate): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->activationResponse($user, fn (): Application => $activate->execute($user, $key));
    }

    #[OA\Delete(
        path: '/api/v1/applications/{key}/activation',
        summary: 'Desactivar una aplicación',
        description: 'Idempotente y conserva la asignación. Una aplicación obligatoria disponible devuelve 409.',
        operationId: 'applicationsDeactivate',
        tags: ['Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'key', in: 'path', required: true, description: 'Clave estable de la aplicación', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/UserApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'Conflicto de negocio', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function deactivate(Request $request, string $key, DeactivateApplication $deactivate): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->activationResponse($user, fn (): Application => $deactivate->execute($user, $key));
    }

    /** @param Closure(): Application $transition */
    private function activationResponse(User $user, Closure $transition): JsonResponse
    {
        try {
            $application = $transition();
        } catch (ModelNotFoundException) {
            // Mantener el mismo cuerpo incluso si APP_DEBUG está habilitado en desarrollo.
            return response()->json(['message' => 'Aplicación no encontrada.'], 404);
        } catch (ConflictHttpException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['application' => $this->payload->forUser($user, $application)]);
    }
}
