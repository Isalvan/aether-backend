<?php

namespace Flowt\Transactions\Http\Controllers;

use Closure;
use Flowt\Transactions\Actions\CompensateTransaction;
use Flowt\Transactions\Actions\RemoveCompensation;
use Flowt\Transactions\Exceptions\CompensationRejected;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

class CompensationController
{
    #[OA\Post(
        path: '/api/v1/flowt/transactions/{transaction}/compensations', operationId: 'flowtTransactionCompensate',
        summary: 'Compensar un ingreso o gasto con movimientos del tipo contrario',
        description: 'Misma cuenta y divisa, ambos contabilizados. Todo o nada; el importe se suma al enlace existente. Solo cuentan enlaces cuyos dos movimientos siguen contabilizados. No cambia saldos de carteras.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtCompensationRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Movimiento actualizado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento base no encontrado o ajeno'),
            new OA\Response(response: 422, description: 'Asignaciones inválidas o disponible insuficiente', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function store(Request $request, string $transaction, CompensateTransaction $compensate): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! Transaction::query()->where('user_id', $actor->id)->whereKey($transaction)->exists()) {
            return $this->notFound();
        }
        /** @var array{allocations: list<array{transaction_id: string, amount_minor: int}>} $data */
        $data = $request->validate([
            'allocations' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'allocations.*' => ['required', 'array:transaction_id,amount_minor'],
            'allocations.*.transaction_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'allocations.*.amount_minor' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) || $value <= 0) {
                    $fail('El importe debe ser un número JSON entero mayor que cero.');
                }
            }],
        ]);
        try {
            $model = $compensate->execute($actor, $transaction, $data['allocations']);
        } catch (CompensationRejected $exception) {
            return response()->json([
                'message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]],
            ], $exception->status);
        }

        return $model === null ? $this->notFound() : response()->json(['data' => TransactionResource::make($model)]);
    }

    #[OA\Delete(
        path: '/api/v1/flowt/transactions/{transaction}/compensations/{other}', operationId: 'flowtTransactionRemoveCompensation',
        summary: 'Quitar el enlace entre dos movimientos propios, aunque estén anulados',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [
            new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'other', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Movimiento actualizado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimientos o enlace no encontrados o ajenos'),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function destroy(Request $request, string $transaction, string $other, RemoveCompensation $remove): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $model = $remove->execute($actor, $transaction, $other);

        return $model === null ? $this->notFound() : response()->json(['data' => TransactionResource::make($model)]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Movimiento o compensación no encontrado.'], 404);
    }
}
