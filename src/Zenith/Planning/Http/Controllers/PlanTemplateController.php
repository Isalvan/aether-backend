<?php

namespace Zenith\Planning\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Planning\Actions\GetPlan;
use Zenith\Planning\Actions\ScheduleTemplates;
use Zenith\Planning\Http\ValidateScheduleDocument;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;
use Zenith\Shared\Support\ClientKey;

class PlanTemplateController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/plan-templates', operationId: 'zenithPlanTemplatesIndex', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'include', in: 'query', description: 'weeks devuelve plantillas completas (ZenithPlanTemplate)', schema: new OA\Schema(type: 'string', enum: ['weeks']))], responses: [new OA\Response(response: 200, description: 'Resúmenes (o plantillas completas con include=weeks) por nombre e id', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(oneOf: [new OA\Schema(ref: '#/components/schemas/ZenithPlanTemplateSummary'), new OA\Schema(ref: '#/components/schemas/ZenithPlanTemplate')]))])), new OA\Response(response: 422, description: 'include no válido'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function index(Request $request, ScheduleTemplates $action): JsonResponse
    {
        $data = $request->validate(['include' => ['sometimes', 'string', 'in:weeks']], Validation::messages());

        return response()->json(['data' => $action->index((string) $request->user()->getAuthIdentifier(), ($data['include'] ?? null) === 'weeks')]);
    }

    #[OA\Post(path: '/api/v1/zenith/plan-templates', operationId: 'zenithPlanTemplatesStore', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithPlanTemplateInput')), responses: [new OA\Response(response: 201, description: 'Plantilla creada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlanTemplate')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Documento o límite no válido')])]
    public function store(Request $request, ValidateScheduleDocument $validate, ScheduleTemplates $action): JsonResponse|Response
    {
        $data = $validate->execute($request, true);
        $data += $request->validate(['id' => ClientKey::rule()], Validation::messages());
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => response()->json(['data' => $action->create($user, $data)->payload('')], 201));
    }

    #[OA\Get(path: '/api/v1/zenith/plan-templates/{template}', operationId: 'zenithPlanTemplatesShow', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'template', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Plantilla completa', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlanTemplate')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Plantilla no encontrada')])]
    public function show(Request $request, string $template, ScheduleTemplates $action): JsonResponse|Response
    {
        return $this->respond(fn () => response()->json(['data' => $action->get((string) $request->user()->getAuthIdentifier(), $template)->payload('')]));
    }

    #[OA\Put(path: '/api/v1/zenith/plan-templates/{template}', operationId: 'zenithPlanTemplatesReplace', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'template', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithPlanTemplateInput')), responses: [new OA\Response(response: 200, description: 'Plantilla reemplazada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlanTemplate')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Plantilla no encontrada'), new OA\Response(response: 422, description: 'Documento no válido')])]
    public function replace(Request $request, string $template, ValidateScheduleDocument $validate, ScheduleTemplates $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $user, $template, $validate, $action): JsonResponse {
            $action->get($user->id, $template);

            return response()->json(['data' => $action->replace($user, $template, $validate->execute($request, true))->payload('')]);
        });
    }

    #[OA\Delete(path: '/api/v1/zenith/plan-templates/{template}', operationId: 'zenithPlanTemplatesDestroy', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'template', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 204, description: 'Eliminada lógicamente'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Plantilla no encontrada')])]
    public function destroy(Request $request, string $template, ScheduleTemplates $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $template, $action): Response {
            $action->delete($user, $template);

            return response()->noContent();
        });
    }

    #[OA\Post(path: '/api/v1/zenith/plan-templates/{template}/apply', operationId: 'zenithPlanTemplatesApply', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'template', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'start_date', type: 'string', format: 'date')])), responses: [new OA\Response(response: 200, description: 'Copia al plan con semana manual nula e inicio por defecto hoy', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPlan')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Plantilla no encontrada'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function apply(Request $request, string $template, ScheduleTemplates $action, GetPlan $get): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $user, $template, $action, $get): JsonResponse {
            $action->get($user->id, $template);
            $data = $request->validate(['start_date' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:1900-01-01']], Validation::messages());

            $action->apply($user, $template, $data['start_date'] ?? null);

            return response()->json(['data' => $get->execute($user->id)]);
        });
    }
}
