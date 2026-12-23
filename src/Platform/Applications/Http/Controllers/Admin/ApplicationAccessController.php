<?php

namespace Platform\Applications\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Applications\Actions\GrantApplicationAccess;
use Platform\Applications\Actions\RevokeApplicationAccess;
use Platform\Applications\ApplicationAccess;
use Platform\Applications\Http\ApplicationPayload;
use Platform\Applications\Models\Application;
use Platform\Applications\Models\UserApplication;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ApplicationAccessController
{
    public function __construct(private ApplicationAccess $access, private ApplicationPayload $payload) {}

    #[OA\Get(
        path: '/api/v1/admin/applications/{application}/users',
        summary: 'Listar usuarios con asignación',
        description: 'Incluye filas sin concesión o activación y cuentas eliminadas. Orden por identificador de asignación.',
        operationId: 'adminApplicationUsersIndex',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Elementos por página', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', description: 'Página solicitada', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/ApplicationUserAccessListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos de entrada no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function index(Request $request, Application $application): JsonResponse
    {
        $request->validate([
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ], [
            'integer' => 'El campo :attribute debe ser un entero.',
            'min' => 'El campo :attribute debe ser como mínimo :min.',
            'max' => 'El campo :attribute no puede superar :max.',
        ]);
        $assignments = $application->userApplications()->with('user')->orderBy('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $assignments->getCollection()->map(fn (UserApplication $assignment): array => $this->payload->userAccess($assignment))->all(),
            'meta' => Pagination::meta($assignments),
        ]);
    }

    #[OA\Put(
        path: '/api/v1/admin/applications/{application}/users/{user}',
        summary: 'Dar o devolver una aplicación',
        description: 'Idempotente. Levanta el bloqueo si se la habían quitado. No permite conceder acceso a cuentas eliminadas.',
        operationId: 'adminApplicationUsersGrant',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'user', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/ApplicationUserAccessResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'Conflicto de negocio', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function grant(Request $request, Application $application, User $user, GrantApplicationAccess $grant): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $assignment = $grant->execute($application, $user, $actor, $request->ip());
        } catch (ConflictHttpException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['access' => $this->payload->userAccess($assignment)]);
    }

    #[OA\Delete(
        path: '/api/v1/admin/applications/{application}/users/{user}',
        summary: 'Quitar una aplicación a una cuenta',
        description: 'Idempotente. Bloquea la aplicación aunque esté abierta a todas las cuentas: rechaza sus peticiones desde ese momento, desaparece de su catálogo y se para lo automático. Conserva datos, activación y tokens. Avisa por WebSocket con el recurso access.',
        operationId: 'adminApplicationUsersRevoke',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'user', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Aplicación quitada'),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function revoke(Request $request, Application $application, User $user, RevokeApplicationAccess $revoke): Response
    {
        /** @var User $actor */
        $actor = $request->user();
        $revoke->execute($application, $user, $actor, $request->ip());

        return response()->noContent();
    }

    #[OA\Get(
        path: '/api/v1/admin/users/{user}/applications',
        summary: 'Consultar el catálogo para un usuario',
        description: 'Todas las aplicaciones ordenadas por nombre, incluidas las no disponibles; admite cuentas eliminadas.',
        operationId: 'adminUserApplicationsIndex',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/UserApplicationAdminListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function forUser(User $user): JsonResponse
    {
        $applications = $this->access->catalogFor($user)->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $applications->map(fn (Application $application): array => $this->payload->userAdmin($user, $application))->all()]);
    }
}
