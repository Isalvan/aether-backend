<?php

namespace Flowt\Transactions\Actions;

use Flowt\Subscriptions\TransactionSubscription;
use Flowt\Transactions\Exceptions\CurrencyMismatch;
use Flowt\Transactions\Exceptions\EntriesDoNotBalance;
use Flowt\Transactions\Exceptions\WalletNotUsable;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\TaxKind;
use Flowt\Transactions\TransactionChanges;
use Flowt\Transactions\TransactionFinancialAccount;
use Flowt\Wallets\Models\Wallet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PostTransaction
{
    public function __construct(private ValidateTransactionCategory $category) {}

    /**
     * Datos validados en forma; los asientos ya llevan signo. Sin dependencia HTTP.
     * wallet_field solo permite atribuir un rechazo al campo original del consumidor.
     * historicalImport, solo para source=migration, admite carteras archivadas,
     * ajustes explícitos y diferencias negativas en repartos de ingreso registrados.
     * Conserva la validación de propiedad, divisa y balance.
     *
     * walletReconciliation, solo manual, admite un ajuste de un único asiento cuyo
     * valor absoluto es el importe. No habilita ajustes en el alta HTTP general.
     *
     * @param  array{kind: string, concept: string, amount_minor: int, occurred_at?: string, category_id?: string|null, subscription_id?: string|null, financial_account_id?: string|null, notes?: string|null, suggested_tax_kind?: string|null, tax_reviewed_at?: string|null, is_internal?: bool, suggested_category_id?: string|null, suggested_category_confidence?: string|null, entries: list<array{wallet_id: string, amount_minor: int, wallet_field?: string}>}  $data
     */
    public function execute(string $userId, array $data, string $source = Transaction::SOURCE_MANUAL, bool $historicalImport = false, bool $walletReconciliation = false): Transaction
    {
        $historicalImport = $historicalImport && $source === 'migration';
        $walletReconciliation = $walletReconciliation && $source === Transaction::SOURCE_MANUAL && $data['kind'] === Transaction::KIND_ADJUSTMENT;

        return DB::transaction(function () use ($userId, $data, $source, $historicalImport, $walletReconciliation): Transaction {
            $subscriptionId = TransactionSubscription::validate($userId, $data['kind'], $data['subscription_id'] ?? null);
            $entries = $data['entries'];
            $ids = array_map(fn (array $entry): string => strtolower($entry['wallet_id']), $entries);
            // El límite de 20 asientos indicados a mano lo aplica la validación HTTP. Aquí el tope es el número
            // de carteras de una cuenta: un reparto automático puede tocar muchas, más las prestamistas a las que devuelve.
            if (count($ids) < 1 || (! $historicalImport && count($ids) > (int) config('flowt.max_wallets')) || count(array_unique($ids)) !== count($ids)) {
                throw new EntriesDoNotBalance;
            }
            sort($ids, SORT_STRING);

            // Una única consulta ordenada: A→B y B→A adquieren exactamente el mismo orden.
            $wallets = Wallet::query()->where('user_id', $userId)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $currency = null;
            foreach ($entries as $index => $entry) {
                $field = $entry['wallet_field'] ?? "entries.{$index}.wallet_id";
                $wallet = $wallets->get(strtolower($entry['wallet_id']));
                if ($wallet === null || (! $wallet->is_active && ! $historicalImport)) {
                    throw new WalletNotUsable($field);
                }
                if ($currency !== null && $currency !== $wallet->currency) {
                    throw new CurrencyMismatch($field);
                }
                $currency = $wallet->currency;
            }

            $this->category->execute($userId, $data['kind'], $data['category_id'] ?? null);
            // El reparto automático ya bloqueó carteras: mantener carteras antes de banco
            // también en movimientos explícitos evita invertir ese orden de bloqueo.
            $financialAccountId = TransactionFinancialAccount::validate($userId, $data['financial_account_id'] ?? null);
            $this->assertBalanced($data['kind'], $data['amount_minor'], array_column($entries, 'amount_minor'), $historicalImport, $walletReconciliation);

            $transaction = Transaction::query()->create([
                'user_id' => $userId, 'kind' => $data['kind'], 'status' => Transaction::STATUS_POSTED,
                'concept' => $data['concept'], 'amount_minor' => $data['amount_minor'], 'currency' => $currency,
                'occurred_at' => isset($data['occurred_at']) ? Carbon::parse($data['occurred_at'])->utc() : now()->utc(),
                'category_id' => $data['category_id'] ?? null, 'notes' => $data['notes'] ?? null,
                'subscription_id' => $subscriptionId,
                'financial_account_id' => $financialAccountId,
                'suggested_tax_kind' => TaxKind::tryFrom($data['suggested_tax_kind'] ?? '')?->value,
                'tax_reviewed_at' => isset($data['tax_reviewed_at']) ? Carbon::parse($data['tax_reviewed_at'])->utc() : null,
                'is_internal' => in_array($data['kind'], [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE], true) && (bool) ($data['is_internal'] ?? false),
                'suggested_category_id' => isset($data['suggested_category_id'], $data['suggested_category_confidence']) ? $data['suggested_category_id'] : null,
                'suggested_category_confidence' => isset($data['suggested_category_id'], $data['suggested_category_confidence']) ? $data['suggested_category_confidence'] : null,
                'source' => $source, 'posted_at' => now()->utc(),
            ]);
            foreach ($entries as $entry) {
                $transaction->entries()->create([
                    'user_id' => $userId, 'wallet_id' => strtolower($entry['wallet_id']), 'amount_minor' => $entry['amount_minor'],
                ]);
            }

            // Verificar los asientos efectivamente persistidos antes de confirmar.
            $this->assertBalanced(
                $transaction->kind,
                $transaction->amount_minor,
                array_values($transaction->entries()->pluck('amount_minor')->map(fn (mixed $amount): int => (int) $amount)->all()),
                $historicalImport,
                $walletReconciliation,
            );

            app(TransactionChanges::class)->execute($transaction, 'created');

            return $transaction->load(['entries.wallet', 'category', 'subscription', 'financialAccount']);
        });
    }

    /** @param list<mixed> $amounts */
    private function assertBalanced(string $kind, int $amount, array $amounts, bool $historicalImport = false, bool $walletReconciliation = false): void
    {
        $maximum = (int) config('flowt.max_amount_minor');
        if ($amount < 1 || $amount > $maximum) {
            throw new EntriesDoNotBalance('amount_minor');
        }

        $sum = 0;
        foreach ($amounts as $entry) {
            if (! is_int($entry) || $entry === 0 || $entry < -$maximum || $entry > $maximum
                || ($kind === Transaction::KIND_INCOME && $entry < 0 && ! $historicalImport)
                || ($kind === Transaction::KIND_EXPENSE && $entry > 0)
                || ($entry > 0 && $sum > PHP_INT_MAX - $entry)
                || ($entry < 0 && $sum < PHP_INT_MIN - $entry)) {
                throw new EntriesDoNotBalance;
            }
            $sum += $entry;
        }

        $expected = match ($kind) {
            Transaction::KIND_INCOME => $amount,
            Transaction::KIND_EXPENSE => -$amount,
            Transaction::KIND_TRANSFER => 0,
            Transaction::KIND_ADJUSTMENT => ($historicalImport || $walletReconciliation) && count($amounts) === 1 ? $amounts[0] : throw new EntriesDoNotBalance('kind'),
            default => throw new EntriesDoNotBalance('kind'),
        };
        if ($sum !== $expected || ($kind === Transaction::KIND_TRANSFER && count($amounts) < 2)) {
            throw new EntriesDoNotBalance;
        }
        if ($kind === Transaction::KIND_ADJUSTMENT && abs($sum) !== $amount) {
            throw new EntriesDoNotBalance;
        }
        // En una transferencia la suma es cero por definición: además, lo que entra debe ser el importe de cabecera.
        if ($kind === Transaction::KIND_TRANSFER && array_sum(array_filter($amounts, fn (int $entry): bool => $entry > 0)) !== $amount) {
            throw new EntriesDoNotBalance;
        }
    }
}
