<?php

namespace Flowt\Wallets\Http\Controllers;

use Closure;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Actions\LendBetweenWallets;
use Flowt\Wallets\Actions\SettleWalletDebt;
use Flowt\Wallets\Actions\TopUpWallet;
use Flowt\Wallets\Actions\WithdrawCash;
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

    #[OA\Post(
        path: '/api/v1/flowt/wallets/{wallet}/loan', operationId: 'flowtWalletLoan',
        summary: 'Prestar a esta cartera desde otra y devolverlo en cuotas con la nómina',
        description: 'Traspasa el importe desde la prestamista, abre la deuda y fija la cuota: el importe entre los meses, redondeado al alza. Cada nómina automática devuelve como mucho la cuota; otros ingresos no devuelven nada.',
        tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, description: 'Cartera que recibe el préstamo', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['lender_wallet_id', 'amount_minor', 'months'], properties: [
            new OA\Property(property: 'lender_wallet_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 1, maximum: 1000000000000),
            new OA\Property(property: 'months', type: 'integer', minimum: 1, maximum: 36),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Préstamo contabilizado y cuota fijada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletDebtResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Cartera no encontrada o ajena'),
            new OA\Response(response: 422, description: 'Datos inválidos, carteras no utilizables, préstamo pendiente o saldo insuficiente', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function loan(Request $request, string $wallet, LendBetweenWallets $lend): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $integer = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('El campo debe ser un número entero.');
            }
        };
        $data = $request->validate([
            'lender_wallet_id' => ['required', 'uuid'],
            'amount_minor' => ['required', $integer, 'integer', 'min:1', 'max:'.config('flowt.max_amount_minor')],
            'months' => ['required', $integer, 'integer', 'between:1,'.LendBetweenWallets::MAX_MONTHS],
        ]);

        return $this->respond($user, fn (): array => $lend->execute($user, $wallet, $data['lender_wallet_id'], $data['amount_minor'], $data['months']));
    }

    #[OA\Post(
        path: '/api/v1/flowt/wallets/{wallet}/cash-withdrawal', operationId: 'flowtWalletCashWithdrawal',
        summary: 'Retirada de efectivo en cajero desde esta cartera',
        description: 'Traspasa el importe a la cartera de Efectivo de la misma divisa (se crea si no existe). No cuenta como gasto ni como ingreso. Responde con la cartera de Efectivo y el traspaso.',
        tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, description: 'Cartera de origen', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['amount_minor', 'concept'], properties: [
            new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 1, maximum: 1000000000000),
            new OA\Property(property: 'concept', type: 'string', maxLength: 150),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date-time'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Retirada contabilizada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletDebtResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Cartera no encontrada o ajena'),
            new OA\Response(response: 422, description: 'Cartera no utilizable, importe inválido o saldo insuficiente', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ]
    )]
    public function cashWithdrawal(Request $request, string $wallet, WithdrawCash $withdraw): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:'.config('flowt.max_amount_minor')],
            'concept' => ['required', 'string', 'min:1', 'max:150'],
            'occurred_at' => ['sometimes', 'date'],
        ]);

        return $this->respond($user, fn (): array => $withdraw->execute($user, $wallet, (int) $data['amount_minor'], $data['concept'], $data['occurred_at'] ?? null));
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
