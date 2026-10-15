<?php

namespace Zenith\Compliance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Zenith\Compliance\Actions\EvaluateRecentWeeks;
use Zenith\Compliance\Models\WeeklyCompliance;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith cumplimiento')]
class ComplianceController
{
    #[OA\Get(path: '/api/v1/zenith/compliance/weeks', operationId: 'zenithComplianceWeeks', tags: ['Zenith cumplimiento'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'weeks', in: 'query', description: 'Número de semanas, incluida la actual; orden descendente', schema: new OA\Schema(type: 'integer', default: 8, minimum: 1, maximum: 104)),
    ], responses: [
        new OA\Response(response: 200, description: 'Evalúa y devuelve las semanas de la propia cuenta', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithComplianceWeek'))])),
        new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Número de semanas no válido'),
    ])]
    public function index(Request $request, EvaluateRecentWeeks $action): JsonResponse
    {
        $data = $request->validate(['weeks' => ['sometimes', 'integer', 'min:1', 'max:'.EvaluateRecentWeeks::MAX_WEEKS]], Validation::messages());
        $states = $action->execute((string) $request->user()->getAuthIdentifier(), (int) ($data['weeks'] ?? 8));

        return response()->json(['data' => array_map(static fn (WeeklyCompliance $state): array => $state->payload(), $states)]);
    }
}
