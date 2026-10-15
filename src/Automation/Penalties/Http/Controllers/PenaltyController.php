<?php

namespace Automation\Penalties\Http\Controllers;

use Automation\Penalties\Models\Penalty;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\System\Http\Pagination;

class PenaltyController
{
    #[OA\Get(
        path: '/api/v1/automation/penalties', operationId: 'automationPenaltiesIndex', tags: ['Automation · Multas'],
        summary: 'Listar las multas propias, paginadas', security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)), new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100))],
        responses: [new OA\Response(response: 200, description: 'Multas propias', content: new OA\JsonContent(ref: '#/components/schemas/AutomationPenaltiesResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 422, description: 'Paginación no válida'), new OA\Response(response: 429, description: 'Demasiadas solicitudes')]
    )]
    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => Pagination::perPageRules(), 'page' => ['sometimes', 'integer', 'min:1']]);
        $paginator = Penalty::query()->where('user_id', (string) $request->user()->getAuthIdentifier())
            ->orderByDesc('week_start')->orderByDesc('unit')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (Penalty $penalty): array => [
                'id' => $penalty->id, 'week_start' => $penalty->week_start->toDateString(), 'unit' => $penalty->unit,
                'amount_minor' => $penalty->amount_minor, 'currency' => $penalty->currency,
                'source_wallet_id' => $penalty->source_wallet_id, 'target_wallet_id' => $penalty->target_wallet_id,
                'status' => $penalty->status, 'rejection_reason' => $penalty->rejection_reason, 'transaction_id' => $penalty->transaction_id,
                'requested_at' => $penalty->requested_at?->toISOString(), 'posted_at' => $penalty->posted_at?->toISOString(),
                'refund_requested_at' => $penalty->refund_requested_at?->toISOString(), 'refunded_at' => $penalty->refunded_at?->toISOString(),
            ])->all(),
            'meta' => Pagination::meta($paginator),
        ]);
    }
}
