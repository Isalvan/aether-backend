<?php

namespace Flowt\Wallets\Http\Controllers;

use Closure;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Actions\SettleWalletDebt;
use Flowt\Wallets\Actions\TopUpWallet;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Http\WalletResource;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

class WalletDebtController
{
    public function __construct(private WalletBalances $balances, private WalletDebts $debts) {}

    #[OA\Post(
        path: '/api/v1/flowt/wallets/{wallet}/top-up', operationId: 'flowtWalletTopUp',
        summary: 'Subsanar hasta el mínimo mediante un préstamo entre carteras',
        tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 201, description: 'Cartera subsanada y transferencia contabilizada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletDebtResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Cartera no encontrada o ajena'),
            new OA\Response(response: 422, description: 'Sin mínimo, saldo suficiente, sin prestamista utilizable o deuda con otra prestamista', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function topUp(Request $request, string $wallet, TopUpWallet $topUp): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond($user, fn (): array => $topUp->execute($user, $wallet));
    }

    #[OA\Post(
        path: '/api/v1/flowt/wallets/{wallet}/debt/settle', operationId: 'flowtWalletDebtSettle',
        summary: 'Saldar toda la deuda con una transferencia a la prestamista',
        tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 201, description: 'Deuda saldada y transferencia contabilizada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletDebtResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Cartera no encontrada o ajena'),
            new OA\Response(response: 422, description: 'Sin deuda o carteras no utilizables', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function settle(Request $request, string $wallet, SettleWalletDebt $settle): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond($user, fn (): array => $settle->execute($user, $wallet));
    }

    /** @param Closure(): array{wallet: Wallet, transaction: Transaction} $operation */
    private function respond(User $user, Closure $operation): JsonResponse
    {
        try {
            $result = $operation();
        } catch (WalletException $exception) {
            return response()->json(['message' => $exception->getMessage(), ...($exception->errors === [] ? [] : ['errors' => $exception->errors])], $exception->status);
        }
        $wallet = $result['wallet'];

        return response()->json(['data' => [
            'wallet' => WalletResource::make($wallet, $this->balances->forWallet($user->id, $wallet->id), $this->debts->forUser($user->id)[$wallet->id] ?? null),
            'transaction' => TransactionResource::make($result['transaction']),
        ]], 201);
    }
}
