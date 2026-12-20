<?php

namespace Flowt\Transactions\Http\Controllers;

use Carbon\CarbonImmutable;
use Flowt\Transactions\Actions\CorrectTransaction;
use Flowt\Transactions\Actions\RecordTransaction;
use Flowt\Transactions\Actions\UpdateTransaction;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Exceptions\ConflictingWalletDebt;
use Flowt\Transactions\Exceptions\InactiveWalletDebt;
use Flowt\Transactions\Exceptions\NegativeWalletDebt;
use Flowt\Transactions\Exceptions\TransactionRejected;
use Flowt\Transactions\Http\TransactionInput;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionCompensations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;

#[OA\Tag(name: 'Flowt · Movimientos', description: 'Libro privado de movimientos y asientos inmutables')]
class TransactionController
{
    #[OA\Get(
        path: '/api/v1/flowt/transactions', operationId: 'flowtTransactionIndex',
        summary: 'Listar los movimientos propios, ordenados por fecha e identificador descendentes',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [
            new OA\Parameter(name: 'kind', in: 'query', schema: new OA\Schema(type: 'string', enum: ['income', 'expense', 'transfer', 'adjustment'])),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['posted', 'voided', 'all'], default: 'posted')),
            new OA\Parameter(name: 'wallet_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'subscription_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'financial_account_id', in: 'query', description: 'UUID o none (sin banco)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'category_id', in: 'query', description: 'UUID o none (sin categoría)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'compensable_with', in: 'query', description: 'Ingreso o gasto propio contabilizado: solo tipo contrario, misma divisa y disponible mayor que cero. Se combina con los demás filtros.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'from', in: 'query', description: 'Inicio del día local, inclusive, según la zona horaria de la cuenta', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', description: 'Final del día local, inclusive, según la zona horaria de la cuenta', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'search', in: 'query', description: 'Subcadena sin distinguir mayúsculas; % y _ son literales', schema: new OA\Schema(type: 'string', maxLength: 100)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 500, default: 25)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Movimientos propios paginados', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Filtros inválidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function index(Request $request, TransactionCompensations $compensations): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['sometimes', 'string', 'in:income,expense,transfer,adjustment'],
            'status' => ['sometimes', 'string', 'in:posted,voided,all'],
            'wallet_id' => ['sometimes', 'uuid'],
            'subscription_id' => ['sometimes', 'uuid'],
            'compensable_with' => ['sometimes', 'uuid'],
            'category_id' => ['sometimes', 'string', 'regex:/^(?:none|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/D'],
            'financial_account_id' => ['sometimes', 'string', 'regex:/^(?:none|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/D'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', ...($request->has('from') ? ['after_or_equal:from'] : [])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $query = Transaction::query()->where('user_id', $userId)->with(TransactionResource::RELATIONS);
        if (isset($data['financial_account_id'])) {
            $data['financial_account_id'] === 'none' ? $query->whereNull('financial_account_id') : $query->where('financial_account_id', strtolower($data['financial_account_id']));
        }
        if (isset($data['subscription_id'])) {
            $query->where('subscription_id', strtolower($data['subscription_id']));
        }
        if (isset($data['compensable_with'])) {
            $base = Transaction::query()->where('user_id', $userId)->whereKey($data['compensable_with'])
                ->where('status', Transaction::STATUS_POSTED)->whereIn('kind', [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE])->first();
            if ($base === null) {
                $message = 'El movimiento no existe o no es un ingreso o gasto propio contabilizado.';

                return response()->json(['message' => $message, 'errors' => ['compensable_with' => [$message]]], 422);
            }
            $compensations->constrainCompensable($query, $base);
        }
        if (($data['status'] ?? 'posted') !== 'all') {
            $query->where('status', $data['status'] ?? 'posted');
        }
        if (isset($data['kind'])) {
            $query->where('kind', $data['kind']);
        }
        if (isset($data['wallet_id'])) {
            $query->whereHas('entries', fn (Builder $entries) => $entries->where('user_id', $userId)->where('wallet_id', $data['wallet_id']));
        }
        if (isset($data['category_id'])) {
            $data['category_id'] === 'none' ? $query->whereNull('category_id') : $query->where('category_id', $data['category_id']);
        }
        if (isset($data['from']) || isset($data['to'])) {
            $timezone = UserPreference::forUser($userId)->timezone;
            if (isset($data['from'])) {
                $query->where('occurred_at', '>=', CarbonImmutable::parse($data['from'], $timezone)->startOfDay()->utc()->toISOString());
            }
            if (isset($data['to'])) {
                $query->where('occurred_at', '<=', CarbonImmutable::parse($data['to'], $timezone)->endOfDay()->utc()->toISOString());
            }
        }
        if (isset($data['search'])) {
            $query->where('concept', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $data['search']).'%');
        }
        $paginator = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate(Pagination::perPage($request));
        $compensationData = $compensations->forTransactions($userId, $paginator->getCollection());

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (Transaction $transaction): array => TransactionResource::make($transaction, $compensationData))->all(),
            'meta' => Pagination::meta($paginator),
        ]);
    }

    #[OA\Post(
        path: '/api/v1/flowt/transactions', operationId: 'flowtTransactionStore', summary: 'Contabilizar un ingreso, gasto o transferencia con sus asientos',
        description: 'Sin cartera, los ingresos se reparten en orden: fijas, extras de nómina del mes local, porcentajes y resto. Cada parte devuelve primero la deuda a su prestamista activa. Con wallet_id o entries explícitos no se aplican extras ni devoluciones automáticas.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtPostTransactionRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Movimiento contabilizado atómicamente', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Datos inválidos o rechazo de negocio en el campo indicado', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function store(Request $request, RecordTransaction $record): JsonResponse
    {
        /** @var array{kind: string, concept: string, amount_minor: int, occurred_at?: string, category_id?: string|null, subscription_id?: string|null, financial_account_id?: string|null, notes?: string|null, entries?: list<array{wallet_id: string, amount_minor: int}>, wallet_id?: string, from_wallet_id?: string, to_wallet_id?: string} $data */
        $data = $request->validate(TransactionInput::storeRules($request));
        $entries = TransactionInput::signedEntries($data);
        $data['concept'] = trim($data['concept']);
        $userId = (string) $request->user()->getAuthIdentifier();
        try {
            $transaction = $record->execute($userId, $data, $entries);
        } catch (TransactionRejected $exception) {
            return $this->rejected($exception);
        }

        return response()->json(['data' => TransactionResource::make($transaction)], 201);
    }

    #[OA\Get(
        path: '/api/v1/flowt/transactions/{transaction}', operationId: 'flowtTransactionShow', summary: 'Consultar un movimiento propio y sus asientos',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Movimiento', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function show(Request $request, string $transaction): JsonResponse
    {
        $model = Transaction::query()->where('user_id', $request->user()->getAuthIdentifier())
            ->whereKey($transaction)->with(TransactionResource::RELATIONS)->first();

        return $model === null ? $this->notFound() : response()->json(['data' => TransactionResource::make($model)]);
    }

    #[OA\Patch(
        path: '/api/v1/flowt/transactions/{transaction}', operationId: 'flowtTransactionUpdate',
        summary: 'Editar concepto, categoría, suscripción, banco, notas y fecha de un movimiento contabilizado',
        description: 'Enviar amount_minor, kind, entries, wallet_id, from_wallet_id o to_wallet_id produce 409 si el movimiento está vinculado a una multa automática y 422 en los demás casos, incluso si el valor no cambia. Enviar currency, source, status o campos internos produce 422. Los asientos y el saldo no cambian.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtUpdateTransactionRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Movimiento editado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'),
            new OA\Response(response: 409, description: 'El movimiento está anulado, no está contabilizado o se intenta modificar la contabilidad de una multa automática'),
            new OA\Response(response: 422, description: 'Campo inválido, financiero o categoría no aplicable', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function update(Request $request, string $transaction, UpdateTransaction $update): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        if (! Transaction::query()->where('user_id', $userId)->whereKey($transaction)->exists()) {
            return $this->notFound();
        }
        try {
            $update->ensureFinancialChangesAllowed($userId, $transaction, $request->all());
        } catch (TransactionRejected $exception) {
            return $this->rejected($exception);
        }
        /** @var array{concept?: string, category_id?: string|null, subscription_id?: string|null, financial_account_id?: string|null, notes?: string|null, occurred_at?: string, tax_kind?: string|null, is_internal?: bool} $data */
        $data = $request->validate(TransactionInput::updateRules($request));
        if (isset($data['concept'])) {
            $data['concept'] = trim($data['concept']);
        }
        try {
            $model = $update->execute($userId, $transaction, $data);
        } catch (TransactionRejected $exception) {
            return $this->rejected($exception);
        }

        return $model === null ? $this->notFound() : response()->json(['data' => TransactionResource::make($model)]);
    }

    #[OA\Post(
        path: '/api/v1/flowt/transactions/{transaction}/void', operationId: 'flowtTransactionVoid',
        summary: 'Anular un movimiento propio de forma idempotente', description: 'Una segunda anulación conserva voided_at y no vuelve a auditar. Los asientos se conservan y dejan de contribuir al saldo.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Movimiento anulado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 409, description: 'La anulación dejaría deuda negativa o deuda pendiente con una cartera inactiva o con una segunda prestamista.'),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function void(Request $request, string $transaction, VoidTransaction $void): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        try {
            $model = $void->execute($actor, $transaction);
        } catch (NegativeWalletDebt|ConflictingWalletDebt|InactiveWalletDebt $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return $model === null ? $this->notFound() : response()->json(['data' => TransactionResource::make($model)]);
    }

    #[OA\Post(
        path: '/api/v1/flowt/transactions/{transaction}/correct', operationId: 'flowtTransactionCorrect',
        summary: 'Anular y sustituir un movimiento en una sola operación atómica',
        description: 'Requiere un original contabilizado sin compensaciones vigentes y sin vínculo con una multa automática. Deshace sus devoluciones de deuda y extras. El nuevo aplica el reparto automático cuando no se indican carteras. Si falla, el original permanece intacto.',
        tags: ['Flowt · Movimientos'], security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtPostTransactionRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Nuevo movimiento y meta.voided_transaction_id', content: new OA\JsonContent(ref: '#/components/schemas/FlowtCorrectTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'),
            new OA\Response(response: 409, description: 'Original anulado, no contabilizado, vinculado a una multa automática, con compensaciones o deuda incompatible'),
            new OA\Response(response: 422, description: 'Datos del nuevo movimiento inválidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function correct(Request $request, string $transaction, CorrectTransaction $correct): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        if (! Transaction::query()->where('user_id', $actor->id)->whereKey($transaction)->exists()) {
            return $this->notFound();
        }
        $data = $request->validate(TransactionInput::storeRules($request));
        $data['concept'] = trim($data['concept']);
        try {
            $model = $correct->execute($actor, $transaction, $data, TransactionInput::signedEntries($data));
        } catch (NegativeWalletDebt|ConflictingWalletDebt|InactiveWalletDebt $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (TransactionRejected $exception) {
            return $this->rejected($exception);
        }

        return $model === null ? $this->notFound() : response()->json([
            'data' => TransactionResource::make($model), 'meta' => ['voided_transaction_id' => strtolower($transaction)],
        ], 201);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Movimiento no encontrado.'], 404);
    }

    private function rejected(TransactionRejected $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]],
        ], $exception->status);
    }
}
