<?php

namespace Flowt\Banks\Actions;

use Flowt\Banks\Exceptions\BankException;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Collection;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;

class CreateBank
{
    public function __construct(private BankMutation $mutation, private RecordAuditEntry $audit) {}

    /** @param array{name: string, catalog_key?: string|null, currency?: string} $data */
    public function execute(User $actor, array $data): FinancialAccount
    {
        return $this->mutation->execute($actor, function (Collection $banks) use ($actor, $data): FinancialAccount {
            if ($banks->count() >= 50) {
                throw BankException::field('name', 'Se ha alcanzado el límite de 50 bancos.');
            }
            $this->mutation->validateName($data['name'], $banks);
            $bank = FinancialAccount::query()->create([
                'user_id' => $actor->id, 'name' => $data['name'], 'catalog_key' => $data['catalog_key'] ?? null,
                'currency' => $data['currency'] ?? FlowtSettings::forUser($actor->id)->base_currency, 'is_active' => true,
            ]);
            $this->audit->execute('flowt.bank.created', $actor, $bank);

            app(NotifyChange::class)->execute($actor->id, 'flowt', 'banks', 'created', [$bank->id]);

            return $bank->refresh();
        });
    }
}
