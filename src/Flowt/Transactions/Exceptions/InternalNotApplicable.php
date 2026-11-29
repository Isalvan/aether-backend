<?php

namespace Flowt\Transactions\Exceptions;

class InternalNotApplicable extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Solo un ingreso o un gasto puede marcarse como interno.', 'is_internal');
    }
}
