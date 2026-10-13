<?php

namespace Flowt\Transactions\Http\Controllers;

use Carbon\CarbonImmutable;
use Flowt\Transactions\Actions\AllocateAutomatically;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Actions\UpdateTransaction;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Exceptions\TransactionRejected;
use Flowt\Transactions\Http\TransactionInput;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            new OA\Parameter(name: 'category_id', in: 'query', description: 'UUID o none (sin categoría)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', description: 'Inicio del día local, inclusive, según la zona horaria de la cuenta', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', description: 'Final del día local, inclusive, según la zona horaria de la cuenta', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'search', in: 'query', description: 'Subcadena sin distinguir mayúsculas; % y _ son literales', schema: new OA\Schema(type: 'string', maxLength: 100)),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Movimientos propios paginados', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Filtros inválidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['sometimes', 'string', 'in:income,expense,transfer,adjustment'],
            'status' => ['sometimes', 'string', 'in:posted,voided,all'],
            'wallet_id' => ['sometimes', 'uuid'],
            'category_id' => ['sometimes', 'string', 'regex:/^(?:none|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/D'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', ...($request->has('from') ? ['after_or_equal:from'] : [])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => Pagination::perPageRules(),
        ]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $query = Transaction::query()->where('user_id', $userId)->with(['entries.wallet', 'category']);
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

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (Transaction $transaction): array => $this->payload($transaction))->all(),
            'meta' => Pagination::meta($paginator),
        ]);
    }

    #[OA\Post(
        path: '/api/v1/flowt/transactions', operationId: 'flowtTransactionStore', summary: 'Contabilizar un ingreso, gasto o transferencia con sus asientos',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtPostTransactionRequest')),
        responses: [
            new OA\Response(response: 201, description: 'Movimiento contabilizado atómicamente', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 422, description: 'Datos inválidos o rechazo de negocio en el campo indicado', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function store(Request $request, PostTransaction $post, AllocateAutomatically $allocate): JsonResponse
    {
        /** @var array{kind: string, concept: string, amount_minor: int, occurred_at?: string, category_id?: string|null, notes?: string|null, entries?: list<array{wallet_id: string, amount_minor: int}>, wallet_id?: string, from_wallet_id?: string, to_wallet_id?: string} $data */
        $data = $request->validate(TransactionInput::storeRules($request));
        $entries = TransactionInput::signedEntries($data);
        $data['concept'] = trim($data['concept']);
        $userId = (string) $request->user()->getAuthIdentifier();
        try {
            // El reparto automático y la contabilización comparten transacción: los saldos usados para los topes no cambian entre medias.
            $transaction = DB::transaction(function () use ($post, $allocate, $userId, $data, $entries): Transaction {
                $data['entries'] = $entries ?? ($data['kind'] === Transaction::KIND_INCOME
                    ? $allocate->income($userId, $data['amount_minor'])
                    : $allocate->expense($userId, $data['amount_minor']));

                return $post->execute($userId, $data);
            });
        } catch (TransactionRejected $exception) {
            return $this->rejected($exception);
        }

        return response()->json(['data' => $this->payload($transaction)], 201);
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
            ->whereKey($transaction)->with(['entries.wallet', 'category'])->first();

        return $model === null ? $this->notFound() : response()->json(['data' => $this->payload($model)]);
    }

    #[OA\Patch(
        path: '/api/v1/flowt/transactions/{transaction}', operationId: 'flowtTransactionUpdate',
        summary: 'Editar únicamente concepto, categoría, notas y fecha de un movimiento contabilizado',
        description: 'Enviar amount_minor, kind, entries, wallet_id, from_wallet_id, to_wallet_id, currency, source, status o campos internos produce 422 incluso si el valor no cambia. Los asientos y el saldo no cambian.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtUpdateTransactionRequest')),
        responses: [
            new OA\Response(response: 200, description: 'Movimiento editado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'),
            new OA\Response(response: 409, description: 'El movimiento está anulado o no está contabilizado'),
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
        /** @var array{concept?: string, category_id?: string|null, notes?: string|null, occurred_at?: string} $data */
        $data = $request->validate(TransactionInput::updateRules($request));
        if (isset($data['concept'])) {
            $data['concept'] = trim($data['concept']);
        }
        try {
            $model = $update->execute($userId, $transaction, $data);
        } catch (TransactionRejected $exception) {
            return $this->rejected($exception);
        }

        return $model === null ? $this->notFound() : response()->json(['data' => $this->payload($model)]);
    }

    #[OA\Post(
        path: '/api/v1/flowt/transactions/{transaction}/void', operationId: 'flowtTransactionVoid',
        summary: 'Anular un movimiento propio de forma idempotente', description: 'Una segunda anulación conserva voided_at y no vuelve a auditar. Los asientos se conservan y dejan de contribuir al saldo.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Movimientos'],
        parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Movimiento anulado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtTransactionResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 404, description: 'Movimiento no encontrado o ajeno'), new OA\Response(response: 429, description: 'Demasiadas solicitudes'),
        ]
    )]
    public function void(Request $request, string $transaction, VoidTransaction $void): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $model = $void->execute($actor, $transaction);

        return $model === null ? $this->notFound() : response()->json(['data' => $this->payload($model)]);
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

    /** @return array<string, mixed> */
    private function payload(Transaction $transaction): array
    {
        $category = $transaction->category;

        return [
            'id' => $transaction->id, 'kind' => $transaction->kind, 'status' => $transaction->status,
            'concept' => $transaction->concept, 'amount_minor' => $transaction->amount_minor, 'currency' => $transaction->currency,
            'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(),
            'category' => $category === null ? null : ['id' => $category->id, 'label' => $category->label],
            'notes' => $transaction->notes, 'source' => $transaction->source,
            'entries' => $transaction->entries->map(fn (TransactionEntry $entry): array => [
                'wallet_id' => $entry->wallet_id, 'wallet_name' => $entry->wallet?->name, 'amount_minor' => $entry->amount_minor,
            ])->all(),
            'created_at' => $transaction->created_at->copy()->utc()->toISOString(),
            'updated_at' => $transaction->updated_at->copy()->utc()->toISOString(),
            'voided_at' => $transaction->voided_at?->copy()->utc()->toISOString(),
        ];
    }
}
