<?php

namespace Zenith\Streak\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;
use Zenith\Streak\Actions\DeleteProtection;
use Zenith\Streak\Actions\GetStreak;
use Zenith\Streak\Actions\ListProtections;
use Zenith\Streak\Actions\PutProtection;
use Zenith\Streak\Models\StreakProtection;

#[OA\Tag(name: 'Zenith racha')]
class StreakController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/streak', operationId: 'zenithStreakShow', tags: ['Zenith racha'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Racha de fuerza por fecha local; semanas de lunes a domingo', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithStreak')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function show(Request $request, GetStreak $action): JsonResponse
    {
        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier())]);
    }

    #[OA\Get(path: '/api/v1/zenith/streak-protections', operationId: 'zenithProtectionsIndex', tags: ['Zenith racha'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')), new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 200, description: 'Justificantes por fecha descendente; por defecto últimos 90 días; máximo 400 días inclusivos', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithStreakProtection'))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Rango no válido')])]
    public function index(Request $request, ListProtections $action): JsonResponse|Response
    {
        $data = $request->validate(['from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:1900-01-01']], Validation::messages());

        return $this->respond(fn () => response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data)->map(fn (StreakProtection $protection) => $protection->payload())->all()]));
    }

    #[OA\Put(path: '/api/v1/zenith/streak-protections/{date}', operationId: 'zenithProtectionsPut', tags: ['Zenith racha'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithStreakProtectionInput')), responses: [new OA\Response(response: 201, description: 'Justificante creado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithStreakProtection')])), new OA\Response(response: 200, description: 'Justificante actualizado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithStreakProtection')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Fecha (1900 a hoy +366 días) o datos no válidos')])]
    public function put(Request $request, string $date, PutProtection $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $last = CarbonImmutable::now(UserPreference::forUser($user->id)->timezone)->addDays(366)->toDateString();
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.$last]], Validation::messages())->validate();
        if (is_string($request->input('zone'))) {
            $request->merge(['zone' => trim($request->input('zone'))]);
        }
        $data = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', StreakProtection::REASONS)],
            'zone' => ['sometimes', 'nullable', 'string', 'min:1', 'max:100', 'prohibited_unless:reason,injury'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], Validation::messages());
        $protection = $action->execute($user, $date, $data);

        return response()->json(['data' => $protection->payload()], $protection->wasRecentlyCreated ? 201 : 200);
    }

    #[OA\Delete(path: '/api/v1/zenith/streak-protections/{date}', operationId: 'zenithProtectionsDestroy', tags: ['Zenith racha'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 204, description: 'Justificante eliminado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Justificante no encontrado'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function destroy(Request $request, string $date, DeleteProtection $action): JsonResponse|Response
    {
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01']], Validation::messages())->validate();
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $date, $action): Response {
            $action->execute($user, $date);

            return response()->noContent();
        });
    }
}
