<?php

namespace Flowt\Reviews;

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Reviews\Models\CategoryWallet;
use Flowt\Reviews\Models\ReviewConfiguration;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Collection;
use Platform\Accounts\Models\UserPreference;
use Throwable;

/**
 * Valida una propuesta de revisión contra los datos actuales y calcula todo su efecto sin escribir nada
 * (`planReview` de Flowt). Debe llamarse dentro de la transacción que aplicará el plan, con las carteras bloqueadas.
 *
 * La propuesta: reason, operation_id, expected_version (de get_movement_context), configuration_revision y, opcionales,
 * name, category_id, subscription_id o new_subscription {name, amount_minor, frequency: monthly, day, anchor_date,
 * evidence_transaction_ids, reason} y evidence [{source, reference, summary}].
 */
class ReviewPlanner
{
    public const PROPOSAL_FIELDS = ['name', 'category_id', 'subscription_id', 'new_subscription', 'reason', 'evidence', 'expected_version', 'configuration_revision', 'operation_id'];

    public const SUBSCRIPTION_FIELDS = ['name', 'amount_minor', 'frequency', 'day', 'anchor_date', 'evidence_transaction_ids', 'reason'];

    public function __construct(private WalletReassignment $reassignment) {}

    /**
     * @param  array<string, mixed>  $proposal
     * @param  Collection<string, Wallet>  $wallets  Carteras de la cuenta por id, bloqueadas.
     * @return array{changes: array<string, string|null>, wallet_deltas: array<string, int>, new_subscription: array<string, mixed>|null, links: list<string>, explanation: string, evidence: list<mixed>}
     */
    public function plan(Transaction $transaction, array $proposal, Collection $wallets): array
    {
        $userId = $transaction->user_id;
        if (array_diff(array_keys($proposal), self::PROPOSAL_FIELDS) !== []) {
            throw new ReviewRejected('forbidden_fields', 'La propuesta contiene campos no admitidos.');
        }
        if (($proposal['expected_version'] ?? null) !== (string) $transaction->review_version) {
            throw new ReviewRejected('version_conflict', 'El movimiento cambió después de consultarlo; vuelve a pedir su contexto.', 'expected_version');
        }
        if (($proposal['configuration_revision'] ?? null) !== ReviewConfiguration::revisionFor($userId)) {
            throw new ReviewRejected('configuration_conflict', 'La configuración cambió después de consultarla.', 'configuration_revision');
        }
        if (! is_string($proposal['operation_id'] ?? null) || trim($proposal['operation_id']) === '') {
            throw new ReviewRejected('invalid_operation', 'Falta el identificador de operación.', 'operation_id');
        }
        if (mb_strlen(trim($proposal['operation_id'])) > 200) {
            throw new ReviewRejected('invalid_operation', 'El identificador de operación no puede pasar de 200 caracteres.', 'operation_id');
        }
        if (! is_string($proposal['reason'] ?? null) || trim($proposal['reason']) === '') {
            throw new ReviewRejected('missing_reason', 'La revisión necesita una explicación.', 'reason');
        }
        if (! self::eligible($transaction, $wallets)) {
            throw new ReviewRejected('ineligible_movement', 'La revisión solo admite ingresos y gastos externos contabilizados.');
        }
        $mapping = CategoryWallet::mapFor($userId);
        $changes = [];
        $categoryId = array_key_exists('category_id', $proposal) ? $proposal['category_id'] : $transaction->category_id;
        $category = null;
        if (array_key_exists('category_id', $proposal)) {
            $category = is_string($categoryId) ? Category::query()->visibleTo($userId)->whereKey(strtolower($categoryId))->first() : null;
            if ($category === null || ! $category->appliesTo($transaction->kind)) {
                throw new ReviewRejected('invalid_category', 'Categoría no válida para este movimiento.', 'category_id');
            }
            $categoryId = $category->id;
            if ($categoryId !== $transaction->category_id) {
                if (ReviewFields::locked($transaction, 'category_id')) {
                    throw new ReviewRejected('manual_field', 'La categoría está protegida por una decisión manual.', 'category_id');
                }
                $changes['category_id'] = $categoryId;
            }
        }
        if (array_key_exists('name', $proposal)) {
            $name = $proposal['name'];
            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 300 || preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 1) {
                throw new ReviewRejected('invalid_name', 'Nombre no válido.', 'name');
            }
            if (mb_substr(trim($name), 0, 500) !== $transaction->concept) {
                if (ReviewFields::locked($transaction, 'concept')) {
                    throw new ReviewRejected('manual_field', 'El nombre está protegido por una decisión manual.', 'name');
                }
                $changes['concept'] = trim($name);
            }
        }

