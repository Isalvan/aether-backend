<?php

namespace Flowt\Mail\Actions;

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailMovement;
use Flowt\Reviews\ReviewService;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Actions\CreateWallet;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class PostMailMovements
{
    public function __construct(private PostTransaction $post, private NotifyChange $notify, private CreateWallet $createWallet) {}

    /**
     * El consumidor bloquea el correo y abre la transacción que contiene libro, recibos y estado.
     *
     * Las claves de $movements son el número del movimiento dentro del correo (el recibo que evita duplicarlo).
     * Con $partialReason se apuntan los válidos y el correo queda en revisión por los que se descartaron, como
     * la extracción parcial de Flowt; al aprobarlo a mano solo se añaden los que el usuario confirme.
     *
     * @param  array<int, array<string, mixed>>  $movements
     */
    public function execute(BankEmail $email, array $movements, bool $manual = false, ?string $partialReason = null): void
    {
        if (! $manual) {
            $signatures = array_map(
                fn (array $movement): string => $movement['kind'].'|'.$movement['amount_minor'].'|'.$movement['occurred_at'].'|'.mb_strtolower(trim((string) $movement['concept'])),
                $movements,
            );
            if (count($signatures) !== count(array_unique($signatures))) {
                throw new MailReviewRequired('La extracción contiene movimientos duplicados.');
            }
            $this->assertNoCrossEmailDuplicates($email, $movements);
        }
        $ids = [];
        $posted = [];
        if ($manual) {
            // Lo ya apuntado de una extracción parcial se conserva; lo aprobado a mano va detrás.
            $previous = MailMovement::query()->where('bank_email_id', $email->id)->orderBy('movement_index')->get();
            $ids = $previous->pluck('transaction_id')->all();
            $offset = $previous->isEmpty() ? 0 : (int) $previous->max('movement_index') + 1;
            $movements = array_combine(array_map(fn (int $index): int => $index + $offset, array_keys($movements)), $movements);
        }
        foreach ($movements as $index => $movement) {
            $receipt = MailMovement::query()->where('bank_email_id', $email->id)->where('movement_index', $index)->first();
            if ($receipt !== null) {
                $ids[] = $receipt->transaction_id;

                continue;
            }
            if (($movement['cash_withdrawal'] ?? false) === true) {
                $transaction = $this->cashWithdrawal($email, $movement, $manual);
                MailMovement::query()->create(['bank_email_id' => $email->id, 'movement_index' => $index, 'transaction_id' => $transaction->id]);
                $ids[] = $transaction->id;

                continue;
            }
            $subscription = null;
            $wallet = null;
            if ($manual && isset($movement['wallet_id'])) {
                $wallet = Wallet::query()->where('user_id', $email->user_id)->whereKey($movement['wallet_id'])
                    ->where('is_active', true)->where('currency', $movement['currency'])->first();
                if ($wallet === null) {
                    throw new MailReviewRequired('La cartera no existe, está archivada o tiene otra divisa.');
                }
            } elseif ($movement['kind'] === 'expense') {
                $subscription = $this->subscription($email->user_id, $movement);
                $wallet = $subscription?->wallet;
                if ($wallet !== null && ($wallet->user_id !== $email->user_id || ! $wallet->is_active
                    || $wallet->deleted_at !== null || $wallet->currency !== $movement['currency'])) {
                    $wallet = null;
                    $subscription = null;
                }
            }
            $wallet ??= Wallet::query()->where('user_id', $email->user_id)->where('wallet_type', 'primary')
                ->where('is_active', true)->where('currency', $movement['currency'])->first();
            if ($wallet === null) {
                throw new MailReviewRequired('Configura una cartera principal activa en la divisa del movimiento.');
            }
            // Lo que elige el usuario al aprobar es su categoría; lo que propone el lector queda como sugerencia
            // para confirmar, igual que en Flowt, y nunca ocupa category_id.
            $categoryId = $manual ? ($movement['category_id'] ?? null) : null;
            $suggestedId = $manual ? null : ($movement['category_id'] ?? null);
            if ($suggestedId !== null) {
                $category = Category::query()->visibleTo($email->user_id)->whereKey($suggestedId)->first();
                if ($category === null || ! $category->appliesTo($movement['kind'])) {
                    $suggestedId = null;
                }
            }
            $transaction = $this->post->execute($email->user_id, [
                'kind' => $movement['kind'], 'concept' => $movement['concept'], 'amount_minor' => $movement['amount_minor'],
                'occurred_at' => $movement['occurred_at'], 'category_id' => $categoryId,
                'suggested_category_id' => $suggestedId,
                'suggested_category_confidence' => $suggestedId === null ? null : ($movement['category_confidence'] ?? 'baja'),
                'subscription_id' => $subscription?->id,
                'suggested_tax_kind' => $movement['suggested_tax_kind'] ?? null,
                'tax_reviewed_at' => ($movement['tax_reviewed'] ?? false) === true ? now()->utc()->toISOString() : null,
                'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => ($movement['kind'] === 'expense' ? -1 : 1) * $movement['amount_minor']]],
            ], 'email');
            MailMovement::query()->create(['bank_email_id' => $email->id, 'movement_index' => $index, 'transaction_id' => $transaction->id]);
            $ids[] = $transaction->id;
            $posted[] = ['kind' => $movement['kind'], 'amount_minor' => (int) $movement['amount_minor'], 'concept' => $movement['concept'], 'currency' => $movement['currency']];
        }
        if (! $manual && $posted !== []) {
            // Aviso al móvil solo cuando el movimiento ya está guardado; un fallo del aviso no afecta al correo.
            $userId = $email->user_id;
            DB::afterCommit(fn () => app(NotifyNewMailMovements::class)->execute($userId, $posted));
        }
        $status = $partialReason === null ? 'processed' : 'needs_review';
        $email->update([
            'status' => $status, 'transaction_ids' => $ids, 'processed_at' => now()->utc(),
            'error_reason' => $partialReason, 'processing_token' => null, 'processing_started_at' => null,
        ]);
        $this->notify->execute($email->user_id, 'flowt', 'bank_emails', $status, [$email->id]);
        // Lo que procesa el lector pasa a la revisión asistida; lo que aprueba el usuario a mano ya está revisado.
        if (! $manual) {
            app(ReviewService::class)->open($email, $ids);
        }
    }

    /**
     * Un reintegro en cajero no es gasto ni ingreso: pasa el importe de la cartera de la cuenta a la de Efectivo,
     * igual que una retirada manual. Si no hay cartera de Efectivo activa en la divisa, se crea.
     *
     * @param  array<string, mixed>  $movement
     */
    private function cashWithdrawal(BankEmail $email, array $movement, bool $manual): Transaction
    {
        if ($movement['kind'] !== 'expense') {
            throw new MailReviewRequired('Un reintegro en cajero solo puede ser una salida de la cuenta.');
        }
        $source = null;
        if ($manual && isset($movement['wallet_id'])) {
            $source = Wallet::query()->where('user_id', $email->user_id)->whereKey($movement['wallet_id'])
                ->where('is_active', true)->where('currency', $movement['currency'])->where('wallet_type', '!=', 'cash')->first();
            if ($source === null) {
                throw new MailReviewRequired('La cartera de origen no existe, está archivada, es de efectivo o tiene otra divisa.');
            }
        }
        $source ??= Wallet::query()->where('user_id', $email->user_id)->where('wallet_type', 'primary')
            ->where('is_active', true)->where('currency', $movement['currency'])->first();
        if ($source === null) {
            throw new MailReviewRequired('Configura una cartera principal activa en la divisa del movimiento.');
        }
        $cash = Wallet::query()->where('user_id', $email->user_id)->where('wallet_type', 'cash')
            ->where('is_active', true)->where('currency', $movement['currency'])->orderBy('sort_order')->orderBy('id')->first()
            ?? $this->createWallet->execute(User::query()->findOrFail($email->user_id), [
                'name' => 'Efectivo', 'wallet_type' => 'cash', 'currency' => $movement['currency'], 'allocation_type' => 'none',
            ]);

        return $this->post->execute($email->user_id, [
            'kind' => Transaction::KIND_TRANSFER, 'concept' => 'Retirada de efectivo: '.$movement['concept'],
            'amount_minor' => $movement['amount_minor'], 'occurred_at' => $movement['occurred_at'],
            'entries' => [
                ['wallet_id' => $source->id, 'amount_minor' => -$movement['amount_minor']],
                ['wallet_id' => $cash->id, 'amount_minor' => $movement['amount_minor']],
            ],
        ], 'email');
    }

    /** @param array<string, mixed> $movement */
    private function subscription(string $userId, array $movement): ?Subscription
    {
        $localDate = CarbonImmutable::parse($movement['occurred_at'])->setTimezone(UserPreference::forUser($userId)->timezone)->toDateString();
        $subscriptions = Subscription::query()->where('user_id', $userId)->where('is_active', true)
            ->where('currency', $movement['currency'])->whereNotNull('wallet_id')
            ->where('start_date', '<=', $localDate)
            ->where(fn ($query) => $query->whereNull('cancel_effective_date')->orWhere('cancel_effective_date', '>', $localDate))
            ->with('wallet')->get();
        $byName = $subscriptions->filter(fn (Subscription $subscription): bool => mb_strlen($subscription->name) >= 3
            && str_contains(mb_strtolower($movement['concept']), mb_strtolower($subscription->name)));
        if ($byName->count() === 1) {
            return $byName->first();
        }
        if ($byName->isNotEmpty()) {
            return null;
        }
        $byAmount = $subscriptions->filter(fn (Subscription $subscription): bool => $subscription->userAmountMinor() === $movement['amount_minor']);

        return $byAmount->count() === 1 ? $byAmount->first() : null;
    }

    /**
     * Comprueba si algún movimiento coincide con otro ya contabilizado desde un correo distinto del mismo usuario
     * en el mismo día natural (zona horaria de la cuenta), para mandar el correo entero a revisión sin apuntar nada.
     *
     * @param  array<int, array<string, mixed>>  $movements
     */
    private function assertNoCrossEmailDuplicates(BankEmail $email, array $movements): void
    {
        $timezone = UserPreference::forUser($email->user_id)->timezone;
        foreach ($movements as $movement) {
            $localDay = CarbonImmutable::parse($movement['occurred_at'])->setTimezone($timezone)->startOfDay();
            $kind = ($movement['cash_withdrawal'] ?? false) === true ? Transaction::KIND_TRANSFER : $movement['kind'];
            $duplicate = Transaction::query()
                ->join('flowt_mail_movements', 'flowt_mail_movements.transaction_id', '=', 'flowt_transactions.id')
                ->where('flowt_transactions.user_id', $email->user_id)
                ->where('flowt_transactions.status', '!=', Transaction::STATUS_VOIDED)
                ->where('flowt_transactions.kind', $kind)
                ->where('flowt_transactions.amount_minor', $movement['amount_minor'])
                ->where('flowt_transactions.currency', $movement['currency'])
                ->where('flowt_transactions.occurred_at', '>=', $localDay->utc()->format('Y-m-d\TH:i:s\Z'))
                ->where('flowt_transactions.occurred_at', '<', $localDay->addDay()->startOfDay()->utc()->format('Y-m-d\TH:i:s\Z'))
                ->where('flowt_mail_movements.bank_email_id', '!=', $email->id)
                ->exists();
            if ($duplicate) {
                throw new MailReviewRequired('Posible duplicado: ya hay un movimiento igual apuntado desde otro correo del banco.');
            }
        }
    }
}
