<?php

namespace Flowt\Transactions\Actions;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Registra un movimiento pedido por el usuario: si no indica carteras, las asigna con las reglas
 * automáticas y, en la misma transacción, lo contabiliza. Así los saldos usados para calcular
 * topes y deudas no pueden cambiar entre el cálculo y la contabilización.
 */
class RecordTransaction
{
    public function __construct(private PostTransaction $post, private AllocateAutomatically $allocate) {}

    /**
     * @param  array<string, mixed>  $data  Datos validados del movimiento, sin `entries`.
     * @param  list<array{wallet_id: string, amount_minor: int, wallet_field: string}>|null  $entries  Asientos con signo indicados por el usuario, o null para asignación automática.
     */
    public function execute(string $userId, array $data, ?array $entries): Transaction
    {
        return DB::transaction(function () use ($userId, $data, $entries): Transaction {
            $data['entries'] = $entries ?? ($data['kind'] === Transaction::KIND_INCOME
                ? $this->allocate->income($userId, $data['amount_minor'])
                : $this->allocate->expense($userId, $data['amount_minor']));

            return $this->post->execute($userId, $data);
        });
    }
}
