<?php

namespace Flowt\Overview\Http\Controllers;

use Flowt\Overview\FlowtOverview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class OverviewController
{
    #[OA\Get(
        path: '/api/v1/flowt/overview', operationId: 'flowtOverview', summary: 'Resumen del estado de Flowt',
        description: 'Carteras activas con saldo y deuda, totales por divisa, ingresos y gastos del mes natural en curso (hasta hoy) y del anterior con las cinco categorías de más gasto del mes, suscripciones activas con su coste mensual en la divisa base y los cobros de los próximos 7 días, y el número de correos del banco pendientes de revisión.',
        tags: ['Flowt · Movimientos'],
        responses: [
            new OA\Response(response: 200, description: 'Resumen', content: new OA\JsonContent(ref: '#/components/schemas/FlowtOverviewResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function show(Request $request, FlowtOverview $overview): JsonResponse
    {
        return response()->json(['data' => $overview->forUser((string) $request->user()->getAuthIdentifier())]);
    }
}
