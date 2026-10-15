<?php

namespace Flowt\Banks\Actions;

use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class AnchorBank
{
    public function __construct(private BankMutation $mutation, private RecordAuditEntry $audit) {}

    public function execute(User $actor, string $id, int $balance, ?int $offset): FinancialAccount
    {
        return $this->mutation->execute($actor, function (Collection $banks) use ($actor, $id, $balance, $offset): FinancialAccount {
            $bank = $this->mutation->find($banks, $id);
            $bank->anchor_balance_minor = $balance;
            $bank->anchored_at = now()->utc()->startOfSecond();
            $bank->last_offset_minor = $offset;
            $bank->save();
            $this->audit->execute('flowt.bank.anchored', $actor, $bank);

            app(NotifyChange::class)->execute($actor->id, 'flowt', 'banks', 'updated', [$bank->id]);

            return $bank;
        });
    }
}
