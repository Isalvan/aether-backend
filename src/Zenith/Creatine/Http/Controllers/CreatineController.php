<?php

namespace Zenith\Creatine\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Platform\Accounts\Models\UserPreference;
use Platform\System\Http\Pagination;
use Zenith\Creatine\Models\CreatineIntake;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith creatina')]
class CreatineController
{
    #[OA\Get(path: '/api/v1/zenith/creatine', operationId: 'zenithCreatineIndex', tags: ['Zenith creatina'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, default: 200)),
        new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
    ], responses: [new OA\Response(response: 200, description: 'Días tomados, del más reciente al más antiguo'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:200'], 'page' => ['sometimes', 'integer', 'min:1']], Validation::messages());
        $paginator = CreatineIntake::query()->where('user_id', $request->user()->getAuthIdentifier())
            ->orderByDesc('day')->paginate((int) ($data['per_page'] ?? 200));

        return response()->json(['data' => $paginator->getCollection()->map(fn (CreatineIntake $intake) => $intake->payload())->all(), 'meta' => Pagination::meta($paginator)]);
    }

    #[OA\Put(path: '/api/v1/zenith/creatine/{date}', operationId: 'zenithCreatinePut', tags: ['Zenith creatina'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'time', type: 'string', nullable: true, example: '21:05')])), responses: [new OA\Response(response: 200, description: 'Día marcado como tomado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Fecha u hora no válidas')])]
    public function put(Request $request, string $date): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        // Un día de margen sobre «hoy» para quien viaja a una zona adelantada.
        $limit = now(UserPreference::forUser($userId)->timezone)->addDay()->toDateString();
        Validator::make(['date' => $date], ['date' => ['date_format:Y-m-d', 'before_or_equal:'.$limit]], Validation::messages())->validate();
        $data = $request->validate(['time' => ['sometimes', 'nullable', 'date_format:H:i']], Validation::messages());

        // Atómico: dos dispositivos pueden marcar el mismo día a la vez.
        CreatineIntake::query()->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'day' => $date,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $intake = CreatineIntake::query()->where('user_id', $userId)->where('day', $date)->firstOrFail();
        if (isset($data['time'])) {
            $intake->update(['taken_time' => $data['time']]);
        }

        return response()->json(['data' => $intake->payload()]);
    }

    #[OA\Delete(path: '/api/v1/zenith/creatine/{date}', operationId: 'zenithCreatineDestroy', tags: ['Zenith creatina'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 204, description: 'El día queda como no tomado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function destroy(Request $request, string $date): Response
    {
        Validator::make(['date' => $date], ['date' => ['date_format:Y-m-d']], Validation::messages())->validate();
        CreatineIntake::query()->where('user_id', $request->user()->getAuthIdentifier())->where('day', $date)->delete();

        return response()->noContent();
    }
}
