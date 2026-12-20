<?php

namespace Flowt\Transactions\Actions;

use Flowt\Categories\Models\Category;
use Flowt\Transactions\Exceptions\InvalidDistribution;
use Flowt\Transactions\Exceptions\NoWalletAvailable;
use Flowt\Transactions\Exceptions\TransferOverflowToSource;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Accounts\Models\UserPreference;

/**
 * Decide a qué carteras va un movimiento cuando el usuario no lo indica, con las mismas reglas
 * que la aplicación Flowt actual (`distributeIncome`, `fallbackHucha` y `expenseHucha` de su dominio):
 *
 * - Un ingreso se reparte: aportaciones fijas, extras de nómina, porcentajes y resto a la
 *   cartera de tipo "resto" (o, si no hay, a la principal, o a la primera).
 * - Una cartera con tope en su objetivo solo recibe lo que le cabe; la de suscripciones recibe su
 *   aportación fija aunque supere el tope.
 * - Un gasto va a la cartera principal (o, si no hay, a la de "resto", o a la primera).
 * - Las carteras de metálico y las archivadas no participan.
 *
 * - Cada parte devuelve primero la deuda a una prestamista activa, sin encadenar devoluciones.
 *   Si la deudora tiene cuota (préstamo a plazos), solo una nómina devuelve, y como mucho la cuota;
 *   cualquier otro ingreso le llega entero.
 *
 * Debe llamarse dentro de la transacción que contabiliza el movimiento: bloquea las carteras de la
 * cuenta para que el tope se calcule con saldos que nadie más puede cambiar a la vez.
 */
class AllocateAutomatically
{
    public function __construct(private WalletBalances $balances, private WalletDebts $debts) {}

    /**
     * Asientos positivos que suman el importe, devoluciones y extras aplicadas.
     */
    public function income(string $userId, int $amountMinor, ?string $occurredAt = null, ?string $categoryId = null, string $concept = ''): IncomeAllocation
    {
        $wallets = $this->candidates($userId, config('flowt.currencies')[0]);
        if ($wallets->sum(fn (Wallet $wallet): int => $wallet->allocation_type === 'percentage' ? (int) $wallet->allocation_basis_points : 0) > 10_000) {
            throw new InvalidDistribution;
        }

        $balances = $this->balances->forUser($userId);
        $debts = $this->debts->forUser($userId);
        // La prestamista puede ser de metálico, aunque no participe en el reparto ordinario.
        $lenders = Wallet::query()->where('user_id', $userId)->where('is_active', true)->get()->keyBy('id');
        $month = $this->salaryMonth($userId, $occurredAt, $categoryId, $concept);
        $applied = $month === null ? [] : DB::table('flowt_wallet_extra_applications as a')
            ->join('flowt_transactions as t', 't.id', '=', 'a.transaction_id')
            ->where('a.user_id', $userId)->where('t.user_id', $userId)
            ->where('a.month', $month)->where('t.status', 'posted')->pluck('a.wallet_id')->all();
        $repayments = [];
        $extras = [];
        /** @var array<string, int> $shares */
        $shares = [];
        $remaining = $amountMinor;

        foreach (['fixed', 'extra', 'percentage'] as $kind) {
            foreach ($wallets as $wallet) {
                if ($remaining <= 0) {
                    continue;
                }
                if ($kind === 'extra') {
                    if ($month === null || ! in_array((int) substr($month, 5, 2), $wallet->extra_allocation_months ?? [], true)
                        || in_array($wallet->id, $applied, true)) {
                        continue;
                    }
                    $planned = (int) $wallet->extra_allocation_minor;
                } else {
                    if ($wallet->allocation_type !== $kind) {
                        continue;
                    }
                    $planned = $kind === 'fixed'
                        ? (int) $wallet->fixed_allocation_minor
                        : self::percentOf($amountMinor, (int) $wallet->allocation_basis_points);
                }
                // La cartera de suscripciones recibe su aportación fija completa aunque supere su objetivo.
                if (! ($kind === 'fixed' && $wallet->wallet_type === 'subscriptions')) {
                    $room = $this->room($wallet, WalletBalances::sum([$balances[$wallet->id] ?? 0, $shares[$wallet->id] ?? 0]));
                    if ($room !== null) {
                        $planned = min($planned, $room);
                    }
                }
                $share = min(max($planned, 0), $remaining);
                if ($share > 0) {
                    $this->give($wallet, $share, $month !== null, $lenders, $debts, $shares, $repayments);
                    $remaining -= $share;
                    if ($kind === 'extra') {
                        $extras[] = ['wallet_id' => $wallet->id, 'month' => $month];
                    }
                }
            }
        }

        if ($remaining > 0) {
            $fallback = $this->pick($wallets, ['remainder', 'primary']);
            $this->give($fallback, $remaining, $month !== null, $lenders, $debts, $shares, $repayments);
        }

        $entries = [];
        foreach ($shares as $walletId => $share) {
            $entries[] = ['wallet_id' => $walletId, 'amount_minor' => $share, 'wallet_field' => 'wallet_id'];
        }

        return new IncomeAllocation($entries, array_values($repayments), $extras);
    }

