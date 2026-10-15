<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\WalletDebtEntry;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;
use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

class DebtImporter
{
    public function __construct(private VoidTransaction $void, private WalletDebts $debts) {}

    public function execute(ImportContext $context): void
    {
        foreach ($context->wallets as $id => $wallet) {
            $document = $context->documents['huchas'][$id];
            try {
                // Una hucha sin el campo no tiene deuda: la aplicación de origen lo lee como `deuda_pendiente || 0`.
                $wanted = SourceValue::minor($document['deuda_pendiente'] ?? 0, $context->report, $id);
                if ($wanted < 0) {
                    throw new ImportSkipped('deuda_origen_invalida');
                }
                $lender = $wanted > 0 ? $context->wallet($document['deuda_con'] ?? null) : null;
                if ($lender?->id === $wallet->id) {
                    throw new ImportSkipped('deuda_prestamista_invalida');
                }
                $pairs = $this->pairs($context, $wallet->id);
                $desired = $lender === null ? [] : [$lender->id => $wanted];
                $delta = $this->delta($pairs, $desired);
                if ($delta === []) {
                    continue;
                }
                // Eliminar solo el efecto de la apertura anterior del importador. Nunca se
                // reescriben apuntes ni se anulan devoluciones para cuadrar la deuda.
                $mapping = $context->mapping('debt_openings', $id);
                if ($mapping !== null) {
                    $this->void->execute($context->user, $mapping->getAttribute('target_id'), deferDebtValidation: true);
                    $delta = $this->delta($this->pairs($context, $wallet->id), $desired);
                }
                if ($delta === []) {
                    continue;
                }
                // Única excepción a PostTransaction: apertura de deuda sin efecto en saldo.
                $transaction = Transaction::query()->create(['user_id' => $context->user->id,
                    'kind' => 'adjustment', 'status' => 'posted', 'amount_minor' => 0, 'currency' => $wallet->currency,
                    'concept' => 'Deuda importada de la aplicación anterior', 'source' => 'migration',
                    'occurred_at' => SourceValue::date($context->export['exported_at']), 'posted_at' => now()->utc()]);
                foreach ($delta as $lenderId => $amount) {
                    WalletDebtEntry::query()->create(['user_id' => $context->user->id, 'transaction_id' => $transaction->id,
                        'borrower_wallet_id' => $wallet->id, 'lender_wallet_id' => $lenderId, 'amount_minor' => $amount]);
                }
                $context->remember('debt_openings', $id, ['debt_minor' => $wanted, 'lender' => $lender?->id], $transaction);
                $context->report->incident('deuda_apertura_registrada', $id);
            } catch (ImportSkipped $exception) {
                $context->report->incident($exception->getMessage(), $id);
            }
        }
        // La acción de anulación difiere estos controles durante la reconstrucción.
        // Cualquier fallo real revierte la ejecución completa.
        foreach ($this->debts->forUser($context->user->id) as $debt) {
            if ($debt['outstanding_minor'] < 0) {
                throw new LogicException('La importación dejaría una deuda negativa; se ha revertido.');
            }
        }
    }

    private function pairs(ImportContext $context, string $borrowerId): array
    {
        return DB::table('flowt_wallet_debt_entries as d')->join('flowt_transactions as t', 't.id', '=', 'd.transaction_id')
            ->where('d.user_id', $context->user->id)->where('t.user_id', $context->user->id)->where('t.status', 'posted')
            ->where('d.borrower_wallet_id', $borrowerId)->groupBy('d.lender_wallet_id')
            ->selectRaw('d.lender_wallet_id, SUM(d.amount_minor)::text AS amount')
            ->pluck('amount', 'lender_wallet_id')->map(function (mixed $amount): int {
                if (preg_match('/^-?\d{1,18}$/D', (string) $amount) !== 1) {
                    throw new OverflowException('La deuda supera el rango entero exacto.');
                }

                return (int) $amount;
            })->all();
    }

    private function delta(array $current, array $desired): array
    {
        $delta = [];
        foreach (array_unique([...array_keys($current), ...array_keys($desired)]) as $id) {
            $amount = WalletBalances::sum([$desired[$id] ?? 0, -($current[$id] ?? 0)]);
            if ($amount !== 0) {
                $delta[$id] = $amount;
            }
        }

        return $delta;
    }
}
