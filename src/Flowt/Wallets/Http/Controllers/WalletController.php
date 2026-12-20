<?php

namespace Flowt\Wallets\Http\Controllers;

use Closure;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Wallets\Actions\CloseWallet;
use Flowt\Wallets\Actions\CreateWallet;
use Flowt\Wallets\Actions\DeleteWallet;
use Flowt\Wallets\Actions\ReorderWallets;
use Flowt\Wallets\Actions\UpdateWallet;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Http\WalletResource;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

#[OA\Tag(name: 'Flowt · Carteras', description: 'Carteras y saldos de la cuenta')]
class WalletController
{
    public function __construct(private WalletBalances $balances, private WalletDebts $debts) {}

    #[OA\Get(path: '/api/v1/flowt/wallets', operationId: 'flowtWalletsIndex', summary: 'Listar carteras y totales por divisa', tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'include_inactive', in: 'query', schema: new OA\Schema(type: 'boolean', default: false))], responses: [new OA\Response(response: 200, description: 'Carteras de la cuenta', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletList')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 422, description: 'Filtro inválido')])]
    public function index(Request $request): JsonResponse
    {
        $request->validate(['include_inactive' => ['sometimes', Rule::in(['true', 'false', '1', '0', true, false])]], ['include_inactive.in' => 'El filtro debe ser verdadero o falso.']);
        /** @var User $user */
        $user = $request->user();
        $wallets = Wallet::query()->where('user_id', $user->id)
            ->when(! $request->boolean('include_inactive'), fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')->orderBy('created_at')->orderBy('id')->get();
        $balances = $this->balances->forUser($user->id);
        $debts = $this->debts->forUser($user->id);
        $totals = [];
        $data = [];
        foreach ($wallets as $wallet) {
            $balance = $balances[$wallet->id] ?? 0;
            $data[] = WalletResource::make($wallet, $balance, $debts[$wallet->id] ?? null);
            $totals[$wallet->currency] = WalletBalances::sum([$totals[$wallet->currency] ?? 0, $balance]);
        }
        ksort($totals);
        $currencyTotals = [];
        foreach ($totals as $currency => $balance) {
            $currencyTotals[] = ['currency' => $currency, 'balance_minor' => $balance];
        }

        return response()->json(['data' => $data, 'meta' => ['totals' => $currencyTotals]]);
    }

    #[OA\Post(path: '/api/v1/flowt/wallets', operationId: 'flowtWalletsStore', summary: 'Crear una cartera al final del orden', tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletCreate')), responses: [new OA\Response(response: 201, description: 'Cartera creada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletResponse')), new OA\Response(response: 422, description: 'Datos inválidos, límite o tipo activo duplicado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function store(Request $request, CreateWallet $create): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validate($request, false);

        return $this->respond(fn (): JsonResponse => response()->json(['data' => $this->payload($create->execute($user, $data), 0)], 201));
    }

    #[OA\Get(path: '/api/v1/flowt/wallets/{wallet}', operationId: 'flowtWalletsShow', summary: 'Consultar una cartera con su saldo', tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Cartera', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletResponse')), new OA\Response(response: 404, description: 'Cartera no encontrada'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function show(Request $request, string $wallet): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $model = Wallet::query()->where('user_id', $user->id)->whereKey($wallet)->first();
        if ($model === null) {
            return response()->json(['message' => 'Cartera no encontrada.'], 404);
        }

