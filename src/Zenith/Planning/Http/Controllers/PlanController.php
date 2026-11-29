<?php

namespace Zenith\Planning\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Planning\Actions\DiscardPendingPlan;
use Zenith\Planning\Actions\GetPlan;
use Zenith\Planning\Actions\SavePlan;
use Zenith\Planning\Actions\ScheduleTemplates;
use Zenith\Planning\Http\ValidateScheduleDocument;
use Zenith\Planning\Models\PlanVersion;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith planificación')]
class PlanController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/plan', operationId: 'zenithPlanShow', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Plan vigente o vacío sin persistir', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlan')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function show(Request $request, GetPlan $action): JsonResponse
    {
        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier())]);
    }

    #[OA\Put(path: '/api/v1/zenith/plan', operationId: 'zenithPlanReplace', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithPlanInput')), responses: [new OA\Response(response: 200, description: 'Plan reemplazado atómicamente', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlan')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Documento o rutina no válido')])]
    public function replace(Request $request, ValidateScheduleDocument $validate, SavePlan $action, GetPlan $get): JsonResponse|Response
    {
        $data = $validate->execute($request);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($action, $user, $data, $get): JsonResponse {
            $action->execute($user, $data);

            return response()->json(['data' => $get->execute($user->id)]);
        });
    }

    #[OA\Delete(path: '/api/v1/zenith/plan/pending', operationId: 'zenithPlanDiscardPending', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Cambio pendiente descartado (si lo había) y plan vigente', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlan')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function discardPending(Request $request, DiscardPendingPlan $action, GetPlan $get): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $action->execute($user);

        return response()->json(['data' => $get->execute($user->id)]);
    }

    #[OA\Get(path: '/api/v1/zenith/plan/versions', operationId: 'zenithPlanVersions', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Historial del plan por fecha de entrada en vigor ascendente', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithPlanVersion'))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function versions(Request $request): JsonResponse
    {
        $versions = PlanVersion::query()->where('user_id', (string) $request->user()->getAuthIdentifier())->orderBy('effective_from')->get();

        return response()->json(['data' => $versions->map(fn (PlanVersion $version) => $version->payload())->all()]);
    }

    #[OA\Get(path: '/api/v1/zenith/plan/day', operationId: 'zenithPlanDay', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'date', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))], responses: [new OA\Response(response: 200, description: 'Rutina y fuerza completada del día local', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlanDay')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function day(Request $request, GetPlan $action): JsonResponse
    {
        $data = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:1900-01-01']], Validation::messages());

        return response()->json(['data' => $action->day((string) $request->user()->getAuthIdentifier(), $data['date'] ?? null)]);
    }

    #[OA\Post(path: '/api/v1/zenith/plan/save-as-template', operationId: 'zenithPlanSaveAsTemplate', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 160)])), responses: [new OA\Response(response: 201, description: 'Plan copiado a plantilla', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlanTemplate')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Nombre o límite no válido')])]
    public function saveAsTemplate(Request $request, ScheduleTemplates $action): JsonResponse|Response
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $data = $request->validate(['name' => ['required', 'string', 'min:1', 'max:160']], Validation::messages());
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => response()->json(['data' => $action->savePlan($user, $data['name'])->payload('')], 201));
    }
}
