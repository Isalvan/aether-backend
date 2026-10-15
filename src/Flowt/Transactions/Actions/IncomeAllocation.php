<?php

namespace Flowt\Transactions\Actions;

/** Resultado del reparto, que se persiste íntegro junto al movimiento. */
readonly class IncomeAllocation
{
    /**
     * @param  list<array{wallet_id: string, amount_minor: int, wallet_field: string}>  $entries
     * @param  list<array{borrower_wallet_id: string, lender_wallet_id: string, amount_minor: int}>  $repayments  Importes devueltos positivos.
     * @param  list<array{wallet_id: string, month: string}>  $extras
     */
    public function __construct(public array $entries, public array $repayments = [], public array $extras = []) {}
}
