<?php

namespace Platform\Applications\Http\Controllers\Admin;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Platform\Applications\Actions\CreateApplication;
use Platform\Applications\Actions\UpdateApplication;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Http\ApplicationPayload;
use Platform\Applications\Http\Requests\ApplicationRequest;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;

#[OA\Tag(name: 'Admin · Aplicaciones', description: 'Catálogo y concesiones de acceso por usuario')]
class ApplicationController
{
    public function __construct(private ApplicationPayload $payload) {}

    #[OA\Get(
        path: '/api/v1/admin/applications',
        summary: 'Listar el catálogo de aplicaciones',
        description: 'Ordenadas por nombre. Los contadores incluyen fechas explícitas no nulas; no cuentan activaciones obligatorias implícitas.',
        operationId: 'adminApplicationsIndex',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', description: 'Estado del catálogo', schema: new OA\Schema(type: 'string', enum: ['active', 'development', 'disabled'])),
            new OA\Parameter(name: 'availability', in: 'query', description: 'Disponibilidad global', schema: new OA\Schema(type: 'string', enum: ['everyone', 'restricted'])),
            new OA\Parameter(name: 'search', in: 'query', description: 'Subcadena literal de clave o nombre sin distinguir mayúsculas', schema: new OA\Schema(type: 'string', maxLength: 255)),
            new OA\Parameter(name: 'per_page', in: 'query', description: 'Elementos por página', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
            new OA\Parameter(name: 'page', in: 'query', description: 'Página solicitada', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/AdminApplicationListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos de entrada no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'required', Rule::enum(ApplicationStatus::class)],
            'availability' => ['sometimes', 'required', Rule::enum(ApplicationAvailability::class)],
            'search' => ['sometimes', 'string', 'max:255'],
            'per_page' => Pagination::perPageRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ], [
            'required' => 'El campo :attribute es obligatorio.',
            'enum' => 'El valor de :attribute no es válido.',
            'string' => 'El campo :attribute debe ser una cadena de texto.',
            'integer' => 'El campo :attribute debe ser un entero.',
            'min' => 'El campo :attribute debe ser como mínimo :min.',
            'max' => 'El campo :attribute no puede superar :max.',
        ]);
        $query = Application::query()->withCount(ApplicationPayload::counts());
        foreach (['status', 'availability'] as $filter) {
            if (isset($data[$filter])) {
                $query->where($filter, $data[$filter]);
            }
        }
        if (isset($data['search'])) {
            $query->whereRaw('(STRPOS(LOWER(key), LOWER(?)) > 0 OR STRPOS(LOWER(name), LOWER(?)) > 0)', [$data['search'], $data['search']]);
        }
        $applications = $query->orderBy('name')->orderBy('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $applications->getCollection()->map(fn (Application $application): array => $this->payload->admin($application))->all(),
            'meta' => Pagination::meta($applications),
        ]);
    }

    #[OA\Post(
        path: '/api/v1/admin/applications',
        summary: 'Crear una aplicación',
        operationId: 'adminApplicationsStore',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CreateApplicationRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/AdminApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos de entrada no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function store(ApplicationRequest $request, CreateApplication $create): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        try {
            $application = $create->execute($request->validated(), $actor, $request->ip());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['key' => 'La clave ya está registrada.']);
        }

        return response()->json(['application' => $this->payload->admin($application->loadCount(ApplicationPayload::counts()))], 201);
    }

    #[OA\Get(
        path: '/api/v1/admin/applications/{application}',
        summary: 'Consultar una aplicación',
        operationId: 'adminApplicationsShow',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/AdminApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function show(Application $application): JsonResponse
    {
        return response()->json(['application' => $this->payload->admin($application->loadCount(ApplicationPayload::counts()))]);
    }

    #[OA\Patch(
        path: '/api/v1/admin/applications/{application}',
        summary: 'Actualizar parcialmente una aplicación',
        description: 'Enviar key, incluso nula o vacía, devuelve 422. Deshabilitar conserva las activaciones personales.',
        operationId: 'adminApplicationsUpdate',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UpdateApplicationRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/AdminApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, no disponible o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos de entrada no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function update(ApplicationRequest $request, Application $application, UpdateApplication $update): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $application = $update->execute($application, $request->validated(), $actor, $request->ip());

        return response()->json(['application' => $this->payload->admin($application->loadCount(ApplicationPayload::counts()))]);
    }
}
