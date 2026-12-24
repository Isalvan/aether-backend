<?php

namespace Zenith\Health\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;
use Zenith\Health\Actions\DeleteHealthDay;
use Zenith\Health\Actions\ListHealthDays;
use Zenith\Health\Actions\PutHealthDays;
use Zenith\Health\Models\HealthDay;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith salud')]
class HealthController
{
    use HandlesZenithExceptions;

    private const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/';

    #[OA\Get(path: '/api/v1/zenith/health/days', operationId: 'zenithHealthDaysIndex', tags: ['Zenith salud'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 400, default: 90)),
        new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
    ], responses: [new OA\Response(response: 200, description: 'Días por fecha descendente', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithHealthDay')), new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Filtros no válidos')])]
    public function index(Request $request, ListHealthDays $action): JsonResponse
    {
        $rules = [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:400'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
        if ($request->has('from') && $request->has('to')) {
            $rules['to'][] = 'after_or_equal:from';
        }
        $data = $request->validate($rules, Validation::messages());
        $paginator = $action->execute((string) $request->user()->getAuthIdentifier(), $data);

        return response()->json(['data' => $paginator->getCollection()->map(fn (HealthDay $day) => $day->payload())->all(), 'meta' => Pagination::meta($paginator)]);
    }

    #[OA\Put(path: '/api/v1/zenith/health/days', operationId: 'zenithHealthDaysPut', tags: ['Zenith salud'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithHealthDaysPut')), responses: [new OA\Response(response: 200, description: 'Días guardados (fusionados con lo que ya había)', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithHealthDay'))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Datos no válidos')])]
    public function put(Request $request, PutHealthDays $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // El reloj puede ir por delante de la zona de la cuenta: se admite hasta mañana.
        $tomorrow = now(UserPreference::forUser($user->id)->timezone)->addDay()->toDateString();
        $int = fn (int $min, int $max): array => ['sometimes', 'nullable', Validation::integer(), 'integer', "min:$min", "max:$max"];
        $num = fn (int $decimals, float $min, float $max): array => ['sometimes', 'nullable', Validation::number($decimals, $min, $max)];
        $data = $request->validate([
            'days' => ['required', 'array', 'min:1', 'max:400'],
            'days.*' => ['required', 'array:date,steps,distance_km,active_kcal,heart_rate,resting_heart_rate,hrv_ms,spo2,respiratory_rate,vo2max,sleep'],
            'days.*.date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$tomorrow, 'distinct'],
            'days.*.steps' => $int(0, 200000),
            'days.*.distance_km' => $num(2, 0, 500),
            'days.*.active_kcal' => $int(0, 20000),
            'days.*.heart_rate' => ['sometimes', 'nullable', 'array:avg,min,max'],
            'days.*.heart_rate.avg' => $int(20, 250),
            'days.*.heart_rate.min' => $int(20, 250),
            'days.*.heart_rate.max' => $int(20, 250),
            'days.*.resting_heart_rate' => $int(20, 200),
            'days.*.hrv_ms' => $int(1, 500),
            'days.*.spo2' => ['sometimes', 'nullable', 'array:avg,min'],
            'days.*.spo2.avg' => $num(1, 50, 100),
            'days.*.spo2.min' => $num(1, 50, 100),
            'days.*.respiratory_rate' => $num(1, 3, 80),
            'days.*.vo2max' => $num(1, 5, 100),
            'days.*.sleep' => ['sometimes', 'nullable', 'array:minutes,in_bed_minutes,deep_minutes,rem_minutes,light_minutes,awake_minutes,start,end'],
            'days.*.sleep.minutes' => $int(0, 1440),
            'days.*.sleep.in_bed_minutes' => $int(0, 2880),
            'days.*.sleep.deep_minutes' => $int(0, 1440),
            'days.*.sleep.rem_minutes' => $int(0, 1440),
            'days.*.sleep.light_minutes' => $int(0, 1440),
            'days.*.sleep.awake_minutes' => $int(0, 1440),
            'days.*.sleep.start' => ['sometimes', 'nullable', 'date', 'regex:'.self::INSTANT],
            'days.*.sleep.end' => ['sometimes', 'nullable', 'date', 'regex:'.self::INSTANT],
        ], [
            ...Validation::messages(),
            'date' => 'El campo :attribute debe ser una fecha-hora ISO 8601 válida.',
            'days.*.date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'days.*.date.before_or_equal' => 'La fecha no puede ser posterior a mañana.',
            'days.*.date.distinct' => 'Cada día solo puede venir una vez.',
        ]);
        $saved = $action->execute($user, array_values($data['days']));

        return response()->json(['data' => array_map(fn (HealthDay $day) => $day->payload(), $saved)]);
    }

    #[OA\Delete(path: '/api/v1/zenith/health/days/{date}', operationId: 'zenithHealthDaysDestroy', tags: ['Zenith salud'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 204, description: 'Día eliminado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Día no encontrado'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function destroy(Request $request, string $date, DeleteHealthDay $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']], Validation::messages())->validate();

        return $this->respond(function () use ($user, $date, $action): Response {
            $action->execute($user, $date);

            return response()->noContent();
        });
    }
}
