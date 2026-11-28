<?php

namespace Flowt\Receipts\Http\Controllers;

use Flowt\Receipts\Actions\SaveReceipt;
use Flowt\Receipts\Http\ReceiptInput;
use Flowt\Receipts\Http\ReceiptResource;
use Flowt\Receipts\Models\Receipt;
use Flowt\Receipts\ReceiptPayments;
use Flowt\Receipts\ReceiptRejected;
use Flowt\Receipts\ReceiptSplit;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

#[OA\Tag(name: 'Flowt · Tickets', description: 'Detalle de ticket de un gasto y reparto entre personas')]
class ReceiptController
{
    #[OA\Post(
        path: '/api/v1/flowt/receipts/split', operationId: 'flowtReceiptSplit',
        summary: 'Calcular el reparto de un ticket sin guardar nada',
        description: 'Una línea sin personas se reparte entre todas. La diferencia entre el total y la suma de las líneas se reparte en proporción al subtotal de cada persona. La suma de las partes es exactamente total_minor.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Tickets'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptSplitRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Parte de cada persona', content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptSplitResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Datos inválidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function split(Request $request): JsonResponse
    {
        /** @var array{total_minor: int, lines: list<array{amount_minor: int, people?: list<int>}>, people: list<array{name: string, is_me?: bool}>} $data */
        $data = $request->validate(ReceiptInput::splitRules());
        $this->throwCrossErrors($data);
        $people = ReceiptInput::normalizePeople($data['people']);
        $amounts = ReceiptSplit::amounts($data['total_minor'], $data['lines'], count($people));
        $linesTotal = array_sum(array_column($data['lines'], 'amount_minor'));

        return response()->json(['data' => [
            'total_minor' => $data['total_minor'], 'lines_total_minor' => $linesTotal,
            'difference_minor' => $data['total_minor'] - $linesTotal,
            'people' => array_map(fn (array $person, int $amount): array => [...$person, 'amount_minor' => $amount], $people, $amounts),
        ]]);
    }

    #[OA\Get(
        path: '/api/v1/flowt/transactions/{transaction}/receipt', operationId: 'flowtReceiptShow',
        summary: 'Consultar el detalle de ticket de un gasto propio',
        security: [['sessionCookie' => []]], tags: ['Flowt · Tickets'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Ticket', content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado, ajeno o sin ticket'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function show(Request $request, string $transaction, ReceiptPayments $payments): JsonResponse
    {
        $model = $this->transaction($request, $transaction);
        $receipt = $model === null ? null : Receipt::query()->where('user_id', $model->user_id)->where('transaction_id', $model->id)->first();

        return $model === null || $receipt === null
            ? response()->json(['message' => 'Ticket no encontrado.'], 404)
            : response()->json(['data' => ReceiptResource::make($receipt, $model->amount_minor, $payments->paid($model, $receipt))]);
    }

    #[OA\Put(
        path: '/api/v1/flowt/transactions/{transaction}/receipt', operationId: 'flowtReceiptUpdate',
        summary: 'Guardar o sustituir el detalle de ticket de un gasto propio contabilizado',
        description: 'Si se envía people, el reparto se calcula sobre el importe del gasto. El importe del gasto y los saldos no cambian.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Tickets'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Ticket guardado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'),
            new OA\Response(response: 409, description: 'Movimiento anulado'),
            new OA\Response(response: 422, description: 'Datos inválidos o el movimiento no es un gasto', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function update(Request $request, string $transaction, SaveReceipt $save, ReceiptPayments $payments): JsonResponse
    {
        if ($this->transaction($request, $transaction) === null) {
            return response()->json(['message' => 'Movimiento no encontrado.'], 404);
        }
        /** @var array{merchant: string, scanned?: bool, lines: list<array{description: string, quantity?: int|float, amount_minor: int, people?: list<int>}>, people?: list<array{name: string, is_me?: bool}>|null} $data */
        $data = $request->validate(ReceiptInput::receiptRules());
        $this->throwCrossErrors($data);
        try {
            $receipt = $save->execute((string) $request->user()->getAuthIdentifier(), $transaction, [
                'merchant' => trim($data['merchant']), 'lines' => ReceiptInput::normalizeLines($data['lines']),
                'people' => isset($data['people']) ? ReceiptInput::normalizePeople($data['people']) : null,
                'scanned' => (bool) ($data['scanned'] ?? false),
            ]);
        } catch (ReceiptRejected $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]]], $exception->status);
        }
        if ($receipt === null) {
            return response()->json(['message' => 'Movimiento no encontrado.'], 404);
        }
        /** @var Transaction $model */
        $model = $receipt->transaction()->firstOrFail();

        return response()->json(['data' => ReceiptResource::make($receipt, $model->amount_minor, $payments->paid($model, $receipt))]);
    }

    #[OA\Get(
        path: '/api/v1/flowt/transactions/{transaction}/receipt/payments', operationId: 'flowtReceiptPayments',
        summary: 'Proponer los ingresos que parecen la parte de cada persona del ticket',
        description: 'Ingresos contabilizados entre el día del gasto y 30 días después, compensables con él, cuyo importe es la parte de alguien que aún no ha pagado. Para aceptar una propuesta, POST /transactions/{transaction}/compensations con ese ingreso.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Tickets'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Propuestas, de más a menos confianza', content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptPaymentsResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado, ajeno o sin ticket'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function payments(Request $request, string $transaction, ReceiptPayments $payments): JsonResponse
    {
        $model = $this->transaction($request, $transaction);
        $receipt = $model === null ? null : Receipt::query()->where('user_id', $model->user_id)->where('transaction_id', $model->id)->first();
        if ($model === null || $receipt === null) {
            return response()->json(['message' => 'Ticket no encontrado.'], 404);
        }

        return response()->json(['data' => $model->isVoided() ? [] : $payments->suggestions($model, $receipt)]);
    }

    #[OA\Delete(
        path: '/api/v1/flowt/transactions/{transaction}/receipt', operationId: 'flowtReceiptDestroy',
        summary: 'Quitar el detalle de ticket de un gasto propio', description: 'Idempotente: sin ticket también devuelve 204.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Tickets'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 204, description: 'Ticket eliminado'),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function destroy(Request $request, string $transaction): JsonResponse
    {
        $model = $this->transaction($request, $transaction);
        if ($model === null) {
            return response()->json(['message' => 'Movimiento no encontrado.'], 404);
        }
        DB::table('flowt_receipts')->where('user_id', $model->user_id)->where('transaction_id', $model->id)->delete();

        return response()->json(null, 204);
    }

    private function transaction(Request $request, string $id): ?Transaction
    {
        return Transaction::query()->where('user_id', $request->user()->getAuthIdentifier())->whereKey($id)->first();
    }

    /** @param array<string, mixed> $data */
    private function throwCrossErrors(array $data): void
    {
        /** @var array{lines: list<array{people?: list<int>}>, people?: list<array{name: string, is_me?: bool}>|null} $data */
        $errors = ReceiptInput::crossErrors($data);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
