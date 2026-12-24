<?php

namespace Flowt\Overview\Http\Controllers;

use Flowt\Overview\HubCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class HubCardController
{
    #[OA\Get(
        path: '/api/v1/flowt/hub-card', operationId: 'flowtHubCard', summary: 'Cuadro de Flowt para el Hub',
        tags: ['Flowt · Movimientos'],
        responses: [
            new OA\Response(response: 200, description: 'Cuadro', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/HubCard')])),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function show(Request $request, HubCard $card): JsonResponse
    {
        return response()->json(['data' => $card->forUser((string) $request->user()->getAuthIdentifier())]);
    }
}
