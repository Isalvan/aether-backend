<?php

namespace Flowt\Wallets;

use Flowt\Contracts\WalletDirectory;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;

class EloquentWalletDirectory implements WalletDirectory
{
    public function findForUser(string $userId, string $walletId): ?array
    {
        $wallet = Wallet::query()->where('user_id', $userId)->whereKey($walletId)->first();

        return $wallet === null ? null : ['is_active' => $wallet->is_active, 'currency' => $wallet->currency];
    }

    public function legacyPenaltyWallets(string $userId): ?array
    {
        // El worker movía el dinero con un traspaso (importado como transfer) o con dos movimientos sueltos.
        $latest = Transaction::query()->where('user_id', $userId)->where('status', Transaction::STATUS_POSTED)
            ->where('concept', 'like', 'Multa ZenithFit%')->orderByDesc('occurred_at')->orderByDesc('id')->limit(2)->with('entries')->get();
        $entries = $latest->first()?->kind === Transaction::KIND_TRANSFER ? $latest->first()->entries : $latest->flatMap->entries;
        $source = $entries->first(fn ($entry): bool => $entry->amount_minor < 0);
        $target = $entries->first(fn ($entry): bool => $entry->amount_minor > 0);
        if ($source === null || $target === null || $source->wallet_id === $target->wallet_id || -$source->amount_minor !== $target->amount_minor) {
            return null;
        }
        $wallet = Wallet::query()->where('user_id', $userId)->whereKey($source->wallet_id)->first();

        return $wallet === null ? null : ['source_wallet_id' => $source->wallet_id, 'target_wallet_id' => $target->wallet_id,
            'amount_minor' => $target->amount_minor, 'currency' => $wallet->currency];
    }
}
