<?php

namespace Flowt\Transactions\Exceptions;

class CategoryNotApplicable extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('La categoría no existe o no es aplicable a este movimiento.', 'category_id');
    }
}
