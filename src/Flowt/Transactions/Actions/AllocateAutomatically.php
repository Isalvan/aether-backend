<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Exceptions\InvalidDistribution;
use Flowt\Transactions\Exceptions\NoWalletAvailable;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Eloquent\Collection;

/**
 * Decide a qué carteras va un movimiento cuando el usuario no lo indica, con las mismas reglas
 * que la aplicación Flowt actual (`distributeIncome`, `fallbackHucha` y `expenseHucha` de su dominio):
 *
 * - Un ingreso se reparte: primero las aportaciones fijas, después los porcentajes y el resto a la
 *   cartera de tipo "resto" (o, si no hay, a la principal, o a la primera).
 * - Una cartera con tope en su objetivo solo recibe lo que le cabe; la de suscripciones recibe su
 *   aportación fija aunque supere el tope.
 * - Un gasto va a la cartera principal (o, si no hay, a la de "resto", o a la primera).
 * - Las carteras de metálico y las archivadas no participan.
 *
 * Todavía no se aplican la devolución de deudas entre carteras ni las aportaciones extra por meses,
 * que la aplicación actual sí tiene: llegarán con sus entregas.
 *
 * Debe llamarse dentro de la transacción que contabiliza el movimiento: bloquea las carteras de la
 * cuenta para que el tope se calcule con saldos que nadie más puede cambiar a la vez.
 */
class AllocateAutomatically
{
    public function __construct(private WalletBalances $balances) {}

    /**
     * @return list<array{wallet_id: string, amount_minor: int, wallet_field: string}> Asientos positivos que suman el importe.
     */
    public function income(string $userId, int $amountMinor): array
    {
        $wallets = $this->candidates($userId);
        if ($wallets->sum(fn (Wallet $wallet): int => $wallet->allocation_type === 'percentage' ? (int) $wallet->allocation_basis_points : 0) > 10_000) {
            throw new InvalidDistribution;
        }

        $balances = $this->balances->forUser($userId);
        /** @var array<string, int> $shares */
        $shares = [];
        $remaining = $amountMinor;

        foreach (['fixed', 'percentage'] as $kind) {
            foreach ($wallets as $wallet) {
                if ($remaining <= 0 || $wallet->allocation_type !== $kind) {
                    continue;
                }
                $planned = $kind === 'fixed'
                    ? (int) $wallet->fixed_allocation_minor
                    : self::percentOf($amountMinor, (int) $wallet->allocation_basis_points);
                // La cartera de suscripciones recibe su aportación fija completa aunque supere su objetivo.
                if (! ($kind === 'fixed' && $wallet->wallet_type === 'subscriptions')) {
                    $room = $this->room($wallet, ($balances[$wallet->id] ?? 0) + ($shares[$wallet->id] ?? 0));
                    if ($room !== null) {
                        $planned = min($planned, $room);
                    }
                }
                $share = min(max($planned, 0), $remaining);
                if ($share > 0) {
                    $shares[$wallet->id] = ($shares[$wallet->id] ?? 0) + $share;
                    $remaining -= $share;
                }
            }
        }

        if ($remaining > 0) {
            $fallback = $this->pick($wallets, ['remainder', 'primary']);
            $shares[$fallback->id] = ($shares[$fallback->id] ?? 0) + $remaining;
        }

        $entries = [];
        foreach ($shares as $walletId => $share) {
            $entries[] = ['wallet_id' => $walletId, 'amount_minor' => $share, 'wallet_field' => 'wallet_id'];
        }

        return $entries;
    }

    /**
     * @return list<array{wallet_id: string, amount_minor: int, wallet_field: string}> Un asiento negativo en la cartera por defecto.
     */
    public function expense(string $userId, int $amountMinor): array
    {
        $wallet = $this->pick($this->candidates($userId), ['primary', 'remainder']);

        return [['wallet_id' => $wallet->id, 'amount_minor' => -$amountMinor, 'wallet_field' => 'wallet_id']];
    }

    /**
     * Porcentaje de un importe con redondeo al alza en el medio céntimo, solo con enteros.
     * Los puntos básicos son centésimas de punto porcentual: 1250 = 12,50 %.
     */
    public static function percentOf(int $amountMinor, int $basisPoints): int
    {
        return intdiv($amountMinor * $basisPoints * 2 + 10_000, 20_000);
    }

    /**
     * Carteras activas que pueden recibir un movimiento automático, en el orden del usuario y bloqueadas.
     * Solo las de la divisa por defecto: un movimiento sin cartera no puede adivinar otra divisa.
     *
     * @return Collection<int, Wallet>
     */
    private function candidates(string $userId): Collection
    {
        // Bloqueo en orden ascendente de id, el mismo que usa PostTransaction, para no provocar interbloqueos.
        Wallet::query()->where('user_id', $userId)->where('is_active', true)->orderBy('id')->lockForUpdate()->get();

        $wallets = Wallet::query()->where('user_id', $userId)->where('is_active', true)
            ->where('currency', config('flowt.currencies')[0])->where('wallet_type', '!=', 'cash')
            ->orderBy('sort_order')->orderBy('id')->get();
        if ($wallets->isEmpty()) {
            throw new NoWalletAvailable;
        }

        return $wallets;
    }

    /** Hueco que queda bajo un objetivo con tope; null si la cartera no tiene tope. */
    private function room(Wallet $wallet, int $balanceWithPending): ?int
    {
        $goal = (int) $wallet->goal_amount_minor;

        return $wallet->cap_at_goal && $goal > 0 ? max(0, $goal - $balanceWithPending) : null;
    }

    /**
     * Primera cartera que cumple la primera preferencia que alguien cumpla; si ninguna, la primera de la lista.
     *
     * @param  Collection<int, Wallet>  $wallets
     * @param  list<string>  $preferences  'remainder' (aportación resto) o 'primary' (cartera principal).
     */
    private function pick(Collection $wallets, array $preferences): Wallet
    {
        foreach ($preferences as $preference) {
            $found = $wallets->first(fn (Wallet $wallet): bool => $preference === 'remainder'
                ? $wallet->allocation_type === 'remainder'
                : $wallet->wallet_type === 'primary');
            if ($found !== null) {
                return $found;
            }
        }

        /** @var Wallet */
        return $wallets->first();
    }
}
