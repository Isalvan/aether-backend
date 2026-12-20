<?php

namespace Flowt\Penalties\Actions;

use Carbon\CarbonImmutable;
use Flowt\Penalties\Models\PenaltyTransaction;
use Flowt\Penalties\PenaltyEvents;
use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Transactions\Exceptions\CurrencyMismatch;
use Flowt\Transactions\Exceptions\TransactionRejected;
use Flowt\Transactions\Exceptions\WalletNotUsable;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;

class PostPenalty
{
    public function __construct(private PostTransaction $post, private PenaltyEvents $events) {}

    /** @param array{penalty_id: string, user_id: string, week_start: string, unit: int, amount_minor: int, currency: string, source_wallet_id: string, target_wallet_id: string, missed_date?: string|null} $data */
    public function execute(array $data, CarbonImmutable $requestedAt): void
    {
        DB::transaction(function () use ($data, $requestedAt): void {
            $userId = $data['user_id'];
            $user = User::withTrashed()->whereKey($userId)->lock('FOR NO KEY UPDATE')->first();
            if ($user === null) {
                throw new InvalidArgumentException('La cuenta indicada no existe.');
            }
            $existing = PenaltyTransaction::query()->where('penalty_id', $data['penalty_id'])->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->user_id !== $userId) {
                    throw new InvalidArgumentException('La penalización no pertenece a la cuenta indicada.');
                }

                return;
            }
            if ($user->trashed()) {
                $penalty = PenaltyTransaction::query()->create([
                    'penalty_id' => $data['penalty_id'], 'user_id' => $userId,
                    'status' => 'rejected', 'rejection_reason' => 'La cuenta está eliminada.',
                ]);
                $this->events->publish($penalty);

                return;
            }
            $transaction = null;
            $reason = null;
            try {
                if ($data['source_wallet_id'] === $data['target_wallet_id']) {
                    throw new WalletNotUsable('target_wallet_id');
                }
                // Comprobar la divisa solicitada bajo los mismos bloqueos que la contabilización.
                $wallets = Wallet::query()->where('user_id', $userId)
                    ->whereIn('id', [$data['source_wallet_id'], $data['target_wallet_id']])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach (['source_wallet_id', 'target_wallet_id'] as $field) {
                    $wallet = $wallets->get($data[$field]);
                    if ($wallet === null || ! $wallet->is_active) {
                        throw new WalletNotUsable($field);
                    }
                    if ($wallet->currency !== $data['currency']) {
                        throw new CurrencyMismatch($field);
                    }
                }
                $date = $requestedAt->setTimezone(UserPreference::forUser($userId)->timezone)->startOfDay()->utc();
                $transaction = $this->post->execute($userId, [
                    'kind' => Transaction::KIND_TRANSFER,
                    'concept' => self::concept($data),
                    'amount_minor' => $data['amount_minor'], 'occurred_at' => $date->toISOString(),
                    'entries' => [
                        ['wallet_id' => $data['source_wallet_id'], 'amount_minor' => -$data['amount_minor']],
                        ['wallet_id' => $data['target_wallet_id'], 'amount_minor' => $data['amount_minor']],
                    ],
                ], 'automation');
            } catch (TransactionRejected $exception) {
                $reason = $exception->getMessage();
            }
            $penalty = PenaltyTransaction::query()->create([
                'penalty_id' => $data['penalty_id'], 'user_id' => $userId,
                'transaction_id' => $transaction?->id, 'status' => $transaction === null ? 'rejected' : 'posted',
                'rejection_reason' => $reason,
            ]);
            $this->events->publish($penalty);
        });
    }

    /**
     * El concepto de la multa del worker antiguo de ZenithFit, con el día del plan incumplido. Sin ese día
     * (un evento antiguo), la semana y el número de la multa.
     *
     * @param  array{week_start: string, unit: int, missed_date?: string|null}  $data
     */
    public static function concept(array $data): string
    {
        $day = $data['missed_date'] ?? null;

        return is_string($day) && $day !== ''
            ? "Multa ZenithFit: Entrenamiento no realizado ({$day})"
            : 'Multa ZenithFit: Entrenamiento no realizado (semana del '.CarbonImmutable::parse($data['week_start'])->format('d/m/Y').", n.º {$data['unit']})";
    }
}
