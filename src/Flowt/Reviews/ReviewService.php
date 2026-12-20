<?php

namespace Flowt\Reviews;

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailMovement;
use Flowt\Receipts\Models\Receipt;
use Flowt\Reviews\Models\CategoryWallet;
use Flowt\Reviews\Models\ReviewConfiguration;
use Flowt\Reviews\Models\ReviewHistory;
use Flowt\Reviews\Models\ReviewJob;
use Flowt\Reviews\Models\ReviewQuestion;
use Flowt\Subscriptions\Actions\CreateSubscription;
use Flowt\Subscriptions\Actions\DeleteSubscription;
use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Http\TransactionResource;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TransactionChanges;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

/**
 * Segunda revisión de los movimientos que llegan por correo (`ReviewService` de Flowt): colas, contexto, propuestas
 * validadas, aplicación atómica con auditoría, reversión segura, preguntas al usuario y reintentos con espera.
 */
class ReviewService
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private ReviewPlanner $planner, private WalletReassignment $reassignment, private WalletBalances $balances,
        private WalletDebts $debts, private CreateSubscription $createSubscription, private DeleteSubscription $deleteSubscription,
    ) {}

    /** Abre la revisión de los ingresos y gastos que acaba de contabilizar un correo. Idempotente. */
    public function open(BankEmail $email, array $transactionIds): void
    {
        $transactions = Transaction::query()->where('user_id', $email->user_id)->whereIn('id', $transactionIds)
            ->whereIn('kind', [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE])->where('is_internal', false)->pluck('id');
        foreach ($transactions as $id) {
            ReviewJob::query()->firstOrCreate(['transaction_id' => $id], ['user_id' => $email->user_id, 'bank_email_id' => $email->id]);
        }
    }

    /** @return array{items: list<array<string, mixed>>, next_cursor: string|null} */
    public function pending(string $userId, int $limit = 20, ?string $cursor = null): array
    {
        $query = ReviewJob::query()->where('user_id', $userId)->whereIn('state', ReviewJob::OPEN_STATES)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()->utc()))
            ->with('transaction')->orderBy('created_at')->orderBy('id');
        $this->after($query, ReviewJob::class, $userId, $cursor, 'asc');
        $jobs = $query->limit($limit + 1)->get();
        $page = $jobs->take($limit);

        return [
            'items' => $page->map(fn (ReviewJob $job): array => [...self::jobPayload($job), 'transaction' => [
                'id' => $job->transaction->id, 'kind' => $job->transaction->kind, 'concept' => $job->transaction->concept,
                'amount_minor' => $job->transaction->amount_minor, 'currency' => $job->transaction->currency,
                'occurred_at' => $job->transaction->occurred_at->copy()->utc()->toISOString(),
            ]])->values()->all(),
            'next_cursor' => $jobs->count() > $limit ? $page->last()?->id : null,
        ];
    }

    /** @return array<string, mixed> */
    public function context(string $userId, string $transactionId): array
    {
        $transaction = $this->transaction($userId, $transactionId, false);
        $job = $this->job($userId, $transaction->id);
        $mail = MailMovement::query()->where('transaction_id', $transaction->id)->first();
        $email = $mail === null ? null : BankEmail::query()->where('user_id', $userId)->whereKey($mail->bank_email_id)->first();

        return [
            'transaction' => TransactionResource::make($transaction->load(TransactionResource::RELATIONS)),
            'version' => (string) $transaction->review_version,
            'wallet_id' => $transaction->kind === Transaction::KIND_EXPENSE ? ReviewFields::expenseWallet($transaction) : null,
            'locked_fields' => array_values(array_filter(ReviewFields::FIELDS, fn (string $field): bool => ReviewFields::locked($transaction, $field))),
            'review' => self::jobPayload($job),
            'email' => $email === null ? null : [
                'id' => $email->id, 'sender' => $email->sender, 'subject' => $email->subject, 'body' => $email->body,
                'received_at' => $email->received_at?->copy()->utc()->toISOString(),
            ],
            'has_receipt' => Receipt::query()->where('user_id', $userId)->where('transaction_id', $transaction->id)->exists(),
        ];
    }

    /** @return array<string, mixed> */
    public function configuration(string $userId): array
    {
        $balances = $this->balances->forUser($userId);

        return [
            'configuration' => ['revision' => ReviewConfiguration::revisionFor($userId), 'category_wallets' => (object) CategoryWallet::mapFor($userId)],
            'categories' => Category::query()->visibleTo($userId)->orderBy('label')->get()->map(fn (Category $category): array => [
                'id' => $category->id, 'code' => $category->code, 'label' => $category->label, 'kind' => $category->kind,
            ])->all(),
            'wallets' => Wallet::query()->where('user_id', $userId)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (Wallet $wallet): array => [
                    'id' => $wallet->id, 'name' => $wallet->name, 'wallet_type' => $wallet->wallet_type, 'allocation_type' => $wallet->allocation_type,
                    'goal_amount_minor' => $wallet->goal_amount_minor, 'cap_at_goal' => $wallet->cap_at_goal, 'currency' => $wallet->currency,
                    'balance_minor' => $balances[$wallet->id] ?? 0, 'takes_expenses' => WalletReassignment::takesExpenses($wallet),
                ])->all(),
            'subscriptions' => Subscription::query()->where('user_id', $userId)->orderBy('name')->get()->map(fn (Subscription $subscription): array => [
                'id' => $subscription->id, 'name' => $subscription->name, 'total_amount_minor' => $subscription->total_amount_minor,
                'user_amount_minor' => $subscription->user_amount_minor, 'currency' => $subscription->currency, 'frequency' => $subscription->frequency,
                'payment_day' => $subscription->payment_day, 'wallet_id' => $subscription->wallet_id, 'is_active' => $subscription->is_active,
            ])->all(),
        ];
    }

    /** @return array{items: list<array<string, mixed>>, next_cursor: string|null} */
    public function related(string $userId, string $start, string $end, int $limit = 50, ?string $cursor = null): array
    {
        $query = Transaction::query()->where('user_id', $userId)->where('status', Transaction::STATUS_POSTED)
            ->where('occurred_at', '>=', CarbonImmutable::parse($start)->utc()->toISOString())
            ->where('occurred_at', '<', CarbonImmutable::parse($end)->utc()->toISOString())
            ->with(['entries.wallet', 'category', 'subscription'])->orderBy('occurred_at')->orderBy('id');
        if ($cursor !== null) {
            $after = Transaction::query()->where('user_id', $userId)->whereKey($cursor)->first()
                ?? throw new ReviewRejected('not_found', 'Cursor no válido.', 'cursor');
            $query->where(fn ($query) => $query->where('occurred_at', '>', $after->occurred_at)
                ->orWhere(fn ($query) => $query->where('occurred_at', $after->occurred_at)->where('id', '>', $after->id)));
        }
        $rows = $query->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return [
            'items' => $page->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id, 'kind' => $transaction->kind, 'concept' => $transaction->concept, 'original_concept' => $transaction->original_concept,
                'amount_minor' => $transaction->amount_minor, 'currency' => $transaction->currency,
                'occurred_at' => $transaction->occurred_at->copy()->utc()->toISOString(), 'is_internal' => $transaction->is_internal,
                'category' => $transaction->category === null ? null : ['id' => $transaction->category->id, 'code' => $transaction->category->code, 'label' => $transaction->category->label],
                'subscription' => $transaction->subscription === null ? null : ['id' => $transaction->subscription->id, 'name' => $transaction->subscription->name],
                'wallet_id' => $transaction->kind === Transaction::KIND_EXPENSE ? ReviewFields::expenseWallet($transaction) : null,
                'version' => (string) $transaction->review_version,
            ])->values()->all(),
            'next_cursor' => $rows->count() > $limit ? $page->last()?->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function preview(string $userId, string $transactionId, array $proposal): array
    {
        return DB::transaction(function () use ($userId, $transactionId, $proposal): array {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $wallets = $this->lockWallets($userId);
            $transaction = $this->transaction($userId, $transactionId, true);
            $this->openJob($userId, $transaction->id);
            $plan = $this->planner->plan($transaction, $proposal, $wallets);

            return self::visiblePlan($plan);
        });
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function apply(User $user, string $transactionId, array $proposal): array
    {
        $operationId = is_string($proposal['operation_id'] ?? null) ? trim($proposal['operation_id']) : '';
        $digest = hash('sha256', self::stableJson(['transaction_id' => strtolower($transactionId), 'proposal' => $proposal]));

        return DB::transaction(function () use ($user, $transactionId, $proposal, $operationId, $digest): array {
            User::query()->whereKey($user->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $existing = ReviewHistory::query()->where('user_id', $user->id)->where('operation_id', $operationId)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->request_digest !== $digest) {
                    throw new ReviewRejected('operation_conflict', 'El identificador de operación ya se usó con otros datos.', 'operation_id');
                }

                return $existing->result;
            }
            $wallets = $this->lockWallets($user->id);
            $transaction = $this->transaction($user->id, $transactionId, true);
            $job = $this->openJob($user->id, $transaction->id);
            $plan = $this->planner->plan($transaction, $proposal, $wallets);
            $reviewId = (string) Str::uuid7();
            $changes = $plan['changes'];
            $subscriptionId = null;
            if ($plan['new_subscription'] !== null) {
                try {
                    $subscriptionId = $this->createSubscription->execute($user, $plan['new_subscription'])->id;
                } catch (SubscriptionRejected $exception) {
                    throw new ReviewRejected('invalid_subscription', $exception->getMessage(), 'new_subscription');
                }
                $changes['subscription_id'] = $subscriptionId;
            }
            $currentWallet = $transaction->kind === Transaction::KIND_EXPENSE ? ReviewFields::expenseWallet($transaction) : null;
            $effects = [];
            foreach ($plan['links'] as $id) {
                if ($id !== $transaction->id) {
                    $effects[$id] = ['before' => ['subscription_id' => null], 'after' => ['subscription_id' => $subscriptionId]];
                }
            }
            $before = [];
            foreach (array_keys($changes) as $field) {
                $before[$field] = $field === 'wallet_id' ? $currentWallet : $transaction->getAttribute($field);
            }
            $effects[$transaction->id] = ['before' => $before, 'after' => $changes];

            if ($plan['wallet_deltas'] !== []) {
                $this->reassignment->apply($transaction, $plan['wallet_deltas']);
            }
            $touched = Transaction::query()->where('user_id', $user->id)->whereIn('id', array_keys($effects))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($effects as $id => $effect) {
                $model = $id === $transaction->id ? $transaction : $touched->get($id);
                $provenance = $model->field_provenance ?? [];
                foreach ($effect['after'] as $field => $value) {
                    if ($field !== 'wallet_id') {
                        $model->setAttribute($field, $value);
                    }
                    $provenance[$field] = ['source' => 'automatic', 'review_id' => $reviewId];
                }
                $model->field_provenance = $provenance;
                $model->review_version = $model->review_version + 1;
                $model->save();
                app(TransactionChanges::class)->execute($model, 'updated');
            }
            $result = ['review_id' => $reviewId, 'transaction_id' => $transaction->id, 'state' => 'reviewed', 'changes' => (object) $changes];
            $job->update(['state' => 'reviewed', 'review_id' => $reviewId]);
            ReviewHistory::query()->create([
                'id' => $reviewId, 'user_id' => $user->id, 'transaction_id' => $transaction->id, 'operation_id' => $operationId,
                'request_digest' => $digest, 'effects' => $effects,
                'wallet_move' => $plan['wallet_deltas'] === [] ? null : ['from' => $currentWallet, 'to' => $changes['wallet_id'] ?? null, 'credits' => $plan['wallet_deltas']],
                'financial_guard' => self::guard($transaction),
                'created_subscription_id' => $subscriptionId, 'subscription_evidence' => $proposal['new_subscription'] ?? null,
                'reason' => $plan['explanation'], 'evidence' => $plan['evidence'],
                'evidence_versions' => $touched->except([$transaction->id])->map(fn (Transaction $model): int => $model->review_version - 1)->all(),
                'prompt_version' => ReviewHistory::PROMPT_VERSION, 'result' => $result,
            ]);
            $this->notify($user->id, 'review_jobs', [$job->id]);

            return $result;
        });
    }

    /** @return array{items: list<array<string, mixed>>, next_cursor: string|null} */
    public function history(string $userId, int $limit = 20, ?string $cursor = null): array
    {
        $query = ReviewHistory::query()->where('user_id', $userId)->orderByDesc('created_at')->orderByDesc('id');
        $this->after($query, ReviewHistory::class, $userId, $cursor, 'desc');
        $rows = $query->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return [
            'items' => $page->map(fn (ReviewHistory $history): array => [
                'id' => $history->id, 'transaction_id' => $history->transaction_id, 'operation_id' => $history->operation_id,
                'effects' => $history->effects, 'wallet_move' => $history->wallet_move, 'created_subscription_id' => $history->created_subscription_id,
                'reason' => $history->reason, 'evidence' => $history->evidence, 'prompt_version' => $history->prompt_version,
                'reverted' => $history->reverted, 'reverted_at' => $history->reverted_at?->copy()->utc()->toISOString(),
                'created_at' => $history->created_at->copy()->utc()->toISOString(),
            ])->values()->all(),
            'next_cursor' => $rows->count() > $limit ? $page->last()?->id : null,
        ];
    }

    /** @return array{review_id: string, reverted: true} */
    public function revert(User $user, string $reviewId): array
    {
        return DB::transaction(function () use ($user, $reviewId): array {
            User::query()->whereKey($user->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $history = ReviewHistory::query()->where('user_id', $user->id)->whereKey($reviewId)->lockForUpdate()->first()
                ?? throw new ReviewRejected('not_found', 'Revisión no encontrada.', 'review_id');
            if ($history->reverted) {
                return ['review_id' => $history->id, 'reverted' => true];
            }
            $conflict = fn (string $message) => new ReviewRejected('revert_conflict', $message, 'review_id');
            $wallets = $this->lockWallets($user->id);
            $current = Transaction::query()->where('user_id', $user->id)->whereIn('id', [$history->transaction_id, ...array_keys($history->effects)])
                ->with('entries')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $root = $current->get($history->transaction_id)
                ?? throw new ReviewRejected('not_found', 'Movimiento no encontrado.', 'transaction_id');
            foreach ($history->effects as $id => $effect) {
                $model = $current->get($id) ?? throw $conflict('Un movimiento de la revisión ya no existe.');
                foreach ($effect['after'] as $field => $after) {
                    $value = $field === 'wallet_id' ? ReviewFields::expenseWallet($model) : $model->getAttribute($field);
                    if ($value !== $after || (($model->field_provenance ?? [])[$field]['review_id'] ?? null) !== $history->id
                        || in_array($field, $model->review_protected_fields ?? [], true)) {
                        throw $conflict('Hay cambios posteriores; no se puede deshacer automáticamente.');
                    }
                }
            }
            $move = $history->wallet_move;
            if ($move !== null) {
                // jsonb no conserva el orden de las claves: se compara ordenado.
                $stored = $history->financial_guard;
                $guardNow = self::guard($root);
                ksort($stored);
                ksort($guardNow);
                if ($guardNow !== $stored) {
                    throw $conflict('Los datos financieros del movimiento cambiaron.');
                }
                $debts = $this->debts->forUser($user->id);
                foreach (array_keys($move['credits']) as $walletId) {
                    $wallet = $wallets->get($walletId);
                    if ($wallet === null || ! $wallet->is_active || isset($debts[$walletId]) || $wallet->top_up_source_wallet_id !== null) {
                        throw $conflict('Una cartera tiene una deuda posterior o ya no está activa; necesita revisión manual.');
                    }
                }
            }
            $subscription = null;
            if ($history->created_subscription_id !== null) {
                $subscription = Subscription::query()->where('user_id', $user->id)->whereKey($history->created_subscription_id)->first();
                $linked = Transaction::query()->where('user_id', $user->id)->where('subscription_id', $history->created_subscription_id)->pluck('id')->all();
                if ($subscription !== null && ($subscription->updated_at->gt($history->created_at->copy()->addSeconds(5))
                    || array_diff($linked, array_keys($history->effects)) !== [])) {
                    throw $conflict('La suscripción tiene cambios o vínculos posteriores.');
                }
            }
            if ($move !== null) {
                $this->reassignment->apply($root, array_map(fn (int $delta): int => -$delta, $move['credits']));
            }
            foreach ($history->effects as $id => $effect) {
                $model = $current->get($id);
                $provenance = $model->field_provenance ?? [];
                foreach ($effect['before'] as $field => $value) {
                    if ($field !== 'wallet_id') {
                        $model->setAttribute($field, $value);
                    }
                }
                foreach (array_keys($effect['after']) as $field) {
                    $provenance[$field] = ['source' => 'manual', 'reverted_review_id' => $history->id];
                }
                $protected = array_values(array_unique([...($model->review_protected_fields ?? []), ...array_keys($effect['after'])]));
                sort($protected);
                $model->review_protected_fields = $protected;
                $model->field_provenance = $provenance;
                $model->review_version = $model->review_version + 1;
                $model->save();
                app(TransactionChanges::class)->execute($model, 'updated');
            }
            if ($subscription !== null) {
                $this->deleteSubscription->execute($user, $subscription->id);
            }
            $history->update(['reverted' => true, 'reverted_at' => now()->utc()]);

            return ['review_id' => $history->id, 'reverted' => true];
        });
    }

    /** @return array{state: string, attempts: int, last_error: string, next_attempt_at: string} */
    public function defer(string $userId, string $transactionId, string $state, string $reason): array
    {
        return DB::transaction(function () use ($userId, $transactionId, $state, $reason): array {
            $job = $this->job($userId, $transactionId, true);
            if ($job->state === 'reviewed') {
                throw new ReviewRejected('review_closed', 'La revisión ya está cerrada.', 'transaction_id');
            }
            $attempts = $job->attempts + 1;
            $next = now()->utc()->addDays(min($attempts, self::MAX_ATTEMPTS));
            $job->update([
                'state' => $attempts >= self::MAX_ATTEMPTS ? 'needs_user_input' : $state, 'attempts' => $attempts,
                'last_error' => $reason, 'next_attempt_at' => $next,
            ]);
            $this->notify($userId, 'review_jobs', [$job->id]);

            return ['state' => $job->state, 'attempts' => $attempts, 'last_error' => $reason, 'next_attempt_at' => $next->toISOString()];
        });
    }

    /**
     * @param  list<string>  $transactionIds
     * @return array{question_id: string, state: string}
     */
    public function ask(string $userId, string $clientId, array $transactionIds, string $question): array
    {
        $transactionIds = array_map('strtolower', $transactionIds);

        return DB::transaction(function () use ($userId, $clientId, $transactionIds, $question): array {
            $old = ReviewQuestion::query()->where('user_id', $userId)->where('client_id', $clientId)->lockForUpdate()->first();
            if ($old !== null) {
                if ($old->question !== $question || $old->transaction_ids !== $transactionIds) {
                    throw new ReviewRejected('question_conflict', 'El identificador de la pregunta ya se usó con otra pregunta.', 'question_id');
                }

                return ['question_id' => $old->id, 'state' => $old->state];
            }
            $jobs = [];
            foreach ($transactionIds as $id) {
                $jobs[] = $job = $this->job($userId, $id, true);
                if ($job->state === 'reviewed') {
                    throw new ReviewRejected('review_closed', 'Una de las revisiones ya está cerrada.', 'movement_ids');
                }
            }
            $model = ReviewQuestion::query()->create(['user_id' => $userId, 'client_id' => $clientId, 'question' => $question, 'transaction_ids' => $transactionIds]);
            foreach ($jobs as $job) {
                $job->update(['state' => 'needs_user_input', 'question_id' => $model->id]);
            }
            $this->notify($userId, 'review_questions', [$model->id]);

            return ['question_id' => $model->id, 'state' => 'open'];
        });
    }

    /** @return array{question_id: string, state: string} */
    public function answer(string $userId, string $questionId, string $answer): array
    {
        return DB::transaction(function () use ($userId, $questionId, $answer): array {
            // Vale el id de la pregunta o el que dio quien la hizo (record_question de Flowt usa el suyo).
            $question = ReviewQuestion::query()->where('user_id', $userId)
                ->where(fn ($query) => Str::isUuid($questionId)
                    ? $query->whereKey(strtolower($questionId))->orWhere('client_id', $questionId)
                    : $query->where('client_id', $questionId))
                ->lockForUpdate()->first()
                ?? throw new ReviewRejected('not_found', 'Pregunta no encontrada.', 'question_id');
            if ($question->state === 'resolved') {
                if ($question->answer !== $answer) {
                    throw new ReviewRejected('question_conflict', 'La pregunta ya tiene otra respuesta.', 'answer');
                }

                return ['question_id' => $question->id, 'state' => 'resolved'];
            }
            ReviewJob::query()->where('user_id', $userId)->where('question_id', $question->id)->where('state', 'needs_user_input')
                ->update(['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'user_answer' => $answer, 'updated_at' => now()->utc()]);
            $question->update(['state' => 'resolved', 'answer' => $answer, 'resolved_at' => now()->utc()]);
            $this->notify($userId, 'review_questions', [$question->id]);

            return ['question_id' => $question->id, 'state' => 'resolved'];
        });
    }

    /** @return array{items: list<array<string, mixed>>, errors: list<array<string, mixed>>} */
    public function questions(string $userId): array
    {
        return [
            'items' => ReviewQuestion::query()->where('user_id', $userId)->where('state', 'open')->orderBy('created_at')->limit(50)->get()
                ->map(fn (ReviewQuestion $question): array => [
                    'id' => $question->id, 'question' => $question->question, 'transaction_ids' => $question->transaction_ids,
                    'state' => $question->state, 'created_at' => $question->created_at->copy()->utc()->toISOString(),
                ])->all(),
            'errors' => ReviewJob::query()->where('user_id', $userId)->where('state', 'needs_user_input')->whereNull('question_id')
                ->orderBy('created_at')->limit(50)->get()->map(fn (ReviewJob $job): array => self::jobPayload($job))->all(),
        ];
    }

    /** @return array{category_wallets: object, revision: int} */
    public function setCategoryWallet(string $userId, string $categoryId, ?string $walletId): array
    {
        return DB::transaction(function () use ($userId, $categoryId, $walletId): array {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $config = ReviewConfiguration::query()->firstOrCreate(['user_id' => $userId]);
            $category = Category::query()->visibleTo($userId)->whereKey(strtolower($categoryId))->first();
            if ($walletId !== null) {
                if ($category === null || ! $category->appliesTo(Transaction::KIND_EXPENSE)) {
                    throw new ReviewRejected('invalid_category', 'Elige una categoría de gasto válida.', 'category_id');
                }
                $wallet = Wallet::query()->where('user_id', $userId)->whereKey(strtolower($walletId))->first();
                if ($wallet === null || ! WalletReassignment::takesExpenses($wallet)) {
                    throw new ReviewRejected('invalid_hucha', 'Elige una cartera activa para gastos bancarios.', 'wallet_id');
                }
                CategoryWallet::query()->updateOrCreate(['user_id' => $userId, 'category_id' => $category->id], ['wallet_id' => $wallet->id]);
                if (CategoryWallet::query()->where('user_id', $userId)->count() > CategoryWallet::MAX) {
                    throw new ReviewRejected('invalid_category', 'Demasiadas categorías asignadas.', 'category_id');
                }
            } else {
                CategoryWallet::query()->where('user_id', $userId)->where('category_id', strtolower($categoryId))->delete();
            }
            $config->update(['revision' => $config->revision + 1, 'last_changed_category_id' => $category?->id]);
            $this->notify($userId, 'review_configuration', [$userId]);

            return ['category_wallets' => (object) CategoryWallet::mapFor($userId), 'revision' => $config->revision];
        });
    }

    /**
     * Edición del usuario (`edit_movement` de Flowt): nombre, categoría y cartera de un gasto. Lo que cambia queda
     * protegido frente a la revisión. Cambiar la categoría de un gasto lo lleva a la cartera de esa categoría, salvo que
     * su cartera se eligiera a mano.
     *
     * @return array{transaction_id: string, changes: object}
     */
    public function edit(string $userId, string $transactionId, ?string $name, ?string $categoryId, ?string $walletId): array
    {
        return DB::transaction(function () use ($userId, $transactionId, $name, $categoryId, $walletId): array {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $wallets = $this->lockWallets($userId);
            $transaction = $this->transaction($userId, $transactionId, true);
            if ($transaction->isVoided()) {
                throw new ReviewRejected('ineligible_movement', 'El movimiento está anulado.', 'transaction_id');
            }
            $changes = [];
            $manual = [];
            if ($name !== null) {
                $changes['concept'] = trim($name);
                $manual[] = 'concept';
            }
            if ($categoryId !== null) {
                $category = Category::query()->visibleTo($userId)->whereKey(strtolower($categoryId))->first();
                if ($category === null || ! $category->appliesTo($transaction->kind)) {
                    throw new ReviewRejected('invalid_category', 'Categoría no válida para este movimiento.', 'category_id');
                }
                $changes['category_id'] = $category->id;
                $manual[] = 'category_id';
            }
            $current = $transaction->kind === Transaction::KIND_EXPENSE ? ReviewFields::expenseWallet($transaction) : null;
            $target = $current;
            if ($walletId !== null) {
                $target = strtolower($walletId);
                $manual[] = 'wallet_id';
            } elseif ($categoryId !== null && $transaction->kind === Transaction::KIND_EXPENSE && ! ReviewFields::locked($transaction, 'wallet_id')) {
                $target = CategoryWallet::mapFor($userId)[$changes['category_id']] ?? $target;
            }
            if ($target !== $current) {
                if (! ReviewPlanner::eligible($transaction, $wallets) || $transaction->kind !== Transaction::KIND_EXPENSE) {
                    throw new ReviewRejected('ineligible_movement', 'Este movimiento no admite cambiar de cartera.', 'wallet_id');
                }
                $deltas = $this->reassignment->plan($transaction, (string) $target, $wallets);
                if ($deltas !== []) {
                    $this->reassignment->apply($transaction, $deltas);
                    $changes['wallet_id'] = $target;
                }
            }
            if ($changes === [] && $walletId === null) {
                throw new ReviewRejected('invalid_edit', 'No hay campos para editar.');
            }
            foreach ($changes as $field => $value) {
                if ($field !== 'wallet_id') {
                    $transaction->setAttribute($field, $value);
                }
            }
            ReviewFields::markManual($transaction, $manual, 'user');
            if ($walletId === null && isset($changes['wallet_id'])) {
                $provenance = $transaction->field_provenance;
                $provenance['wallet_id'] = ['source' => 'automatic', 'source_detail' => 'user_category_mapping'];
                $transaction->field_provenance = $provenance;
            }
            $transaction->save();
            app(TransactionChanges::class)->execute($transaction, 'updated');

            return ['transaction_id' => $transaction->id, 'changes' => (object) $changes];
        });
    }

    /**
     * Después de bloquear la cuenta y antes de bloquear los movimientos.
     *
     * @return Collection<string, Wallet>
     */
    private function lockWallets(string $userId): Collection
    {
        return Wallet::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function transaction(string $userId, string $transactionId, bool $lock): Transaction
    {
        $query = Transaction::query()->where('user_id', $userId)->whereKey(strtolower($transactionId))->with('entries');

        return ($lock ? $query->lockForUpdate() : $query)->first()
            ?? throw new ReviewRejected('not_found', 'Movimiento no encontrado.', 'transaction_id');
    }

    private function job(string $userId, string $transactionId, bool $lock = false): ReviewJob
    {
        $query = ReviewJob::query()->where('user_id', $userId)->where('transaction_id', strtolower($transactionId));

        return ($lock ? $query->lockForUpdate() : $query)->first()
            ?? throw new ReviewRejected('not_found', 'El movimiento no tiene revisión.', 'transaction_id');
    }

    private function openJob(string $userId, string $transactionId): ReviewJob
    {
        $job = $this->job($userId, $transactionId, true);
        if (! in_array($job->state, ReviewJob::OPEN_STATES, true)) {
            throw new ReviewRejected('review_closed', 'La revisión ya está cerrada.', 'transaction_id');
        }

        return $job;
    }

    /**
     * @param  Builder<ReviewJob>|Builder<ReviewHistory>  $query
     * @param  class-string<ReviewJob|ReviewHistory>  $model
     */
    private function after($query, string $model, string $userId, ?string $cursor, string $direction): void
    {
        if ($cursor === null) {
            return;
        }
        $after = $model::query()->where('user_id', $userId)->whereKey($cursor)->first()
            ?? throw new ReviewRejected('not_found', 'Cursor no válido.', 'cursor');
        $operator = $direction === 'asc' ? '>' : '<';
        $query->where(fn ($query) => $query->where('created_at', $operator, $after->created_at)
            ->orWhere(fn ($query) => $query->where('created_at', $after->created_at)->where('id', $operator, $after->id)));
    }

    /** @return array<string, mixed> */
    private static function jobPayload(ReviewJob $job): array
    {
        return [
            'job_id' => $job->id, 'transaction_id' => $job->transaction_id, 'bank_email_id' => $job->bank_email_id, 'state' => $job->state,
            'attempts' => $job->attempts, 'next_attempt_at' => $job->next_attempt_at?->copy()->utc()->toISOString(),
            'last_error' => $job->last_error, 'question_id' => $job->question_id, 'user_answer' => $job->user_answer,
            'review_id' => $job->review_id, 'created_at' => $job->created_at->copy()->utc()->toISOString(),
        ];
    }

    /**
     * @param  array{changes: array<string, string|null>, wallet_deltas: array<string, int>, new_subscription: array<string, mixed>|null, links: list<string>, explanation: string, evidence: list<mixed>}  $plan
     * @return array<string, mixed>
     */
    private static function visiblePlan(array $plan): array
    {
        return [
            'changes' => (object) $plan['changes'], 'wallet_deltas' => (object) $plan['wallet_deltas'],
            'new_subscription' => $plan['new_subscription'], 'subscription_links' => $plan['links'],
            'explanation' => $plan['explanation'], 'evidence' => $plan['evidence'],
        ];
    }

    /** @return array<string, mixed> */
    private static function guard(Transaction $transaction): array
    {
        return [
            'amount_minor' => $transaction->amount_minor, 'kind' => $transaction->kind, 'currency' => $transaction->currency,
            'status' => $transaction->status, 'is_internal' => $transaction->is_internal,
            'wallet_id' => $transaction->kind === Transaction::KIND_EXPENSE ? ReviewFields::expenseWallet($transaction) : null,
        ];
    }

    private static function stableJson(mixed $value): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return (string) json_encode($sort($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param list<string> $ids */
    private function notify(string $userId, string $resource, array $ids): void
    {
        app(NotifyChange::class)->execute($userId, 'flowt', $resource, 'updated', $ids);
    }
}
