<?php

namespace Zenith\Routines\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Routines\Actions\CreateRoutine;
use Zenith\Routines\Actions\DeleteRoutine;
use Zenith\Routines\Actions\DuplicateRoutine;
use Zenith\Routines\Actions\GetRoutine;
use Zenith\Routines\Actions\ListRoutines;
use Zenith\Routines\Actions\ReplaceRoutine;
use Zenith\Routines\Actions\SetRoutineActive;
use Zenith\Routines\Http\ValidateRoutineDocument;
use Zenith\Routines\Models\Routine;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith rutinas')]
class RoutineController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/routines', operationId: 'zenithRoutinesIndex', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['active', 'archived', 'all'], default: 'active')), new OA\Parameter(name: 'include', in: 'query', description: 'slots devuelve documentos completos (ZenithRoutine) en vez de resúmenes', schema: new OA\Schema(type: 'string', enum: ['slots']))], responses: [new OA\Response(response: 200, description: 'Resúmenes (o documentos completos con include=slots) ordenados por nombre e id', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(oneOf: [new OA\Schema(ref: '#/components/schemas/ZenithRoutineSummary'), new OA\Schema(ref: '#/components/schemas/ZenithRoutine')]))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Filtro no válido')])]
    public function index(Request $request, ListRoutines $action): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'string', 'in:active,archived,all'], 'include' => ['sometimes', 'string', 'in:slots']], Validation::messages());
        $full = ($data['include'] ?? null) === 'slots';

        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data['status'] ?? 'active', $full)->map(fn (Routine $routine) => $routine->payload(! $full))->all()]);
    }

    #[OA\Post(path: '/api/v1/zenith/routines', operationId: 'zenithRoutinesStore', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithRoutineCreate')), responses: [new OA\Response(response: 201, description: 'Rutina creada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithRoutine')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Validación o límite')])]
    public function store(Request $request, ValidateRoutineDocument $validate, CreateRoutine $action): JsonResponse|Response
    {
        $data = $validate->execute($request, false);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => response()->json(['data' => $action->execute($user, $data)->payload()], 201));
    }

    #[OA\Get(path: '/api/v1/zenith/routines/{routine}', operationId: 'zenithRoutinesShow', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'routine', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Documento completo', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithRoutine')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Rutina no encontrada')])]
    public function show(Request $request, string $routine, GetRoutine $action): JsonResponse|Response
    {
        return $this->respond(fn () => response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $routine)->payload()]));
    }

    #[OA\Put(path: '/api/v1/zenith/routines/{routine}', operationId: 'zenithRoutinesReplace', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'routine', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithRoutineReplace')), responses: [new OA\Response(response: 200, description: 'Documento reemplazado; incrementa versión', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithRoutine')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Rutina no encontrada'), new OA\Response(response: 409, description: 'Conflicto de versión; ningún cambio', content: new OA\JsonContent(ref: '#/components/schemas/ZenithRoutineConflict')), new OA\Response(response: 422, description: 'Documento no válido')])]
    public function replace(Request $request, string $routine, GetRoutine $get, ValidateRoutineDocument $validate, ReplaceRoutine $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $routine, $user, $get, $validate, $action): JsonResponse {
            $get->execute($user->id, $routine);

            return response()->json(['data' => $action->execute($user, $routine, $validate->execute($request, true))->payload()]);
        });
    }

    #[OA\Patch(path: '/api/v1/zenith/routines/{routine}', operationId: 'zenithRoutinesArchive', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'routine', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['is_active'], properties: [new OA\Property(property: 'is_active', type: 'boolean')])), responses: [new OA\Response(response: 200, description: 'Archivada o recuperada; conserva versión', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithRoutine')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Rutina no encontrada'), new OA\Response(response: 422, description: 'Datos no válidos')])]
    public function archive(Request $request, string $routine, GetRoutine $get, SetRoutineActive $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $routine, $user, $get, $action): JsonResponse {
            $get->execute($user->id, $routine);
            $data = $request->validate(['is_active' => ['required', 'boolean']], Validation::messages());

            return response()->json(['data' => $action->execute($user, $routine, (bool) $data['is_active'])->payload()]);
        });
    }

    #[OA\Post(path: '/api/v1/zenith/routines/{routine}/duplicate', operationId: 'zenithRoutinesDuplicate', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'routine', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 201, description: 'Copia activa con versión 1', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithRoutine')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Rutina no encontrada'), new OA\Response(response: 422, description: 'Límite de rutinas')])]
    public function duplicate(Request $request, string $routine, DuplicateRoutine $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => response()->json(['data' => $action->execute($user, $routine)->payload()], 201));
    }

    #[OA\Delete(path: '/api/v1/zenith/routines/{routine}', operationId: 'zenithRoutinesDestroy', tags: ['Zenith rutinas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'routine', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 204, description: 'Eliminada lógicamente'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Rutina no encontrada')])]
    public function destroy(Request $request, string $routine, DeleteRoutine $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $routine, $action): Response {
            $action->execute($user, $routine);

            return response()->noContent();
        });
    }
}
