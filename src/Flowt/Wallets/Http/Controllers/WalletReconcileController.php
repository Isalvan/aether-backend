<?php

namespace Flowt\Wallets\Http\Controllers;

use Closure;
use Flowt\Transactions\Exceptions\TransactionRejected;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Wallets\Actions\ReconcileWallet;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

class WalletReconcileController
{
    #[OA\Post(
        path: '/api/v1/flowt/wallets/{wallet}/reconcile', operationId: 'flowtWalletReconcile',
        summary: 'Cuadrar una cartera con el banco mediante un ajuste de un solo asiento',
        tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['delta_minor'], properties: [
            new OA\Property(property: 'delta_minor', type: 'integer', format: 'int64', description: 'Número JSON entero distinto de cero; valor absoluto hasta flowt.max_amount_minor'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Ajuste contabilizado, anulable como cualquier movimiento', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Cartera no encontrada o ajena'),
            new OA\Response(response: 422, description: 'Ajuste inválido o cartera inactiva o de efectivo', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function store(Request $request, string $wallet, ReconcileWallet $reconcile): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! Wallet::query()->where('user_id', $actor->id)->whereKey($wallet)->exists()) {
            return response()->json(['message' => 'Cartera no encontrada.'], 404);
        }
        $data = $request->validate(['delta_minor' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
            $maximum = (int) config('flowt.max_amount_minor');
            if (! is_int($value) || $value === 0 || $value < -$maximum || $value > $maximum) {
                $fail('El ajuste debe ser un número JSON entero distinto de cero y de valor absoluto no mayor que '.$maximum.'.');
            }
        }]]);
        try {
            $transaction = $reconcile->execute($actor, $wallet, $data['delta_minor']);
        } catch (WalletException $exception) {
            return response()->json(['message' => $exception->getMessage(), ...($exception->errors === [] ? [] : ['errors' => $exception->errors])], $exception->status);
        } catch (TransactionRejected $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]]], $exception->status);
        }

        return response()->json(['data' => TransactionResource::make($transaction)], 201);
    }
}
