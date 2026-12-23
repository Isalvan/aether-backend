<?php

namespace Zenith\HubCard\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Zenith\HubCard\HubCard;

class HubCardController
{
    #[OA\Get(path: '/api/v1/zenith/hub-card', operationId: 'zenithHubCard', summary: 'Cuadro de Zenith para el Hub', tags: ['Zenith planificación'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Cuadro', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/HubCard')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 429, description: 'Demasiadas solicitudes')])]
    public function show(Request $request, HubCard $card): JsonResponse
    {
        return response()->json(['data' => $card->forUser((string) $request->user()->getAuthIdentifier())]);
    }
}
