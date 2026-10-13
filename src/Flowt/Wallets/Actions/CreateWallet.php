<?php

namespace Flowt\Wallets\Actions;

use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class CreateWallet
{
    public function __construct(private WalletMutation $mutation, private RecordAuditEntry $audit) {}

    /** @param array<string, mixed> $attributes */
    public function execute(User $user, array $attributes): Wallet
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $attributes): Wallet {
            /** @var Collection<int, Wallet> $wallets */
            if ($wallets->count() >= config('flowt.max_wallets')) {
                throw WalletException::field('name', 'Se ha alcanzado el límite de carteras.');
            }
            $wallet = new Wallet([
                'currency' => config('flowt.currencies')[0], ...$attributes,
                // Al final de las activas: una cartera archivada no deja huecos en el orden.
                'user_id' => $user->id, 'sort_order' => ($wallets->where('is_active', true)->max('sort_order') ?? -1) + 1,
            ]);
            $this->mutation->validate($wallet, $wallets);
            $wallet->save();
            $this->audit->execute('flowt.wallet.created', $user, $wallet);

            return $wallet;
        });
    }
}
