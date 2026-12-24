<?php

namespace Zenith\Health\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Health\Series\HealthSeries;
use Zenith\Health\Series\Metric;
use Zenith\Health\Series\PutHealthMinutes;
use Zenith\Health\Series\PutSleepStages;
use Zenith\Health\Series\WorkoutHealth;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;

/** Series por minuto de Health Connect (24/7), fases del sueño y su cruce con los entrenos. */
class HealthSeriesController
{
    use HandlesZenithExceptions;

    private const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/';

    #[OA\Put(path: '/api/v1/zenith/health/minutes', operationId: 'zenithHealthMinutesPut', tags: ['Zenith salud'], security: [['sessionCookie' => []]], description: 'Puntos por minuto: series[].metric (heart_rate, hrv, spo2, respiratory_rate, steps, active_kcal) y series[].points = [[instante ISO, valor, mínimo?, máximo?, muestras?], ...]. Hasta 20000 puntos por petición; un minuto repetido se sustituye.', responses: [new OA\Response(response: 200, description: 'Puntos guardados por métrica'), new OA\Response(response: 422, description: 'Datos no válidos')])]
    public function putMinutes(Request $request, PutHealthMinutes $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'series' => ['required', 'array', 'min:1', 'max:12'],
            'series.*' => ['required', 'array:metric,points'],
            'series.*.metric' => ['required', Rule::in(array_keys(Metric::ALL))],
            'series.*.points' => ['required', 'array', 'max:'.PutHealthMinutes::MAX_POINTS],
        ], Validation::messages());
        if (array_sum(array_map(fn (array $s): int => count($s['points']), $data['series'])) > PutHealthMinutes::MAX_POINTS) {
            return response()->json(['message' => 'Como mucho '.PutHealthMinutes::MAX_POINTS.' puntos por petición.', 'errors' => ['series' => ['Demasiados puntos.']]], 422);
        }

        return $this->respond(fn (): JsonResponse => response()->json(['data' => ['saved' => $action->execute($user, array_values($data['series']))]]));
    }

    #[OA\Get(path: '/api/v1/zenith/health/minutes', operationId: 'zenithHealthMinutesIndex', tags: ['Zenith salud'], security: [['sessionCookie' => []]], description: 'Serie de una métrica entre from y to (instantes ISO), en tramos de bucket minutos (1 por defecto). Media ponderada (suma en pasos y kcal), mínimo y máximo de cada tramo.', responses: [new OA\Response(response: 200, description: 'Tramos ordenados por tiempo'), new OA\Response(response: 422, description: 'Filtros no válidos')])]
    public function minutes(Request $request, HealthSeries $series): JsonResponse
    {
        $data = $request->validate([
            'metric' => ['required', Rule::in(array_keys(Metric::ALL))],
            'from' => ['required', 'regex:'.self::INSTANT, 'date'],
            'to' => ['required', 'regex:'.self::INSTANT, 'date', 'after:from'],
            'bucket' => ['sometimes', 'integer', 'min:1', 'max:1440'],
        ], Validation::messages());
        [$from, $to, $bucket] = [Carbon::parse($data['from']), Carbon::parse($data['to']), (int) ($data['bucket'] ?? 1)];
        if ($from->diffInMinutes($to) / $bucket > 20000) {
            return response()->json(['message' => 'Rango demasiado grande para ese tramo: usa un bucket mayor.', 'errors' => ['bucket' => ['Como mucho 20000 tramos.']]], 422);
        }

        return response()->json(['data' => $series->read((string) $request->user()->getAuthIdentifier(), $data['metric'], $from, $to, $bucket)]);
    }

    #[OA\Put(path: '/api/v1/zenith/health/sleep-stages', operationId: 'zenithHealthSleepStagesPut', tags: ['Zenith salud'], security: [['sessionCookie' => []]], description: 'Sustituye las fases que empiezan en [from, to) por stages[] = {start, end, stage (in_bed, asleep, awake, light, deep, rem)}.', responses: [new OA\Response(response: 200, description: 'Fases guardadas'), new OA\Response(response: 422, description: 'Datos no válidos')])]
    public function putStages(Request $request, PutSleepStages $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'from' => ['required', 'regex:'.self::INSTANT, 'date'],
            'to' => ['required', 'regex:'.self::INSTANT, 'date', 'after:from'],
            'stages' => ['present', 'array', 'max:5000'],
            'stages.*' => ['required', 'array:start,end,stage'],
            'stages.*.start' => ['required', 'regex:'.self::INSTANT, 'date'],
            'stages.*.end' => ['required', 'regex:'.self::INSTANT, 'date'],
            'stages.*.stage' => ['required', Rule::in(Metric::STAGES)],
        ], Validation::messages());

        return response()->json(['data' => ['saved' => $action->execute($user, $data['from'], $data['to'], array_values($data['stages']))]]);
    }

    #[OA\Get(path: '/api/v1/zenith/health/sleep-stages', operationId: 'zenithHealthSleepStagesIndex', tags: ['Zenith salud'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Fases que se solapan con [from, to)')])]
    public function stages(Request $request, HealthSeries $series): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'regex:'.self::INSTANT, 'date'],
            'to' => ['required', 'regex:'.self::INSTANT, 'date', 'after:from'],
        ], Validation::messages());

        return response()->json(['data' => $series->stages((string) $request->user()->getAuthIdentifier(), Carbon::parse($data['from']), Carbon::parse($data['to']))]);
    }

    #[OA\Get(path: '/api/v1/zenith/health/workouts', operationId: 'zenithHealthWorkoutsIndex', tags: ['Zenith salud'], security: [['sessionCookie' => []]], description: 'Cada entreno terminado con su pulso (medio, mínimo, máximo, zonas, curva, recuperación), pasos y kcal durante el entreno y el resumen de salud de ese día. Filtra por workout_id o por from/to (días locales); limit 5 por defecto, 30 como máximo.', responses: [new OA\Response(response: 200, description: 'Entrenos del más reciente al más antiguo')])]
    public function workouts(Request $request, WorkoutHealth $action): JsonResponse
    {
        $data = $request->validate([
            'workout_id' => ['sometimes', 'uuid'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ], Validation::messages());
        if (isset($data['limit'])) {
            $data['limit'] = (int) $data['limit'];
        }

        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data)]);
    }
}
