<?php

namespace Flowt\Transactions\Http\Controllers;

use Carbon\CarbonImmutable;
use Flowt\Transactions\TransactionContext;
use Flowt\Transactions\TransactionSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class TransactionInsightController
{
    public const MAX_SUMMARY_DAYS = 1100;

    #[OA\Get(
        path: '/api/v1/flowt/transactions/summary', operationId: 'flowtTransactionSummary', summary: 'Resumir ingresos y gastos entre dos fechas o de todo el histórico',
        description: 'Movimientos contabilizados de ingreso y gasto entre dos fechas locales incluidas (zona horaria de la cuenta). Las transferencias, los ajustes y los movimientos internos no cuentan, y cada movimiento cuenta por su importe neto de compensaciones. Sin from ni to devuelve el histórico bruto (from y to null): todo lo contabilizado por su importe, sin descontar compensaciones. Totales por divisa y, opcionalmente, grupos por categoría, mes o cartera (por cartera, el neto se reparte en proporción a los apuntes). Como mucho 1100 días.',
        tags: ['Flowt · Movimientos'],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'group_by', in: 'query', schema: new OA\Schema(type: 'string', enum: TransactionSummary::GROUPS)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Resumen', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionSummaryResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Fechas o agrupación inválidas', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function summary(Request $request, TransactionSummary $summary): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required_with:to', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:2100-12-31'],
            'group_by' => ['sometimes', 'nullable', Rule::in(TransactionSummary::GROUPS)],
        ]);
        if (isset($data['from'], $data['to']) && CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) >= self::MAX_SUMMARY_DAYS) {
            throw ValidationException::withMessages(['to' => ['El periodo no puede superar '.self::MAX_SUMMARY_DAYS.' días.']]);
        }

        return response()->json(['data' => $summary->between((string) $request->user()->getAuthIdentifier(), $data['from'] ?? null, $data['to'] ?? null, $data['group_by'] ?? null)]);
    }

    #[OA\Get(
        path: '/api/v1/flowt/transactions/{transaction}/context', operationId: 'flowtTransactionContext', summary: 'Contexto para revisar un movimiento',
        description: 'El movimiento, el correo del banco del que salió (sin el cuerpo), si tiene ticket y hasta 10 movimientos contabilizados del mismo tipo con el mismo concepto en el año anterior, con un recuento de sus categorías.',
        tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Contexto', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionContextResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function context(Request $request, string $transaction, TransactionContext $context): JsonResponse
    {
        $result = $context->forTransaction((string) $request->user()->getAuthIdentifier(), $transaction);

        return $result === null
            ? response()->json(['message' => 'Movimiento no encontrado.'], 404)
            : response()->json(['data' => $result]);
    }
}
