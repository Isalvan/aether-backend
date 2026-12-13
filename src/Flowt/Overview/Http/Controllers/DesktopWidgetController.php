<?php

namespace Flowt\Overview\Http\Controllers;

use Flowt\Overview\FlowtOverview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** Resumen mínimo para un widget de escritorio: carteras activas con su saldo y totales del mes. */
class DesktopWidgetController
{
    #[OA\Get(
        path: '/widget/flowt/summary', operationId: 'flowtDesktopWidgetSummary', summary: 'Saldos de las carteras para un widget de escritorio',
        description: 'Se autentica solo con un token MCP de Flowt (basta de lectura), nunca con la cookie de sesión. Admite CORS desde cualquier origen sin credenciales para que lo use un webview de escritorio (por ejemplo, Seelen UI). Devuelve las carteras activas con su saldo, los totales por divisa y los totales del mes en curso.',
        tags: ['Flowt · Movimientos'], security: [['bearerToken' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Resumen', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', type: 'object', properties: [
                new OA\Property(property: 'today', type: 'string', format: 'date'),
                new OA\Property(property: 'base_currency', type: 'string'),
                new OA\Property(property: 'wallets', type: 'array', items: new OA\Items(type: 'object', properties: [
                    new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'currency', type: 'string'),
                    new OA\Property(property: 'wallet_type', type: 'string'), new OA\Property(property: 'balance_minor', type: 'integer'),
                    new OA\Property(property: 'goal_amount_minor', type: 'integer', nullable: true),
                ])),
                new OA\Property(property: 'wallet_totals', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'current_month', type: 'array', items: new OA\Items(type: 'object')),
            ])])),
            new OA\Response(response: 401, description: 'Sin token MCP válido'),
            new OA\Response(response: 403, description: 'El token no es de Flowt o la cuenta no tiene acceso'),
        ]
    )]
    public function show(Request $request, FlowtOverview $overview): JsonResponse
    {
        $data = $overview->forUser((string) $request->user()->getAuthIdentifier());

        return response()->json(['data' => [
            'today' => $data['today'],
            'base_currency' => $data['base_currency'],
            'wallets' => array_map(fn (array $wallet): array => [
                'name' => $wallet['name'], 'currency' => $wallet['currency'], 'wallet_type' => $wallet['wallet_type'],
                'balance_minor' => $wallet['balance_minor'], 'goal_amount_minor' => $wallet['goal_amount_minor'],
            ], $data['wallets']),
            'wallet_totals' => $data['wallet_totals'],
            'current_month' => $data['current_month']['totals'],
        ]])->header('Cache-Control', 'no-store');
    }
}
