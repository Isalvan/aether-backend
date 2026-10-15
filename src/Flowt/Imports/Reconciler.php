<?php

namespace Flowt\Imports;

use Flowt\Transactions\Actions\PostTransaction;
use Flowt\Wallets\WalletBalances;
use Flowt\Wallets\WalletDebts;

class Reconciler
{
    public function __construct(private WalletBalances $balances, private WalletDebts $debts, private PostTransaction $post) {}

    public function execute(ImportContext $context, bool $adjust): void
    {
        $balances = $this->balances->forUser($context->user->id);
        $debts = $this->debts->forUser($context->user->id);
        foreach ($context->wallets as $id => $wallet) {
            $document = $context->documents['huchas'][$id];
            $source = $this->amount($context, $id, $document['saldo_acumulado'] ?? null);
            $sourceDebt = $this->amount($context, $id, $document['deuda_pendiente'] ?? 0);
            $balance = $balances[$wallet->id] ?? 0;
            $before = $source === null ? null : WalletBalances::sum([$source, -$balance]);
            if ($adjust && $before !== null && $before !== 0) {
                try {
                    if (abs($before) > config('flowt.max_amount_minor')) {
                        throw new ImportSkipped('ajuste_fuera_de_rango');
                    }
                    $transaction = $this->post->execute($context->user->id, ['kind' => 'adjustment', 'amount_minor' => abs($before),
                        'concept' => 'Ajuste de conciliación de la importación', 'occurred_at' => SourceValue::date($context->export['exported_at']),
                        'entries' => [['wallet_id' => $wallet->id, 'amount_minor' => $before]]], 'migration', historicalImport: true);
                    $context->remember('balance_adjustments', $id, ['balance_minor' => $source], $transaction);
                    $balance = $this->balances->forWallet($context->user->id, $wallet->id);
                    $context->report->incident('ajuste_conciliacion_registrado', $id);
                } catch (ImportSkipped $exception) {
                    $context->report->incident($exception->getMessage(), $id);
                }
            }
            $debt = $debts[$wallet->id]['outstanding_minor'] ?? 0;
            $lender = $debts[$wallet->id]['lender_wallet_id'] ?? null;
            $sourceLender = $document['deuda_con'] ?? null;
            $expectedLender = $sourceDebt !== null && $sourceDebt > 0 && is_string($sourceLender) ? ($context->wallets[$sourceLender]->id ?? null) : null;
            $debtDifference = $sourceDebt === null ? null : WalletBalances::sum([$sourceDebt, -$debt]);
            if ($sourceDebt > 0 && ($expectedLender === null || $expectedLender !== $lender)) {
                $debtDifference = null;
                $context->report->incident('deuda_prestamista_no_conciliada', $id);
            }
            $context->report->reconciliation[] = ['source_id' => $id, 'name' => $wallet->name, 'currency' => $wallet->currency,
                'source_balance_minor' => $source, 'reconstructed_balance_minor' => $balance,
                'difference_before_adjustment_minor' => $before, 'difference_minor' => $source === null ? null : WalletBalances::sum([$source, -$balance]),
                'source_debt_minor' => $sourceDebt, 'reconstructed_debt_minor' => $debt, 'debt_difference_minor' => $debtDifference];
        }
        foreach ($context->documents['huchas'] as $id => $document) {
            if (isset($context->wallets[$id])) {
                continue;
            }
            // Una cartera omitida tampoco queda certificada como conciliada.
            $context->report->incident('cartera_no_conciliable', $id);
            $context->report->reconciliation[] = ['source_id' => $document['id'],
                'name' => is_string($document['nombre'] ?? null) ? $document['nombre'] : '[sin nombre válido]',
                'currency' => $context->baseCurrency(), 'source_balance_minor' => $this->amount($context, $id, $document['saldo_acumulado'] ?? null),
                'reconstructed_balance_minor' => null, 'difference_before_adjustment_minor' => null, 'difference_minor' => null,
                'source_debt_minor' => $this->amount($context, $id, $document['deuda_pendiente'] ?? 0),
                'reconstructed_debt_minor' => null, 'debt_difference_minor' => null];
        }
    }

    private function amount(ImportContext $context, string $id, mixed $value): ?int
    {
        try {
            return SourceValue::minor($value, $context->report, $id);
        } catch (ImportSkipped $exception) {
            $context->report->incident('conciliacion_'.$exception->getMessage(), $id);

            return null;
        }
    }
}