        return response()->json(['data' => $this->payload($model, $this->balances->forWallet($user->id, $model->id))]);
    }

    #[OA\Patch(path: '/api/v1/flowt/wallets/{wallet}', operationId: 'flowtWalletsUpdate', summary: 'Editar, archivar o reactivar una cartera', description: 'La divisa es inmutable. Archivar con saldo está permitido, pero requiere saldar antes toda deuda como deudora o prestamista.', tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletUpdate')), responses: [new OA\Response(response: 200, description: 'Cartera actualizada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletResponse')), new OA\Response(response: 404, description: 'Cartera no encontrada'), new OA\Response(response: 422, description: 'Datos inválidos, tipo activo duplicado o deuda pendiente'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function update(Request $request, string $wallet, UpdateWallet $update): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! Wallet::query()->where('user_id', $user->id)->whereKey($wallet)->exists()) {
            return response()->json(['message' => 'Cartera no encontrada.'], 404);
        }
        $data = $this->validate($request, true);

        return $this->respond(function () use ($user, $wallet, $data, $update): JsonResponse {
            $model = $update->execute($user, $wallet, $data);

            return response()->json(['data' => $this->payload($model, $this->balances->forWallet($user->id, $model->id))]);
        });
    }

    #[OA\Put(path: '/api/v1/flowt/wallets/order', operationId: 'flowtWalletsOrder', summary: 'Reordenar todas las carteras activas', tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['wallet_ids'], properties: [new OA\Property(property: 'wallet_ids', type: 'array', uniqueItems: true, items: new OA\Items(type: 'string', format: 'uuid'))])), responses: [new OA\Response(response: 200, description: 'Carteras ordenadas', content: new OA\JsonContent(ref: '#/components/schemas/FlowtWalletList')), new OA\Response(response: 422, description: 'Lista incompleta, repetida o cartera no disponible'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function order(Request $request, ReorderWallets $reorder): JsonResponse
    {
        $data = $request->validate(['wallet_ids' => ['present', 'array', 'list'], 'wallet_ids.*' => ['required', 'uuid', 'distinct']], ['wallet_ids.*' => 'Incluye todas las carteras activas de tu cuenta, sin repetir.']);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $user, $data, $reorder): JsonResponse {
            $reorder->execute($user, $data['wallet_ids']);
            // La respuesta del orden siempre contiene únicamente las carteras activas.
            $request->merge(['include_inactive' => false]);

            return $this->index($request);
        });
    }

    #[OA\Delete(path: '/api/v1/flowt/wallets/{wallet}', operationId: 'flowtWalletsDelete', summary: 'Eliminar una cartera sin historia', tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 204, description: 'Cartera eliminada'), new OA\Response(response: 404, description: 'Cartera no encontrada'), new OA\Response(response: 409, description: 'La cartera tiene movimientos; se puede archivar'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function destroy(Request $request, string $wallet, DeleteWallet $delete): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $wallet, $delete): JsonResponse {
            $delete->execute($user, $wallet);

            return response()->json(null, 204);
        });
    }

    #[OA\Post(
        path: '/api/v1/flowt/wallets/{wallet}/close', operationId: 'flowtWalletsClose',
        summary: 'Eliminar una cartera repartiendo su saldo o pasando su deuda, en una sola operación',
        description: 'El saldo debe ser como mínimo cero. auto reparte el saldo entre las demás activas de la misma divisa (fijas, porcentajes y resto, sin topes ni devoluciones). manual lo reparte según allocations, que deben sumar el saldo exacto. debt (obligatorio si la cartera debe dinero) manda el saldo a debt_assignee_wallet_id y le pasa la deuda, con la cuota si no tenía deuda. Si la asignataria es la prestamista, el saldo debe cubrir la deuda completa. Después la cartera se archiva si tiene movimientos o se elimina si no. Todo o nada.',
        tags: ['Flowt · Carteras'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'wallet', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['mode'], properties: [
            new OA\Property(property: 'mode', type: 'string', enum: ['auto', 'manual', 'debt']),
            new OA\Property(property: 'allocations', type: 'array', description: 'Solo manual', items: new OA\Items(type: 'object', required: ['wallet_id', 'amount_minor'], properties: [
                new OA\Property(property: 'wallet_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'amount_minor', type: 'integer', format: 'int64', minimum: 0),
            ])),
            new OA\Property(property: 'debt_assignee_wallet_id', type: 'string', format: 'uuid', description: 'Solo debt'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Cartera archivada o eliminada', content: new OA\JsonContent(required: ['data'], properties: [
                new OA\Property(property: 'data', type: 'object', required: ['wallet', 'archived', 'transaction'], properties: [
                    new OA\Property(property: 'wallet', ref: '#/components/schemas/FlowtWallet'),
                    new OA\Property(property: 'archived', type: 'boolean', description: 'true si se archivó; false si se eliminó por no tener movimientos'),
                    new OA\Property(property: 'transaction', nullable: true, description: 'Traspaso del saldo, si lo hubo', allOf: [new OA\Schema(ref: '#/components/schemas/FlowtTransaction')]),
                ]),
            ])),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Cartera no encontrada'),
            new OA\Response(response: 409, description: 'Otras carteras deben dinero a esta'),
            new OA\Response(response: 422, description: 'Modo, reparto o cartera de la deuda inválidos, descubierto o saldo insuficiente para pagar a la prestamista', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ]
    )]
    public function close(Request $request, string $wallet, CloseWallet $close): JsonResponse
    {
        $integer = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('El campo debe ser un entero en unidades mínimas.');
            }
        };
        /** @var array{mode: string, allocations?: list<array{wallet_id: string, amount_minor: int}>, debt_assignee_wallet_id?: string} $data */
        $data = $request->validate([
            'mode' => ['required', 'string', Rule::in(CloseWallet::MODES)],
            'allocations' => [$request->input('mode') === 'manual' ? 'present' : 'missing', 'array', 'list', 'max:'.config('flowt.max_wallets')],
            'allocations.*' => ['required', 'array:wallet_id,amount_minor'],
            'allocations.*.wallet_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'allocations.*.amount_minor' => ['required', $integer, 'integer', 'min:0', 'max:'.config('flowt.max_amount_minor')],
            'debt_assignee_wallet_id' => [$request->input('mode') === 'debt' ? 'required' : 'missing', 'uuid'],
        ]);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $wallet, $data, $close): JsonResponse {
            $result = $close->execute($user, $wallet, $data['mode'], $data['allocations'] ?? [], $data['debt_assignee_wallet_id'] ?? null);

            return response()->json(['data' => [
                'wallet' => $this->payload($result['wallet'], $this->balances->forWallet($user->id, $result['wallet']->id)),
                'archived' => $result['archived'],
                'transaction' => $result['transaction'] === null ? null : TransactionResource::make($result['transaction']),
            ]]);
        });
    }

    /** @return array<string, mixed> */
    private function validate(Request $request, bool $updating): array
    {
        $integer = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value)) {
                $fail('El campo debe ser un entero en unidades mínimas.');
            }
        };
        $rules = [
            'name' => [$updating ? 'sometimes' : 'required', 'required', 'string', 'min:1', 'max:100'],
            'currency' => ['sometimes', 'required', Rule::in(config('flowt.currencies'))],
            'wallet_type' => ['sometimes', 'required', Rule::in(Wallet::TYPES)],
            'allocation_type' => ['sometimes', 'required', Rule::in(Wallet::ALLOCATION_TYPES)],
            'fixed_allocation_minor' => ['sometimes', 'nullable', $integer, 'integer', 'min:0', 'max:'.config('flowt.max_amount_minor')],
            'allocation_basis_points' => ['sometimes', 'nullable', $integer, 'integer', 'between:0,10000'],
            'goal_amount_minor' => ['sometimes', 'nullable', $integer, 'integer', 'min:0', 'max:'.config('flowt.max_amount_minor')],
            'cap_at_goal' => ['sometimes', 'required', 'boolean'],
            'top_up_source_wallet_id' => ['sometimes', 'nullable', 'uuid'],
            'top_up_target_minor' => ['sometimes', 'nullable', $integer, 'integer', 'min:0', 'max:'.config('flowt.max_amount_minor')],
            'extra_allocation_minor' => ['sometimes', 'nullable', $integer, 'integer', 'min:0', 'max:'.config('flowt.max_amount_minor')],
            'extra_allocation_months' => ['sometimes', 'nullable', 'array', 'list', 'max:12'],
            'extra_allocation_months.*' => ['required', $integer, 'integer', 'between:1,12', 'distinct'],
        ];
        if ($updating) {
            $rules['is_active'] = ['sometimes', 'required', 'boolean'];
        }

        return $request->validate($rules, [
            'required' => 'El campo es obligatorio.', 'string' => 'El campo debe ser texto.',
            'min' => 'El campo no alcanza el mínimo permitido.', 'max' => 'El campo supera el máximo permitido.',
            'in' => 'El valor no está admitido.', 'integer' => 'El campo debe ser un entero.',
            'allocation_basis_points.between' => 'Los puntos básicos deben estar entre 0 y 10000.',
            'extra_allocation_months.*.between' => 'Los meses deben estar entre 1 y 12.',
            'extra_allocation_months.*.distinct' => 'Los meses no pueden repetirse.',
            'boolean' => 'El campo debe ser verdadero o falso.',
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(Wallet $wallet, int $balance): array
    {
        return WalletResource::make($wallet, $balance, $this->debts->forUser($wallet->user_id)[$wallet->id] ?? null);
    }

    /** @param Closure(): JsonResponse $operation */
    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation();
        } catch (WalletException $exception) {
            return response()->json(['message' => $exception->getMessage(), ...($exception->errors === [] ? [] : ['errors' => $exception->errors])], $exception->status);
        }
    }
}