    /**
     * @param  Collection<string, Wallet>  $lenders
     * @param  array<string, array{lender_wallet_id: string, lender_wallet_name: string, outstanding_minor: int}>  $debts
     * @param  array<string, int>  $shares
     * @param  array<string, array{borrower_wallet_id: string, lender_wallet_id: string, amount_minor: int}>  $repayments
     */
    private function give(Wallet $wallet, int $share, bool $salary, Collection $lenders, array &$debts, array &$shares, array &$repayments): void
    {
        $debt = $debts[$wallet->id] ?? null;
        $lender = $debt === null ? null : $lenders->get($debt['lender_wallet_id']);
        $allowance = $this->repaymentAllowance($wallet, $salary, $repayments[$wallet->id]['amount_minor'] ?? 0);
        if ($debt !== null && $debt['outstanding_minor'] > 0 && $allowance > 0 && $lender !== null && $lender->currency === $wallet->currency) {
            $returned = min($share, $debt['outstanding_minor'], $allowance);
            $shares[$lender->id] = WalletBalances::sum([$shares[$lender->id] ?? 0, $returned]);
            $debts[$wallet->id]['outstanding_minor'] -= $returned;
            $repayments[$wallet->id] = [
                'borrower_wallet_id' => $wallet->id, 'lender_wallet_id' => $lender->id,
                'amount_minor' => WalletBalances::sum([$repayments[$wallet->id]['amount_minor'] ?? 0, $returned]),
            ];
            $share -= $returned;
        }
        if ($share > 0) {
            $shares[$wallet->id] = WalletBalances::sum([$shares[$wallet->id] ?? 0, $share]);
        }
    }

    /**
     * Lo que aún puede devolver la cartera con este ingreso. Sin cuota no hay límite; con cuota, solo una
     * nómina devuelve, y como mucho la cuota menos lo ya devuelto en este mismo ingreso.
     */
    private function repaymentAllowance(Wallet $wallet, bool $salary, int $alreadyReturned): int
    {
        $installment = (int) $wallet->debt_installment_minor;
        if ($installment <= 0) {
            return PHP_INT_MAX;
        }

        return $salary ? max(0, $installment - $alreadyReturned) : 0;
    }

    private function salaryMonth(string $userId, ?string $occurredAt, ?string $categoryId, string $concept): ?string
    {
        $salary = $categoryId !== null
            ? Category::query()->visibleTo($userId)->whereKey($categoryId)->whereNull('user_id')->where('code', 'nomina')->exists()
            : preg_match('/(?<![\p{L}\p{N}_])(?:nomina|salario|sueldo)(?![\p{L}\p{N}_])/u', Str::lower(Str::ascii($concept))) === 1;
        if (! $salary) {
            return null;
        }

        return ($occurredAt === null ? now()->utc() : Carbon::parse($occurredAt))
            ->setTimezone(UserPreference::forUser($userId)->timezone)->format('Y-m');
    }