        $currentWallet = $transaction->kind === Transaction::KIND_EXPENSE ? ReviewFields::expenseWallet($transaction) : null;
        $systemWallet = $wallets->first(fn (Wallet $wallet): bool => $wallet->wallet_type === 'subscriptions' && $wallet->is_active && $wallet->currency === $transaction->currency);
        $newSubscription = null;
        $links = [];
        $subscriptionId = array_key_exists('subscription_id', $proposal) ? $proposal['subscription_id'] : $transaction->subscription_id;
        $subscriptionWallet = null;
        if (array_key_exists('new_subscription', $proposal) && array_key_exists('subscription_id', $proposal)) {
            throw new ReviewRejected('invalid_subscription', 'No se puede crear una suscripción y vincular otra a la vez.', 'new_subscription');
        }
        if (array_key_exists('new_subscription', $proposal)) {
            [$newSubscription, $links] = $this->newSubscription($transaction, $proposal['new_subscription'], $categoryId, $mapping, $wallets, $systemWallet, $currentWallet);
            $subscriptionWallet = $newSubscription['wallet_id'] ?? $systemWallet?->id;
            $subscriptionId = 'new';
        } elseif ($subscriptionId !== null) {
            $subscription = is_string($subscriptionId) ? Subscription::query()->where('user_id', $userId)->whereKey(strtolower($subscriptionId))->first() : null;
            if ($subscription === null) {
                throw new ReviewRejected('invalid_subscription', 'La suscripción no existe.', 'subscription_id');
            }
            if (! $subscription->is_active || $subscription->currency !== $transaction->currency) {
                throw new ReviewRejected('invalid_subscription', 'La suscripción está inactiva o usa otra divisa.', 'subscription_id');
            }
            $subscriptionId = $subscription->id;
            $subscriptionWallet = $subscription->wallet_id;
        }
        if (array_key_exists('subscription_id', $proposal) && $subscriptionId === null) {
            throw new ReviewRejected('invalid_subscription', 'La revisión no retira vínculos con suscripciones.', 'subscription_id');
        }
        if ($subscriptionId !== $transaction->subscription_id) {
            if ($transaction->kind !== Transaction::KIND_EXPENSE || ReviewFields::locked($transaction, 'subscription_id')) {
                throw new ReviewRejected('manual_field', 'Este movimiento no admite cambiar la suscripción.', 'subscription_id');
            }
            if ($transaction->subscription_id !== null) {
                throw new ReviewRejected('subscription_conflict', 'El movimiento ya está vinculado a otra suscripción.', 'subscription_id');
            }
            $changes['subscription_id'] = $subscriptionId;
        }

        $target = $currentWallet;
        if ($transaction->kind === Transaction::KIND_EXPENSE && ! ReviewFields::locked($transaction, 'wallet_id')) {
            $mapped = is_string($categoryId) ? ($mapping[$categoryId] ?? null) : null;
            $target = $mapped ?? $subscriptionWallet ?? $target;
            if ($mapped !== null || $subscriptionWallet !== null) {
                $this->reassignment->usable($wallets, (string) $target);
            }
        }
        $deltas = [];
        if ($target !== null && $target !== $currentWallet) {
            $deltas = $this->reassignment->plan($transaction, $target, $wallets);
            if ($deltas !== []) {
                $changes['wallet_id'] = $target;
            }
        }

