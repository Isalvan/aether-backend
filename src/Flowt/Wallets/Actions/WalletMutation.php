<?php

namespace Flowt\Wallets\Actions;

use Closure;
use Flowt\Wallets\Exceptions\WalletException;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class WalletMutation
{
    /**
     * @template T
     *
     * @param  Closure(Collection<int, Wallet>): T  $change
     * @return T
     */
    public function execute(User $user, Closure $change): mixed
    {
        try {
            return DB::transaction(function () use ($user, $change) {
                // Orden canónico de Flowt cuando coinciden estos bloqueos: usuario,
                // carteras por id ascendente y movimientos existentes. NO KEY UPDATE
                // serializa incluso sin carteras y permite comprobar la FK (KEY SHARE).
                User::query()->whereKey($user->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
                $wallets = Wallet::query()->where('user_id', $user->id)->orderBy('id')->lockForUpdate()->get();

                return $change($wallets);
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505' &&
                (str_contains($exception->getMessage(), 'flowt_wallets_one_primary_index') ||
                    str_contains($exception->getMessage(), 'flowt_wallets_one_subscriptions_index'))) {
                throw WalletException::field('wallet_type', 'Ya existe una cartera activa de este tipo en la divisa.');
            }

            throw $exception;
        }
    }

    /** @param Collection<int, Wallet> $wallets */
    public function find(Collection $wallets, string $id): Wallet
    {
        return $wallets->firstWhere('id', $id)
            ?? throw new WalletException('Cartera no encontrada.', 404);
    }

    /**
     * `$historicalImport` permite una prestamista propia archivada en reglas históricas.
     *
     * @param  Collection<int, Wallet>  $wallets
     */
    public function validate(Wallet $wallet, Collection $wallets, bool $historicalImport = false): void
    {
        if ($wallet->top_up_source_wallet_id !== null) {
            $wallet->top_up_source_wallet_id = strtolower($wallet->top_up_source_wallet_id);
            $lender = $wallets->firstWhere('id', $wallet->top_up_source_wallet_id);
            if ($lender === null || $lender->id === $wallet->id || (! $lender->is_active && ! $historicalImport) || $lender->currency !== $wallet->currency) {
                throw WalletException::field('top_up_source_wallet_id', 'Elige otra cartera propia, activa y de la misma divisa.');
            }
        }
        $fixed = $wallet->fixed_allocation_minor;
        $points = $wallet->allocation_basis_points;
        if ($wallet->allocation_type === 'fixed' && $fixed === null) {
            throw WalletException::field('fixed_allocation_minor', 'La aportación fija requiere un importe.');
        }
        if ($wallet->allocation_type !== 'fixed' && $fixed !== null) {
            throw WalletException::field('fixed_allocation_minor', 'Este tipo de aportación no admite un importe fijo.');
        }
        if ($wallet->allocation_type === 'percentage' && $points === null) {
            throw WalletException::field('allocation_basis_points', 'La aportación porcentual requiere puntos básicos.');
        }
        if ($wallet->allocation_type !== 'percentage' && $points !== null) {
            throw WalletException::field('allocation_basis_points', 'Este tipo de aportación no admite puntos básicos.');
        }
        if ($wallet->is_active && in_array($wallet->wallet_type, Wallet::UNIQUE_TYPES, true) &&
            $wallets->contains(fn (Wallet $other): bool => $other->id !== $wallet->id && $other->is_active &&
                $other->currency === $wallet->currency && $other->wallet_type === $wallet->wallet_type)) {
            throw WalletException::field('wallet_type', 'Ya existe una cartera activa de este tipo en la divisa.');
        }
    }

    /**
     * Como Flowt al guardar una cartera: si pasa a ser la principal, la principal activa anterior de la divisa
     * vuelve a ser normal; si pasa a llevarse el resto, la anterior activa de la divisa pasa a aportación fija de 0.
     * Debe llamarse antes de guardar la cartera, en la misma transacción.
     *
     * @param  Collection<int, Wallet>  $wallets
     */
    public function takeOverUniqueRoles(Wallet $wallet, Collection $wallets): void
    {
        $changed = [];
        // Restaurar una principal archivada con el mismo tipo mantiene la comprobación de conflicto.
        if ($wallet->is_active && $wallet->wallet_type === 'primary' && $wallet->isDirty('wallet_type')) {
            foreach ($wallets as $other) {
                if ($other->id !== $wallet->id && $other->is_active && $other->wallet_type === 'primary' && $other->currency === $wallet->currency) {
                    $other->update(['wallet_type' => 'standard']);
                    $changed[] = $other->id;
                }
            }
        }
        if ($wallet->is_active && $wallet->allocation_type === 'remainder' && $wallet->isDirty(['allocation_type', 'is_active'])) {
            foreach ($wallets as $other) {
                if ($other->id !== $wallet->id && $other->is_active && $other->currency === $wallet->currency && $other->allocation_type === 'remainder') {
                    $other->update(['allocation_type' => 'fixed', 'fixed_allocation_minor' => 0, 'allocation_basis_points' => null]);
                    $changed[] = $other->id;
                }
            }
        }
        if ($changed !== []) {
            app(NotifyChange::class)->execute($wallet->user_id, 'flowt', 'wallets', 'updated', array_values(array_unique($changed)));
        }
    }

    /** @param Collection<int, Wallet> $wallets */
    public function normalizeOrder(Collection $wallets): void
    {
        $wallets->where('is_active', true)->sortBy([
            ['sort_order', 'asc'], ['created_at', 'asc'], ['id', 'asc'],
        ])->values()->each(function (Wallet $wallet, int $order): void {
            if ($wallet->sort_order !== $order) {
                $wallet->update(['sort_order' => $order]);
                app(NotifyChange::class)->execute($wallet->user_id, 'flowt', 'wallets', 'updated', [$wallet->id]);
            }
        });
    }
}
