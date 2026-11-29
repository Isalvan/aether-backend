<?php

namespace Flowt\Wallets\Actions;

use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class CreateWallet
{
    public function __construct(private WalletMutation $mutation, private RecordAuditEntry $audit) {}

    /**
     * historicalImport conserva el orden de origen y admite el volumen histórico.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function execute(User $user, array $attributes, bool $historicalImport = false): Wallet
    {
        return $this->mutation->execute($user, function (Collection $wallets) use ($user, $attributes, $historicalImport): Wallet {
            /** @var Collection<int, Wallet> $wallets */
            if (! $historicalImport && $wallets->count() >= config('flowt.max_wallets')) {
                throw WalletException::field('name', 'Se ha alcanzado el límite de carteras.');
            }
            $wallet = new Wallet([
                'currency' => config('flowt.currencies')[0], ...$attributes,
                // Al final de las activas: una cartera archivada no deja huecos en el orden.
                'user_id' => $user->id, 'sort_order' => $historicalImport ? ($attributes['sort_order'] ?? 0) : ($wallets->where('is_active', true)->max('sort_order') ?? -1) + 1,
            ]);
            if (! $historicalImport) {
                $this->mutation->takeOverUniqueRoles($wallet, $wallets);
            }
            $this->mutation->validate($wallet, $wallets);
            $wallet->save();
            $this->audit->execute('flowt.wallet.created', $user, $wallet);

            app(NotifyChange::class)->execute($user->id, 'flowt', 'wallets', 'created', [$wallet->id]);

            return $wallet;
        });
    }
}
