<?php

namespace Flowt\Wallets;

use Flowt\Contracts\WalletDirectory;
use Flowt\Wallets\Models\Wallet;

class EloquentWalletDirectory implements WalletDirectory
{
    public function findForUser(string $userId, string $walletId): ?array
    {
        $wallet = Wallet::query()->where('user_id', $userId)->whereKey($walletId)->first();

        return $wallet === null ? null : ['is_active' => $wallet->is_active, 'currency' => $wallet->currency];
    }
}
