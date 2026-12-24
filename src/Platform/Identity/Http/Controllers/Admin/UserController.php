<?php

namespace Platform\Identity\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Platform\Applications\Models\Application;
use Platform\Identity\Actions\ChangeUserRole;
use Platform\Identity\Actions\CreateUserByAdmin;
use Platform\Identity\Actions\DeleteUser;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Actions\EnableUser;
use Platform\Identity\Actions\RestoreUser;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Platform\Identity\Rules\NoNullByte;
use Platform\System\Http\Pagination;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class UserController
{
    #[OA\Get(
        path: '/api/v1/admin/users',
        summary: 'Listar usuarios',
        description: 'Listado por fecha de creación descendente. Las cuentas eliminadas solo aparecen al filtrar por status=deleted.',
        operationId: 'adminUsersIndex',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', description: 'Estado; sin filtro devuelve cuentas activas y deshabilitadas', schema: new OA\Schema(type: 'string', enum: ['active', 'disabled', 'deleted'])),
            new OA\Parameter(name: 'role', in: 'query', description: 'Rol global', schema: new OA\Schema(type: 'string', enum: ['admin', 'user'])),
            new OA\Parameter(name: 'search', in: 'query', description: 'Subcadena literal del nombre o correo sin distinguir mayúsculas', schema: new OA\Schema(type: 'string', maxLength: 255)),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Número de usuarios por página', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', description: 'Página solicitada', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Operación realizada correctamente',
                content: new OA\JsonContent(ref: '#/components/schemas/AdminUserListResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Se requiere el permiso global de administración',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 422,
                description: 'Datos de entrada no válidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(['active', 'disabled', 'deleted'])],
            'role' => ['sometimes', 'string', Rule::in(['admin', 'user'])],
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ], $this->validationMessages());

        $query = User::query();

        if (($data['status'] ?? null) === 'deleted') {
            $query->withTrashed()->where(function (Builder $query): void {
                $query->where('status', UserStatus::DELETED)->orWhereNotNull('deleted_at');
            });
        } elseif (isset($data['status'])) {
            $query->where('status', $data['status']);
        } else {
            $query->whereIn('status', [UserStatus::ACTIVE, UserStatus::DISABLED]);
        }

        if (isset($data['role'])) {
            $query->where('role', $data['role']);
        }

        if (isset($data['search'])) {
            // STRPOS trata % y _ como texto literal, no como comodines de LIKE.
            $query->whereRaw(
                '(STRPOS(LOWER(name), LOWER(?)) > 0 OR STRPOS(LOWER(email), LOWER(?)) > 0)',
                [$data['search'], $data['search']],
            );
        }

        $users = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $users->getCollection()->map(fn (User $user): array => $this->userPayload($user))->all(),
            'meta' => Pagination::meta($users),
        ]);
    }

    #[OA\Post(
        path: '/api/v1/admin/users',
        summary: 'Crear un usuario',
        description: 'Crea directamente una cuenta activa con contraseña, sin invitación, y le concede y activa las aplicaciones indicadas. Revoca cualquier invitación pendiente para ese correo. 409 si ya existe una cuenta no eliminada con ese correo.',
        operationId: 'adminUsersStore',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AdminUserCreateRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Cuenta creada', content: new OA\JsonContent(ref: '#/components/schemas/AdminUserResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'Ya existe una cuenta con ese correo', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function store(Request $request, CreateUserByAdmin $createUser): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:255', new NoNullByte],
            'applications' => ['sometimes', 'array', 'max:20'],
            'applications.*' => ['string', 'distinct', 'exists:applications,key'],
        ], $this->validationMessages() + [
            'email' => 'El correo electrónico no es válido.',
            'password.min' => 'La contraseña debe tener al menos :min caracteres.',
            'array' => 'Las aplicaciones deben enviarse como una lista.',
            'applications.*.distinct' => 'Hay aplicaciones repetidas.',
            'applications.*.exists' => 'La aplicación :input no existe.',
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $applicationIds = Application::whereIn('key', $data['applications'] ?? [])->pluck('id')->all();

        try {
            $user = $createUser->execute(trim($data['name']), $data['email'], $data['password'], $applicationIds, $actor, $request->ip());
        } catch (ConflictHttpException|UniqueConstraintViolationException) {
            return response()->json(['message' => 'Ya existe una cuenta con ese correo electrónico.'], 409);
        }

        return response()->json(['user' => $this->userPayload($user->fresh())], 201);
    }

    #[OA\Get(
        path: '/api/v1/admin/users/{user}',
        summary: 'Consultar un usuario',
        description: 'Devuelve los datos administrativos de una cuenta, incluso si está eliminada.',
        operationId: 'adminUsersShow',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                required: true,
                description: 'UUID del usuario, incluidas cuentas eliminadas; UUID inválido o inexistente devuelve 404',
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Operación realizada correctamente',
                content: new OA\JsonContent(ref: '#/components/schemas/AdminUserResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Se requiere el permiso global de administración',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 404,
                description: 'Usuario inexistente o UUID no válido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
        ]
    )]
    public function show(User $user): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($user)]);
    }

    #[OA\Patch(
        path: '/api/v1/admin/users/{user}/status',
        summary: 'Cambiar el estado de un usuario',
        description: 'Habilita o deshabilita una cuenta de forma idempotente. Protege al último administrador y no permite modificar cuentas eliminadas.',
        operationId: 'adminUsersStatus',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                required: true,
                description: 'UUID del usuario, incluidas cuentas eliminadas; UUID inválido o inexistente devuelve 404',
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ChangeUserStatusRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Operación realizada correctamente',
                content: new OA\JsonContent(ref: '#/components/schemas/AdminUserResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Se requiere el permiso global de administración',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 404,
                description: 'Usuario inexistente o UUID no válido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 409,
                description: 'Transición no permitida, último administrador o correo en uso',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 422,
                description: 'Datos de entrada no válidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
        ]
    )]
    public function status(Request $request, User $user, DisableUser $disable, EnableUser $enable): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['active', 'disabled'])],
        ], $this->validationMessages());

        /** @var User $actor */
        $actor = $request->user();

        return $this->transition(fn (): User => $data['status'] === 'active'
            ? $enable->execute($user, $actor, $request->ip())
            : $disable->execute($user, $actor, $request->ip()));
    }

    #[OA\Patch(
        path: '/api/v1/admin/users/{user}/role',
        summary: 'Cambiar el rol de un usuario',
        description: 'Cambia el rol de una cuenta no eliminada e invalida sus sesiones. Protege al último administrador. Repetir el rol actual no cambia la cuenta.',
        operationId: 'adminUsersRole',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                required: true,
                description: 'UUID del usuario, incluidas cuentas eliminadas; UUID inválido o inexistente devuelve 404',
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ChangeUserRoleRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Operación realizada correctamente',
                content: new OA\JsonContent(ref: '#/components/schemas/AdminUserResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Se requiere el permiso global de administración',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 404,
                description: 'Usuario inexistente o UUID no válido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 409,
                description: 'Transición no permitida, último administrador o correo en uso',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 422,
                description: 'Datos de entrada no válidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
        ]
    )]
    public function role(Request $request, User $user, ChangeUserRole $changeRole): JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', 'string', Rule::in(['admin', 'user'])],
        ], $this->validationMessages());

        /** @var User $actor */
        $actor = $request->user();

        return $this->transition(fn (): User => $changeRole->execute($user, UserRole::from($data['role']), $actor, $request->ip()));
    }

    #[OA\Delete(
        path: '/api/v1/admin/users/{user}',
        summary: 'Eliminar un usuario',
        description: 'Borrado lógico idempotente que invalida sesiones y protege al último administrador.',
        operationId: 'adminUsersDelete',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                required: true,
                description: 'UUID del usuario, incluidas cuentas eliminadas; UUID inválido o inexistente devuelve 404',
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        responses: [
            new OA\Response(
                response: 204,
                description: 'Cuenta eliminada (sin contenido)'
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Se requiere el permiso global de administración',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 404,
                description: 'Usuario inexistente o UUID no válido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 409,
                description: 'Transición no permitida, último administrador o correo en uso',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
        ]
    )]
    public function destroy(Request $request, User $user, DeleteUser $delete): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return $this->transition(fn (): User => $delete->execute($user, $actor, $request->ip()), noContent: true);
    }

    #[OA\Post(
        path: '/api/v1/admin/users/{user}/restore',
        summary: 'Restaurar un usuario',
        description: 'Restaura la cuenta en estado disabled. Hay que habilitarla explícitamente después. Si el correo ya está en uso devuelve 409; si no está eliminada no cambia nada.',
        operationId: 'adminUsersRestore',
        tags: ['Admin · Usuarios'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(
                name: 'user',
                in: 'path',
                required: true,
                description: 'UUID del usuario, incluidas cuentas eliminadas; UUID inválido o inexistente devuelve 404',
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Operación realizada correctamente',
                content: new OA\JsonContent(ref: '#/components/schemas/AdminUserResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 403,
                description: 'Se requiere el permiso global de administración',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 404,
                description: 'Usuario inexistente o UUID no válido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 409,
                description: 'Transición no permitida, último administrador o correo en uso',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
        ]
    )]
    public function restore(Request $request, User $user, RestoreUser $restore): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return $this->transition(fn (): User => $restore->execute($user, $actor, $request->ip()));
    }

    /** @return array<string, string> */
    private function validationMessages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser una cadena de texto.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'in' => 'El valor del campo :attribute no es válido.',
            'min.numeric' => 'El campo :attribute debe ser al menos :min.',
            'max.numeric' => 'El campo :attribute no puede superar :max.',
            'max.string' => 'El campo :attribute no puede superar :max caracteres.',
        ];
    }

    /** @param Closure(): User $action */
    private function transition(Closure $action, bool $noContent = false): JsonResponse
    {
        try {
            $user = $action();
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return $noContent
            ? response()->json(null, 204)
            : response()->json(['user' => $this->userPayload($user)]);
    }

    /** @return array{id: string, name: string, email: string, status: string, role: string, last_login_at: string|null, created_at: string|null, deleted_at: string|null} */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status->value,
            'role' => $user->role->value,
            'last_login_at' => $user->last_login_at?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'deleted_at' => $user->deleted_at?->toISOString(),
        ];
    }
}
