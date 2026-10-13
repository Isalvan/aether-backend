<?php

namespace Flowt\Wallets\Actions;

use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class UpdateWallet
{
    public function __construct(private WalletMutation $mutation, private RecordAuditEntry $audit, private WalletDebts $debts) {}

    /** @param array<string, mixed> $attributes */
    public function execute(User $user, string $id, array $attributes): Wallet
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $id, $attributes): Wallet {
            /** @var Collection<int, Wallet> $wallets */
            $wallet = $this->mutation->find($wallets, $id);
            if (isset($attributes['currency']) && $attributes['currency'] !== $wallet->currency) {
                throw WalletException::field('currency', 'No se puede cambiar la divisa de una cartera.');
            }
            $wasActive = $wallet->is_active;
            $wallet->fill($attributes);
            if (! $wallet->is_active && $this->debts->involves($user->id, $wallet->id)) {
                throw WalletException::field('is_active', 'Hay que saldar la deuda entre carteras antes de archivarla.');
            }
            $this->mutation->validate($wallet, $wallets);
            if (! $wasActive && $wallet->is_active) {
                $wallet->sort_order = ($wallets->max('sort_order') ?? -1) + 1;
            }
            $wallet->save();
            if ($wasActive !== $wallet->is_active) {
                $this->mutation->normalizeOrder($wallets);
                $this->audit->execute($wallet->is_active ? 'flowt.wallet.restored' : 'flowt.wallet.archived', $user, $wallet);
            }

            return $wallet;
        });
    }
}
