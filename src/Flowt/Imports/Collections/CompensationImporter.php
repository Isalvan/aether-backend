<?php

namespace Flowt\Imports\Collections;

use Flowt\Imports\ImportContext;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\Models\MigrationIdMapping;
use Flowt\Imports\SourceValue;
use Flowt\Transactions\Actions\CompensateTransaction;
use Flowt\Transactions\Exceptions\CompensationRejected;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\TransactionCompensations;

class CompensationImporter
{
    public function __construct(private CompensateTransaction $compensate, private TransactionCompensations $totals) {}

    public function execute(ImportContext $context, bool $prune = false): void
    {
        $pairs = [];
        foreach ($context->documents['movimientos'] as $id => $document) {
            $income = ($document['tipo'] ?? null) === 'ingreso';
            $details = $document[$income ? 'compensaciones_destinos' : 'compensado_por_detalles'] ?? [];
            if (! is_array($details)) {
                $context->report->incident('compensacion_invalida', $id);
                $details = [];
            }
            foreach ($details as $detail) {
                try {
                    if (! is_array($detail)) {
                        throw new ImportSkipped('compensacion_invalida');
                    }
                    $otherId = $detail[$income ? 'gasto_id' : 'ingreso_id'] ?? null;
                    if (! is_string($otherId) || $otherId === '') {
                        throw new ImportSkipped('compensacion_invalida');
                    }
                    $key = json_encode($income ? [$id, $otherId] : [$otherId, $id], JSON_THROW_ON_ERROR);
                    $amount = SourceValue::minor($detail['importe'] ?? null, $context->report, $id);
                    if ($amount <= 0) {
                        $pairs[$key][$income ? 'income' : 'expense'] = 0;
                        $context->report->incident('compensacion_importe_invalido', $id);

                        continue;
                    }
                    $side = $income ? 'income' : 'expense';
                    if (isset($pairs[$key][$side]) && $pairs[$key][$side] !== $amount) {
                        $context->report->incident('compensacion_detalle_duplicado', $id);
                    }
                    $pairs[$key][$side] = min($pairs[$key][$side] ?? $amount, $amount);
                } catch (ImportSkipped $exception) {
                    $context->report->incident($exception->getMessage(), $id);
                }
            }
            $legacy = $income ? (isset($document['compensa_movimiento_id']) ? [$document['compensa_movimiento_id']] : []) : ($document['compensado_por'] ?? []);
            if (! is_array($legacy)) {
                $context->report->incident('compensacion_invalida', $id);
                $legacy = [];
            }
            foreach ($legacy as $otherId) {
                if (! is_string($otherId) || $otherId === '') {
                    $context->report->incident('compensacion_invalida', $id);

                    continue;
                }
                $key = json_encode($income ? [$id, $otherId] : [$otherId, $id], JSON_THROW_ON_ERROR);
                $pairs[$key]['legacy'] = true;
            }
        }
        ksort($pairs, SORT_STRING);
        // Recalcular en memoria solo enlaces gestionados por el importador. Los
        // enlaces idénticos conservan id, timestamps y no se escriben ni se eliminan.
        $managed = MigrationIdMapping::query()->where('source', ImportContext::SOURCE)->where('user_id', $context->user->id)
            ->where('source_entity', 'compensaciones')->get();
        $old = [];
        $pairKeys = [];
        foreach (array_keys($pairs) as $key) {
            $pairKeys[$this->pairId($key)] = $key;
        }
        foreach ($managed as $mapping) {
            $key = $pairKeys[$mapping->getAttribute('source_id')] ?? null;
            if ($key === null && $prune) {
                // Un enlace desaparecido se retira antes de repartir: si no, seguiría consumiendo disponible
                // y haría falta una segunda ejecución para llegar al resultado correcto.
                TransactionCompensation::query()->where('user_id', $context->user->id)->whereKey($mapping->getAttribute('target_id'))->first()?->delete();
            }
            if ($key !== null) {
                $link = TransactionCompensation::query()->where('user_id', $context->user->id)->whereKey($mapping->getAttribute('target_id'))->first();
                if ($link !== null) {
                    $old[$key] = $link;
                }
            }
        }
        $valid = [];
        foreach ($pairs as $key => $detail) {
            [$incomeId, $expenseId] = json_decode($key, true, 512, JSON_THROW_ON_ERROR);
            $income = $context->transactions[$incomeId] ?? null;
            $expense = $context->transactions[$expenseId] ?? null;
            if ($income === null || $expense === null || $income->kind !== 'income' || $expense->kind !== 'expense'
                || $income->isVoided() || $expense->isVoided() || $income->currency !== $expense->currency) {
                $context->report->incident('compensacion_movimiento_no_importado', $incomeId);

                continue;
            }
            if (! isset($old[$key]) && TransactionCompensation::query()->where('user_id', $context->user->id)
                ->where('income_transaction_id', $income->id)->where('expense_transaction_id', $expense->id)->exists()) {
                $context->report->incident('compensacion_local_existente', $incomeId);

                continue;
            }
            $valid[$key] = [$income, $expense, $incomeId];
        }
        $totals = $this->totals->forTransactions($context->user->id, $context->transactions);
        $available = array_map(fn (array $total): int => $total['available_minor'], $totals);
        foreach ($valid as $key => [$income, $expense]) {
            $previous = $old[$key] ?? null;
            if ($previous !== null && $previous->income_transaction_id === $income->id && $previous->expense_transaction_id === $expense->id) {
                $available[$income->id] += $previous->amount_minor;
                $available[$expense->id] += $previous->amount_minor;
            }
        }
        $planned = [];
        foreach ($valid as $key => [$income, $expense, $incomeId]) {
            $detail = $pairs[$key];
            $maximum = min($available[$income->id], $available[$expense->id]);
            $amount = $detail['expense'] ?? $detail['income'] ?? $maximum;
            if (isset($detail['expense'], $detail['income']) && $detail['expense'] !== $detail['income']) {
                $amount = min($detail['expense'], $detail['income']);
                $context->report->incident('compensacion_importes_discrepantes', $incomeId);
            }
            if ($amount > $maximum) {
                $amount = $maximum;
                $context->report->incident('compensacion_recortada', $incomeId);
            }
            if ($amount <= 0) {
                $context->report->incident('compensacion_sin_disponible', $incomeId);
            }
            $available[$income->id] -= max(0, $amount);
            $available[$expense->id] -= max(0, $amount);
            $previous = $old[$key] ?? null;
            if ($previous !== null && $previous->income_transaction_id === $income->id && $previous->expense_transaction_id === $expense->id
                && $previous->amount_minor === $amount) {
                continue;
            }
            if ($previous !== null && $previous->income_transaction_id === $income->id && $previous->expense_transaction_id === $expense->id) {
                $previous->delete();
            }
            if ($amount > 0) {
                $planned[$key] = [$income, $expense, $amount, $incomeId];
            }
        }
        foreach ($planned as $key => [$income, $expense, $amount, $incomeId]) {
            try {
                $this->compensate->execute($context->user, $income->id, [['transaction_id' => $expense->id, 'amount_minor' => $amount]], historicalImport: true);
                $link = TransactionCompensation::query()->where('user_id', $context->user->id)
                    ->where('income_transaction_id', $income->id)->where('expense_transaction_id', $expense->id)->firstOrFail();
                $context->remember('compensaciones', $this->pairId($key), ['amount_minor' => $amount, 'income' => $income->id, 'expense' => $expense->id], $link);
            } catch (CompensationRejected) {
                $context->report->incident('compensacion_limite_backend', $incomeId);
            }
        }
        $context->documents['compensaciones'] = array_fill_keys(array_keys($pairKeys), true);
    }

    private function pairId(string $key): string
    {
        // Los dos ids Firestore pueden sumar más de los 512 caracteres del mapeo.
        return hash('sha256', $key);
    }
}
