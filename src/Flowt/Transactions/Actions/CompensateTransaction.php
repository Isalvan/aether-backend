<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Exceptions\CompensationRejected;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionCompensation;
use Flowt\Transactions\TransactionChanges;
use Flowt\Transactions\TransactionCompensations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;

class CompensateTransaction
{
    public function __construct(private TransactionCompensations $compensations, private RecordAuditEntry $audit) {}

    /**
     * historicalImport admite el volumen de enlaces históricos, manteniendo los disponibles.
     *
     * @param  array<array{transaction_id: string, amount_minor: mixed}>  $allocations
     */
    public function execute(User $actor, string $transactionId, array $allocations, bool $historicalImport = false): ?Transaction
    {
        return DB::transaction(function () use ($actor, $transactionId, $allocations, $historicalImport): ?Transaction {
            User::query()->whereKey($actor->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $transactionId = strtolower($transactionId);
            if (! array_is_list($allocations) || count($allocations) < 1 || count($allocations) > 20) {
                throw new CompensationRejected('Indica entre 1 y 20 movimientos para compensar.');
            }
            $ids = [$transactionId];
            foreach ($allocations as $index => $allocation) {
                $id = strtolower($allocation['transaction_id']);
                if (! Str::isUuid($id) || in_array($id, $ids, true)) {
                    throw new CompensationRejected('Los movimientos deben ser distintos, sin repetir y diferentes del movimiento base.', "allocations.{$index}.transaction_id");
                }
                if (! is_int($allocation['amount_minor']) || $allocation['amount_minor'] <= 0) {
                    throw new CompensationRejected('El importe debe ser un número JSON entero mayor que cero.', "allocations.{$index}.amount_minor");
                }
                $ids[] = $id;
            }

            sort($ids, SORT_STRING);
            // También serializa operaciones que parten de lados distintos de la misma pareja.
            $transactions = Transaction::query()->where('user_id', $actor->id)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $base = $transactions->get($transactionId);
            if ($base === null) {
                return null;
            }
            if ($base->status !== Transaction::STATUS_POSTED || ! in_array($base->kind, [Transaction::KIND_INCOME, Transaction::KIND_EXPENSE], true)) {
                throw new CompensationRejected('Solo se pueden compensar ingresos y gastos contabilizados.', 'transaction');
            }
            $available = $this->compensations->forTransactions($actor->id, $transactions);
            $remaining = $available[$base->id]['available_minor'];
            foreach ($allocations as $index => $allocation) {
                $other = $transactions->get(strtolower($allocation['transaction_id']));
                if ($other === null) {
                    throw new CompensationRejected('El movimiento no existe o no está disponible.', "allocations.{$index}.transaction_id");
                }
                if ($other->status !== Transaction::STATUS_POSTED || $other->kind !== ($base->kind === Transaction::KIND_INCOME ? Transaction::KIND_EXPENSE : Transaction::KIND_INCOME)) {
                    throw new CompensationRejected('El movimiento debe estar contabilizado y ser del tipo contrario.', "allocations.{$index}.transaction_id");
                }
                if ($other->currency !== $base->currency) {
                    throw new CompensationRejected('Los movimientos deben tener la misma divisa.', "allocations.{$index}.transaction_id");
                }
                if ($allocation['amount_minor'] > $available[$other->id]['available_minor']) {
                    throw new CompensationRejected('El importe supera el disponible del otro movimiento.', "allocations.{$index}.amount_minor");
                }
                // Restar de un disponible evita desbordar al sumar importes de la petición.
                if ($allocation['amount_minor'] > $remaining) {
                    throw new CompensationRejected('La suma supera el disponible del movimiento base.');
                }
                $remaining -= $allocation['amount_minor'];
            }

            // Tope de enlaces por movimiento: acota lo que cuesta leer y devolver sus compensaciones.
            $limit = (int) config('flowt.max_compensations_per_transaction');
            $linked = array_column($available[$base->id]['compensations'], 'transaction_id');
            $new = 0;
            foreach ($allocations as $index => $allocation) {
                $otherId = strtolower($allocation['transaction_id']);
                if (in_array($otherId, $linked, true)) {
                    continue;
                }
                $new++;
                if (! $historicalImport && count($available[$otherId]['compensations']) >= $limit) {
                    throw new CompensationRejected("Ese movimiento ya tiene el máximo de {$limit} compensaciones.", "allocations.{$index}.transaction_id");
                }
            }
            if (! $historicalImport && count($linked) + $new > $limit) {
                throw new CompensationRejected("Un movimiento admite como mucho {$limit} compensaciones.");
            }

            foreach ($allocations as $allocation) {
                $otherId = strtolower($allocation['transaction_id']);
                $pair = [
                    'income_transaction_id' => $base->kind === Transaction::KIND_INCOME ? $base->id : $otherId,
                    'expense_transaction_id' => $base->kind === Transaction::KIND_EXPENSE ? $base->id : $otherId,
                ];
                $link = TransactionCompensation::query()->where('user_id', $actor->id)->where($pair)->first();
                if ($link === null) {
                    TransactionCompensation::query()->create(['user_id' => $actor->id, ...$pair, 'amount_minor' => $allocation['amount_minor']]);
                } else {
                    $link->amount_minor += $allocation['amount_minor'];
                    $link->save();
                }
            }
            $this->audit->execute('flowt.transaction.compensated', $actor, $base);

            foreach ($transactions as $changed) {
                app(TransactionChanges::class)->execute($changed, 'updated');
            }

            return $base->load(['entries.wallet', 'category']);
        });
    }
}
