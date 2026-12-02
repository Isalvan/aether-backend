<?php

namespace Zenith\BodyWeight\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;
use Zenith\BodyWeight\Actions\DeleteBodyWeight;
use Zenith\BodyWeight\Actions\GetBodyWeightSummary;
use Zenith\BodyWeight\Actions\ListBodyWeight;
use Zenith\BodyWeight\Actions\PutBodyWeight;
use Zenith\BodyWeight\Models\BodyWeightEntry;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith peso corporal')]
class BodyWeightController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/body-weight', operationId: 'zenithBodyWeightIndex', tags: ['Zenith peso corporal'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, default: 50)),
        new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
    ], responses: [new OA\Response(response: 200, description: 'Entradas por fecha descendente', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithBodyWeight')), new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Filtros no válidos')])]
    public function index(Request $request, ListBodyWeight $action): JsonResponse
    {
        $rules = [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
        if ($request->has('from') && $request->has('to')) {
            $rules['to'][] = 'after_or_equal:from';
        }
        $data = $request->validate($rules, Validation::messages());
        $paginator = $action->execute((string) $request->user()->getAuthIdentifier(), $data);

        return response()->json(['data' => $paginator->getCollection()->map(fn (BodyWeightEntry $entry) => $entry->payload())->all(), 'meta' => Pagination::meta($paginator)]);
    }

    #[OA\Get(path: '/api/v1/zenith/body-weight/summary', operationId: 'zenithBodyWeightSummary', tags: ['Zenith peso corporal'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Resumen por días naturales en la zona local del usuario', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithBodyWeightSummary')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function summary(Request $request, GetBodyWeightSummary $action): JsonResponse
    {
        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier())]);
    }

    #[OA\Put(path: '/api/v1/zenith/body-weight/{date}', operationId: 'zenithBodyWeightPut', tags: ['Zenith peso corporal'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithBodyWeightPut')), responses: [new OA\Response(response: 201, description: 'Entrada creada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithBodyWeight')])), new OA\Response(response: 200, description: 'Entrada actualizada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithBodyWeight')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Fecha o datos no válidos')])]
    public function put(Request $request, string $date, PutBodyWeight $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->validateDate($user, $date);
        $data = $request->validate([
            'weight_kg' => ['required', Validation::number(2, 0, 1000, true)],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'measured_at' => ['sometimes', 'nullable', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/'],
        ], [...Validation::messages(), 'date' => 'El campo :attribute debe ser una fecha-hora ISO 8601 válida.']);
        $entry = $action->execute($user, $date, $data);

        return response()->json(['data' => $entry->payload()], $entry->wasRecentlyCreated ? 201 : 200);
    }

    #[OA\Delete(path: '/api/v1/zenith/body-weight/{date}', operationId: 'zenithBodyWeightDestroy', tags: ['Zenith peso corporal'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 204, description: 'Entrada eliminada'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Entrada no encontrada'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function destroy(Request $request, string $date, DeleteBodyWeight $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']], Validation::messages())->validate();

        return $this->respond(function () use ($user, $date, $action): Response {
            $action->execute($user, $date);

            return response()->noContent();
        });
    }

    private function validateDate(User $user, string $date): void
    {
        $today = now(UserPreference::forUser($user->id)->timezone)->toDateString();
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.$today]], [
            ...Validation::messages(),
            'date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'date.after_or_equal' => 'La fecha no puede ser anterior a 1900.',
            'date.before_or_equal' => 'La fecha no puede ser posterior a hoy.',
        ])->validate();
    }
}
