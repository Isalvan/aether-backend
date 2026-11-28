<?php

namespace Flowt\Transactions\Http\Controllers;

use Flowt\Transactions\TaxReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class TaxReportController
{
    #[OA\Get(
        path: '/api/v1/flowt/tax-report', operationId: 'flowtTaxReport', summary: 'Carpeta de la Renta de un año',
        description: 'Ingresos y gastos contabilizados del año natural (zona horaria de la cuenta) que cuentan para la Renta: con marca del usuario o, sin ella, con propuesta de la IA. Agrupados por tipo y divisa, en el orden del catálogo.',
        tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'year', in: 'query', required: true, schema: new OA\Schema(type: 'integer', minimum: 2000, maximum: 2100))],
        responses: [
            new OA\Response(response: 200, description: 'Carpeta del año', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTaxReportResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Año inválido', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function show(Request $request, TaxReport $report): JsonResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100']]);

        return response()->json(['data' => $report->forYear((string) $request->user()->getAuthIdentifier(), (int) $data['year'])]);
    }
}
