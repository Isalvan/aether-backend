<?php

namespace Flowt\Subscriptions\Exceptions;

use Flowt\Transactions\Exceptions\TransactionRejected;

class TransactionSubscriptionRejected extends TransactionRejected
{
    public function __construct()
    {
        parent::__construct('Elige una suscripción propia no eliminada y úsala solo en gastos.', 'subscription_id');
    }
}
