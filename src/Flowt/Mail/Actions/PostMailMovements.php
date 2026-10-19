<?php

namespace Flowt\Mail\Actions;

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailMovement;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Wallets\Models\Wallet;
use Platform\Accounts\Models\UserPreference;
use Platform\Realtime\Actions\NotifyChange;

class PostMailMovements
{
    public function __construct(private PostTransaction $post, private NotifyChange $notify) {}

    /**
     * El consumidor bloquea el correo y abre la transacción que contiene libro, recibos y estado.
     *
     * @param  list<array<string, mixed>>  $movements
     */
    public function execute(BankEmail $email, array $movements, bool $manual = false): void
    {
        if (! $manual) {
            $signatures = array_map(
                fn (array $movement): string => $movement['kind'].'|'.$movement['amount_minor'].'|'.$movement['occurred_at'].'|'.mb_strtolower(trim((string) $movement['concept'])),
                $movements,
            );
            if (count($signatures) !== count(array_unique($signatures))) {
                throw new MailReviewRequired('La extracción contiene movimientos duplicados.');
            }
        }
        $ids = [];
        foreach ($movements as $index => $movement) {
            $receipt = MailMovement::query()->where('bank_email_id', $email->id)->where('movement_index', $index)->first();
            if ($receipt !== null) {
                $ids[] = $receipt->transaction_id;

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
            $categoryId = $movement['category_id'] ?? null;
            if (! $manual && $categoryId !== null) {
                $category = Category::query()->visibleTo($email->user_id)->whereKey($categoryId)->first();
                if ($category === null || ! $category->appliesTo($movement['kind'])) {
                    $categoryId = null;
                }
            }
            $transaction = $this->post->execute($email->user_id, [
                'kind' => $movement['kind'], 'concept' => $movement['concept'], 'amount_minor' => $movement['amount_minor'],
                'occurred_at' => $movement['occurred_at'], 'category_id' => $categoryId,
                'subscription_id' => $subscription?->id,
                'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => ($movement['kind'] === 'expense' ? -1 : 1) * $movement['amount_minor']]],
            ], 'email');
            MailMovement::query()->create(['bank_email_id' => $email->id, 'movement_index' => $index, 'transaction_id' => $transaction->id]);
            $ids[] = $transaction->id;
        }
        $email->update([
            'status' => 'processed', 'transaction_ids' => $ids, 'processed_at' => now()->utc(),
            'error_reason' => null, 'processing_token' => null, 'processing_started_at' => null,
        ]);
        $this->notify->execute($email->user_id, 'flowt', 'bank_emails', 'processed', [$email->id]);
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
}
