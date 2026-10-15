<?php

namespace Zenith\Stats\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\System\Http\Pagination;
use Zenith\Exercises\Models\Exercise;
use Zenith\PersonalBests\Actions\ListPersonalBests;
use Zenith\PersonalBests\Actions\RebuildPersonalBests;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;
use Zenith\Stats\Actions\GetExerciseHistory;
use Zenith\Stats\Actions\GetStatsSummary;

#[OA\Tag(name: 'Zenith estadísticas')]
class StatsController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/exercises/{exercise}/history', operationId: 'zenithExerciseHistory', tags: ['Zenith estadísticas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'exercise', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')), new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50, default: 10)), new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))], responses: [new OA\Response(response: 200, description: 'Sesiones por fin e id descendentes', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithExerciseHistory')), new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta')])), new OA\Response(response: 404, description: 'Ejercicio no encontrado'), new OA\Response(response: 422, description: 'Paginación inválida'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function history(Request $request, string $exercise, GetExerciseHistory $action): JsonResponse|Response
    {
        $userId = (string) $request->user()->getAuthIdentifier();

        return $this->respond(function () use ($request, $exercise, $action, $userId): JsonResponse {
            $action->ensureVisible($userId, $exercise);
            $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1']], Validation::messages());
            $page = $action->execute($userId, $exercise, (int) ($data['per_page'] ?? 10));

            return response()->json(['data' => $page->items(), 'meta' => Pagination::meta($page)]);
        });
    }

    #[OA\Get(path: '/api/v1/zenith/exercises/{exercise}/last', operationId: 'zenithExerciseLast', tags: ['Zenith estadísticas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'exercise', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Última sesión o null', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithExerciseHistory', nullable: true)])), new OA\Response(response: 404, description: 'Ejercicio no encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function last(Request $request, string $exercise, GetExerciseHistory $action): JsonResponse|Response
    {
        return $this->respond(fn () => response()->json(['data' => $action->last((string) $request->user()->getAuthIdentifier(), $exercise)]));
    }

    #[OA\Get(path: '/api/v1/zenith/personal-bests', operationId: 'zenithPersonalBestsIndex', tags: ['Zenith estadísticas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'muscle', in: 'query', schema: new OA\Schema(type: 'string', enum: Exercise::MUSCLES))], responses: [new OA\Response(response: 200, description: 'Proyección vigente ordenada por nombre', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithPersonalBest'))])), new OA\Response(response: 422, description: 'Músculo inválido'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function personalBests(Request $request, ListPersonalBests $action): JsonResponse
    {
        $data = $request->validate(['muscle' => ['sometimes', 'string', 'in:'.implode(',', Exercise::MUSCLES)]], Validation::messages());

        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data['muscle'] ?? null)]);
    }

    #[OA\Post(path: '/api/v1/zenith/personal-bests/rebuild', operationId: 'zenithPersonalBestsRebuild', tags: ['Zenith estadísticas'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Reconstrucción idempotente de la cuenta', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithPersonalBest'))])), new OA\Response(response: 429, description: 'Límite sensible'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function rebuild(Request $request, RebuildPersonalBests $action, ListPersonalBests $list): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $action->execute($userId);

        return response()->json(['data' => $list->execute($userId)]);
    }

    #[OA\Get(path: '/api/v1/zenith/stats/summary', operationId: 'zenithStatsSummary', tags: ['Zenith estadísticas'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')), new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 200, description: 'Rango local inclusivo de máximo 366 días; últimos 28 por defecto', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithStatsSummary')])), new OA\Response(response: 422, description: 'Rango inválido'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function summary(Request $request, GetStatsSummary $action): JsonResponse|Response
    {
        $data = $request->validate(['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d']], Validation::messages());

        return $this->respond(fn () => response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data)]));
    }
}
