<?php

namespace Flowt\Transactions\Http\Controllers;

use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionDismissal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

/**
 * Avisos de Inicio que el usuario descarta para que no vuelvan a salir: «no es duplicado» y propuestas de compensación.
 */
class DismissalController
{
    public function __construct(private NotifyChange $notify) {}

    #[OA\Post(
        path: '/api/v1/flowt/transactions/{transaction}/duplicates/{other}/dismiss', operationId: 'flowtTransactionDismissDuplicate',
        summary: 'Marcar dos movimientos propios como «no es duplicado»',
        description: 'Simétrico e idempotente: los dos movimientos pasan a listar al otro en dismissed_duplicate_ids. Admite movimientos anulados.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [
            new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'other', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Descartado'),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Algún movimiento no existe o es ajeno'),
            new OA\Response(response: 422, description: 'Es el mismo movimiento', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function duplicate(Request $request, string $transaction, string $other): JsonResponse|Response
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        [$transaction, $other] = [strtolower($transaction), strtolower($other)];
        if ($transaction === $other) {
            return $this->invalid('other', 'Un movimiento no puede ser duplicado de sí mismo.');
        }
        if (Transaction::query()->where('user_id', $userId)->whereKey([$transaction, $other])->count() !== 2) {
            return response()->json(['message' => 'Movimiento no encontrado.'], 404);
        }
        DB::transaction(function () use ($userId, $transaction, $other): void {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            foreach ([[$transaction, $other], [$other, $transaction]] as [$from, $to]) {
                TransactionDismissal::query()->firstOrCreate(
                    ['kind' => TransactionDismissal::KIND_DUPLICATE, 'transaction_id' => $from, 'other_transaction_id' => $to],
                    ['user_id' => $userId],
                );
            }
        });
        $this->notify->execute($userId, 'flowt', 'transactions', 'updated', [$transaction, $other]);

        return response()->noContent();
    }

    #[OA\Post(
        path: '/api/v1/flowt/transactions/{transaction}/compensation-proposals/{expense}/dismiss', operationId: 'flowtTransactionDismissCompensation',
        summary: 'Descartar la propuesta de compensar un gasto con un ingreso',
        description: 'Idempotente. El ingreso lista el gasto en dismissed_compensation_ids; guarda como mucho las 200 más recientes.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [
            new OA\Parameter(name: 'transaction', in: 'path', required: true, description: 'Ingreso', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'expense', in: 'path', required: true, description: 'Gasto propuesto', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Descartada'),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Algún movimiento no existe o es ajeno'),
            new OA\Response(response: 422, description: 'El primero no es un ingreso o el segundo no es un gasto', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function compensation(Request $request, string $transaction, string $expense): JsonResponse|Response
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $models = Transaction::query()->where('user_id', $userId)->whereKey([$transaction, $expense])->get()->keyBy('id');
        $income = $models->get(strtolower($transaction));
        $spent = $models->get(strtolower($expense));
        if ($income === null || $spent === null) {
            return response()->json(['message' => 'Movimiento no encontrado.'], 404);
        }
        if ($income->kind !== Transaction::KIND_INCOME) {
            return $this->invalid('transaction', 'La propuesta se descarta desde un ingreso.');
        }
        if ($spent->kind !== Transaction::KIND_EXPENSE) {
            return $this->invalid('expense', 'Solo se descarta la compensación con un gasto.');
        }
        DB::transaction(function () use ($userId, $income, $spent): void {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            Transaction::query()->whereKey($income->id)->lockForUpdate()->first();
            TransactionDismissal::query()->firstOrCreate(
                ['kind' => TransactionDismissal::KIND_COMPENSATION, 'transaction_id' => $income->id, 'other_transaction_id' => $spent->id],
                ['user_id' => $userId],
            );
            $keep = TransactionDismissal::query()->where('kind', TransactionDismissal::KIND_COMPENSATION)->where('transaction_id', $income->id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(TransactionDismissal::MAX_COMPENSATIONS)->pluck('id');
            TransactionDismissal::query()->where('kind', TransactionDismissal::KIND_COMPENSATION)->where('transaction_id', $income->id)
                ->whereNotIn('id', $keep)->delete();
        });
        $this->notify->execute($userId, 'flowt', 'transactions', 'updated', [$income->id]);

        return response()->noContent();
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
