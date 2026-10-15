<?php

namespace Flowt\Banks\Actions;

use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class UpdateBank
{
    public function __construct(private BankMutation $mutation, private RecordAuditEntry $audit) {}

    public function execute(User $actor, string $id, string $name): FinancialAccount
    {
        return $this->mutation->execute($actor, function (Collection $banks) use ($actor, $id, $name): FinancialAccount {
            $bank = $this->mutation->find($banks, $id);
            $this->mutation->validateName($name, $banks, $bank->id);
            $bank->name = $name;
            $bank->save();
            $this->audit->execute('flowt.bank.updated', $actor, $bank);

            app(NotifyChange::class)->execute($actor->id, 'flowt', 'banks', 'updated', [$bank->id]);

            return $bank;
        });
    }
}
