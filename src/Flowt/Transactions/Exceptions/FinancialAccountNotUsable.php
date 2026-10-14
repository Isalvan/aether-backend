<?php

namespace Flowt\Transactions\Exceptions;

class FinancialAccountNotUsable extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Elige un banco propio y activo.', 'financial_account_id');
    }
}