        return [
            'changes' => $changes, 'wallet_deltas' => $deltas, 'new_subscription' => $newSubscription, 'links' => $links,
            'explanation' => trim($proposal['reason']), 'evidence' => array_values((array) ($proposal['evidence'] ?? [])),
        ];
    }

    /** @param Collection<string, Wallet> $wallets */
    public static function eligible(Transaction $transaction, Collection $wallets): bool
    {
        if ($transaction->isVoided() || ! in_array($transaction->kind, [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE], true) || $transaction->is_internal) {
            return false;
        }
        foreach ($transaction->netEntries() as $entry) {
            if (in_array($wallets->get($entry->wallet_id)?->wallet_type, ['cash', 'internal'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Suscripción mensual nueva respaldada por al menos tres gastos de tres meses consecutivos, en EUR.
     *
     * @param  array<string, string>  $mapping
     * @param  Collection<string, Wallet>  $wallets
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function newSubscription(Transaction $transaction, mixed $data, mixed $categoryId, array $mapping, Collection $wallets, ?Wallet $systemWallet, ?string $currentWallet): array
    {
        if (! is_array($data) || array_is_list($data) || count(array_diff(self::SUBSCRIPTION_FIELDS, array_keys($data))) > 0 || count(array_diff(array_keys($data), self::SUBSCRIPTION_FIELDS)) > 0) {
            throw new ReviewRejected('invalid_subscription', 'Datos de suscripción incompletos o con campos extra.', 'new_subscription');
        }
        if ($data['frequency'] !== 'monthly') {
            throw new ReviewRejected('invalid_frequency', 'Solo se crean suscripciones mensuales automáticamente.', 'new_subscription.frequency');
        }
        $ids = $data['evidence_transaction_ids'];
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) < 3 || count($ids) > 50
            || count(array_filter($ids, fn (mixed $id): bool => is_string($id) && $id !== '')) !== count($ids)
            || count(array_unique(array_map('strtolower', $ids))) !== count($ids)) {
            throw new ReviewRejected('invalid_evidence', 'Se necesitan entre 3 y 50 movimientos distintos como prueba.', 'new_subscription.evidence_transaction_ids');
        }
        $ids = array_map('strtolower', $ids);
        if (! in_array($transaction->id, $ids, true)) {
            throw new ReviewRejected('invalid_evidence', 'La prueba debe incluir el movimiento revisado.', 'new_subscription.evidence_transaction_ids');
        }
        if ($transaction->currency !== 'EUR') {
            throw new ReviewRejected('unsupported_currency', 'La creación automática solo admite EUR.', 'new_subscription');
        }
        if (! is_string($data['name']) || trim($data['name']) === '' || mb_strlen($data['name']) > 100 || ! is_string($data['reason']) || trim($data['reason']) === '') {
            throw new ReviewRejected('invalid_subscription', 'Faltan el nombre o la justificación de la suscripción.', 'new_subscription');
        }
        if (! is_int($data['day']) || $data['day'] < 1 || $data['day'] > 31 || ! is_int($data['amount_minor']) || $data['amount_minor'] <= 0
            || $data['amount_minor'] > (int) config('flowt.max_amount_minor')) {
            throw new ReviewRejected('invalid_subscription', 'Importe o día de pago no válidos.', 'new_subscription');
        }
        $timezone = UserPreference::forUser($transaction->user_id)->timezone;
        $anchor = self::localDate($data['anchor_date'], $timezone);
        $evidence = Transaction::query()->where('user_id', $transaction->user_id)->whereIn('id', $ids)
            ->with('entries')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($evidence->count() !== count($ids)) {
            throw new ReviewRejected('invalid_evidence', 'Un movimiento de prueba no existe.', 'new_subscription.evidence_transaction_ids');
        }
        $months = [];
        foreach ($evidence as $item) {
            if ($item->kind !== Transaction::KIND_EXPENSE || ! self::eligible($item, $wallets) || $item->amount_minor <= 0) {
                throw new ReviewRejected('invalid_evidence', 'Las pruebas deben ser gastos externos.', 'new_subscription.evidence_transaction_ids');
            }
            if ($item->currency !== $transaction->currency) {
                throw new ReviewRejected('currency_conflict', 'Las divisas de las pruebas no coinciden.', 'new_subscription.evidence_transaction_ids');
            }
            if ($item->subscription_id !== null || ReviewFields::locked($item, 'subscription_id')) {
                throw new ReviewRejected('subscription_conflict', 'Una prueba ya está vinculada a una suscripción o protegida.', 'new_subscription.evidence_transaction_ids');
            }
            $day = $item->occurred_at->copy()->setTimezone($timezone);
            $months[$day->year * 12 + $day->month] = true;
        }
        $consecutive = false;
        foreach (array_keys($months) as $month) {
            $consecutive = $consecutive || (isset($months[$month + 1], $months[$month + 2]));
        }
        if (! $consecutive) {
            throw new ReviewRejected('insufficient_months', 'Las pruebas no cubren tres meses consecutivos.', 'new_subscription.evidence_transaction_ids');
        }
        $code = is_string($categoryId) ? Category::query()->whereKey($categoryId)->value('code') : null;
        $mapped = is_string($categoryId) ? ($mapping[$categoryId] ?? null) : null;
        // Como Flowt: la cartera de la categoría, si no la de suscripciones (la sincroniza el backend) y, sin ella, la del gasto.
        $walletId = $mapped ?? ($systemWallet !== null ? null : $currentWallet);
        if ($walletId !== null) {
            $this->reassignment->usable($wallets, $walletId);
        }

        return [[
            'name' => trim($data['name']), 'total_amount_minor' => $data['amount_minor'], 'frequency' => 'monthly',
            'start_date' => $anchor, 'payment_day' => $data['day'], 'currency' => $transaction->currency,
            'category' => in_array($code, Subscription::CATEGORIES, true) ? $code : 'otros', 'wallet_id' => $walletId,
        ], $ids];
    }

    private static function localDate(mixed $value, string $timezone): string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2}))?$/D', $value) !== 1) {
            throw new ReviewRejected('invalid_date', 'Fecha de referencia no válida.', 'new_subscription.anchor_date');
        }
        try {
            return strlen($value) === 10 ? CarbonImmutable::parse($value, $timezone)->toDateString()
                : CarbonImmutable::parse($value)->setTimezone($timezone)->toDateString();
        } catch (Throwable) {
            throw new ReviewRejected('invalid_date', 'Fecha de referencia no válida.', 'new_subscription.anchor_date');
        }
    }
}