    /**
     * @return list<array{wallet_id: string, amount_minor: int, wallet_field: string}> Un asiento negativo en la cartera por defecto.
     */
    public function expense(string $userId, int $amountMinor): array
    {
        $wallet = $this->pick($this->candidates($userId, config('flowt.currencies')[0]), ['primary', 'remainder']);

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
     * Traspaso a una cartera con tope en su objetivo, como cappedWalletCredit de Flowt: la destino recibe lo que le cabe
     * y el excedente va a la cartera de resto (o la principal), también hasta su tope. Lo que no cabe en ninguna se queda
     * en el origen, así que el importe del traspaso puede bajar. Sin tope, los asientos no cambian.
     *
     * @param  list<array{wallet_id: string, amount_minor: int, wallet_field: string}>  $entries  Salida del origen y entrada en la destino.
     * @return list<array{wallet_id: string, amount_minor: int, wallet_field: string}>
     */
    public function transfer(string $userId, array $entries): array
    {
        if (count($entries) !== 2 || $entries[0]['amount_minor'] >= 0 || $entries[1]['amount_minor'] <= 0) {
            return $entries;
        }
        [$from, $to] = $entries;
        Wallet::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();
        $target = Wallet::query()->where('user_id', $userId)->whereKey($to['wallet_id'])->where('is_active', true)->first();
        if ($target === null) {
            return $entries;
        }
        $balances = $this->balances->forUser($userId);
        $amount = $to['amount_minor'];
        $room = $this->room($target, $balances[$target->id] ?? 0);
        if ($room === null || $room >= $amount) {
            return $entries;
        }
        /** @var array<string, int> $credits */
        $credits = [$target->id => $room];
        $overflow = $amount - $room;
        $rest = $this->pick($this->candidates($userId, $target->currency), ['remainder', 'primary']);
        if ($rest->id === strtolower($from['wallet_id'])) {
            throw new TransferOverflowToSource;
        }
        $restRoom = $this->room($rest, WalletBalances::sum([$balances[$rest->id] ?? 0, $credits[$rest->id] ?? 0]));
        $credits[$rest->id] = ($credits[$rest->id] ?? 0) + min($overflow, $restRoom ?? $overflow);
        $credits = array_filter($credits, fn (int $credit): bool => $credit > 0);
        $moved = array_sum($credits);
        if ($moved === 0) {
            throw new TransferOverflowToSource('La cartera destino y la de resto están llenas: no cabe nada del traspaso.');
        }
        $result = [['wallet_id' => $from['wallet_id'], 'amount_minor' => -$moved, 'wallet_field' => $from['wallet_field']]];
        foreach ($credits as $walletId => $credit) {
            $result[] = ['wallet_id' => $walletId, 'amount_minor' => $credit, 'wallet_field' => $to['wallet_field']];
        }

        return $result;
    }

    /**
     * Reparto simple de Flowt (`distributeIncome` con plain): aportaciones fijas, porcentajes y resto, sin extras,
     * topes ni devoluciones. Se usa al cerrar una cartera para repartir su saldo entre las demás.
     *
     * @return array<string, int> Importe por cartera.
     */
    public function plain(string $userId, int $amountMinor, string $excludeWalletId, string $currency): array
    {
        $wallets = $this->candidates($userId, $currency)->reject(fn (Wallet $wallet): bool => $wallet->id === $excludeWalletId)->values();
        if ($wallets->isEmpty()) {
            throw new NoWalletAvailable;
        }
        $shares = [];
        $remaining = $amountMinor;
        foreach (['fixed', 'percentage'] as $kind) {
            foreach ($wallets as $wallet) {
                if ($remaining <= 0 || $wallet->allocation_type !== $kind) {
                    continue;
                }
                $planned = $kind === 'fixed' ? (int) $wallet->fixed_allocation_minor : self::percentOf($amountMinor, (int) $wallet->allocation_basis_points);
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

        return $shares;
    }

    /**
     * Carteras activas de la divisa que pueden recibir un movimiento automático, en el orden del usuario y bloqueadas.
     *
     * @return Collection<int, Wallet>
     */
    private function candidates(string $userId, string $currency): Collection
    {
        // Bloqueo en orden ascendente de id, el mismo que usa PostTransaction, para no provocar interbloqueos.
        Wallet::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();

        $wallets = Wallet::query()->where('user_id', $userId)->where('is_active', true)
            ->where('currency', $currency)->where('wallet_type', '!=', 'cash')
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
