<?php

namespace Flowt\Banks\Actions;

use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class DeleteBank
{
    public function __construct(private BankMutation $mutation, private RecordAuditEntry $audit) {}

    public function execute(User $actor, string $id): void
    {
        $this->mutation->execute($actor, function (Collection $banks) use ($actor, $id): void {
            $bank = $this->mutation->find($banks, $id);
            $bank->is_active = false;
            $bank->save();
            app(NotifyChange::class)->execute($actor->id, 'flowt', 'banks', 'deleted', [$bank->id]);

            $bank->delete();
            $this->audit->execute('flowt.bank.deleted', $actor, $bank);
        });
    }
}
