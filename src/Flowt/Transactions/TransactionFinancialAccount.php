<?php

namespace Flowt\Transactions;

use Flowt\Transactions\Exceptions\FinancialAccountNotUsable;
use Flowt\Transactions\Models\FinancialAccount;

class TransactionFinancialAccount
{
    public static function validate(string $userId, ?string $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $bank = FinancialAccount::query()->where('user_id', $userId)->whereKey(strtolower($id))
            ->where('is_active', true)->lockForUpdate()->first();
        if ($bank === null) {
            throw new FinancialAccountNotUsable;
        }

        return $bank->id;
    }
}
