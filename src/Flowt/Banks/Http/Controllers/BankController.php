<?php

namespace Flowt\Banks\Http\Controllers;

use Closure;
use Flowt\Banks\Actions\AnchorBank;
use Flowt\Banks\Actions\CreateBank;
use Flowt\Banks\Actions\DeleteBank;
use Flowt\Banks\Actions\UpdateBank;
use Flowt\Banks\BankBalances;
use Flowt\Banks\Exceptions\BankException;
use Flowt\Banks\Http\BankInput;
use Flowt\Banks\Http\BankResource;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

#[OA\Tag(name: 'Flowt · Bancos', description: 'Bancos privados, saldo de referencia y estimación derivada de movimientos')]
class BankController
{
    public function __construct(private BankBalances $balances, private WalletBalances $walletBalances) {}

    #[OA\Get(
        path: '/api/v1/flowt/banks', operationId: 'flowtBanksIndex', summary: 'Listar bancos activos y comparar con las carteras',
        tags: ['Flowt · Bancos'], security: [['sessionCookie' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Bancos por nombre e identificador, estimaciones y totales', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankList')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        // Varias consultas: el bloqueo compartido de los bancos impide que un ancla cambie entre la lectura del
        // banco y la suma de sus movimientos, así que cada estimado corresponde a un ancla concreta.
        [$banks, $balances, $walletTotal, $base] = DB::transaction(function () use ($userId): array {
            $banks = FinancialAccount::query()->where('user_id', $userId)->where('is_active', true)->orderBy('name')->orderBy('id')
                ->sharedLock()->get();
            $balances = $this->balances->forBanks($userId, $banks);
            $base = FlowtSettings::forUser($userId)->base_currency;
            $wallets = Wallet::query()->where('user_id', $userId)->where('is_active', true)->where('wallet_type', '!=', 'cash')
                ->where('currency', $base)->get();
            $walletBalances = $this->walletBalances->forUser($userId);

            return [$banks, $balances, WalletBalances::sum($wallets->map(fn (Wallet $wallet): int => $walletBalances[$wallet->id] ?? 0)), $base];
        });
        // Los totales comparan solo bancos y carteras de la divisa base.
        $baseBanks = $banks->where('currency', $base);
        $total = WalletBalances::sum($baseBanks->map(fn (FinancialAccount $bank): int => $balances[$bank->id]['estimated_balance_minor'] ?? 0));
        $missing = $baseBanks->whereNull('anchor_balance_minor')->count();

        return response()->json([
            'data' => $banks->map(fn (FinancialAccount $bank): array => BankResource::make($bank, $balances[$bank->id]))->all(),
            'meta' => [
                'total_estimated_minor' => $total, 'missing_anchor_count' => $missing, 'wallets_total_minor' => $walletTotal,
                'difference_minor' => $missing > 0 ? null : WalletBalances::sum([$total, -$walletTotal]),
            ],
        ]);
    }

    #[OA\Post(
        path: '/api/v1/flowt/banks', operationId: 'flowtBanksStore', summary: 'Crear un banco propio (máximo 50)',
        tags: ['Flowt · Bancos'], security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['name'], properties: [
            new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 40, description: 'Espacios recortados y colapsados; único entre activos sin distinguir acentos ni mayúsculas'),
            new OA\Property(property: 'catalog_key', type: 'string', nullable: true, pattern: '^[a-z0-9_-]{1,80}$'),
            new OA\Property(property: 'currency', type: 'string', description: 'Divisa admitida por flowt.currencies; por defecto la divisa base de los ajustes'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'Banco creado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Datos inválidos, nombre duplicado o límite alcanzado', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function store(Request $request, CreateBank $create): JsonResponse|Response
    {
        /** @var User $actor */
        $actor = $request->user();
        $data = $request->validate([
            'name' => BankInput::nameRules($request), 'catalog_key' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9_-]{1,80}$/D'],
            'currency' => ['sometimes', 'required', 'string', Rule::in(config('flowt.currencies'))],
        ]);

        return $this->respond($actor, fn (): FinancialAccount => $create->execute($actor, $data), 201);
    }

    #[OA\Patch(
        path: '/api/v1/flowt/banks/{bank}', operationId: 'flowtBanksUpdate', summary: 'Renombrar un banco propio',
        tags: ['Flowt · Bancos'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'bank', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['name'], properties: [new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 40)])),
        responses: [
            new OA\Response(response: 200, description: 'Banco renombrado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Banco no encontrado o ajeno'),
            new OA\Response(response: 422, description: 'Nombre inválido o duplicado', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function update(Request $request, string $bank, UpdateBank $update): JsonResponse|Response
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $this->exists($actor, $bank)) {
            return response()->json(['message' => 'Banco no encontrado.'], 404);
        }
        $data = $request->validate(['name' => BankInput::nameRules($request)]);

        return $this->respond($actor, fn (): FinancialAccount => $update->execute($actor, $bank, $data['name']));
    }

    #[OA\Delete(
        path: '/api/v1/flowt/banks/{bank}', operationId: 'flowtBanksDestroy', summary: 'Eliminar lógicamente un banco conservando sus movimientos',
        tags: ['Flowt · Bancos'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'bank', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 204, description: 'Banco eliminado'),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Banco no encontrado o ajeno'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function destroy(Request $request, string $bank, DeleteBank $delete): JsonResponse|Response
    {
        /** @var User $actor */
        $actor = $request->user();

        return $this->respond($actor, function () use ($actor, $bank, $delete): null {
            $delete->execute($actor, $bank);

            return null;
        });
    }

    #[OA\Put(
        path: '/api/v1/flowt/banks/{bank}/anchor', operationId: 'flowtBanksAnchor', summary: 'Anotar saldo de referencia y desfase en el instante actual',
        tags: ['Flowt · Bancos'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'bank', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['balance_minor'], properties: [
            new OA\Property(property: 'balance_minor', type: 'integer', format: 'int64', minimum: -100000000, maximum: 10000000000),
            new OA\Property(property: 'offset_minor', type: 'integer', format: 'int64', nullable: true),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Ancla guardada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Banco no encontrado o ajeno'),
            new OA\Response(response: 422, description: 'Saldo o desfase inválidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function anchor(Request $request, string $bank, AnchorBank $anchor): JsonResponse|Response
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! $this->exists($actor, $bank)) {
            return response()->json(['message' => 'Banco no encontrado.'], 404);
        }
        $data = $request->validate([
            'balance_minor' => ['required', BankInput::integer(-100_000_000, 10_000_000_000)],
            'offset_minor' => ['sometimes', 'nullable', BankInput::integer()],
        ]);

        return $this->respond($actor, fn (): FinancialAccount => $anchor->execute($actor, $bank, $data['balance_minor'], $data['offset_minor'] ?? null));
    }

    private function exists(User $actor, string $id): bool
    {
        return FinancialAccount::query()->where('user_id', $actor->id)->whereKey($id)->exists();
    }

    /** @param Closure(): (FinancialAccount|null) $operation */
    private function respond(User $actor, Closure $operation, int $status = 200): JsonResponse|Response
    {
        try {
            $bank = $operation();
        } catch (BankException $exception) {
            return response()->json(['message' => $exception->getMessage(), ...($exception->errors === [] ? [] : ['errors' => $exception->errors])], $exception->status);
        }
        if ($bank === null) {
            return response()->noContent();
        }

        return response()->json(['data' => BankResource::make($bank, $this->balances->forBanks($actor->id, [$bank])[$bank->id])], $status);
    }
}
