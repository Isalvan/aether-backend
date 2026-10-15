<?php

namespace Flowt\Banks\Http;

use Flowt\Transactions\Models\FinancialAccount;

class BankResource
{
    /**
     * @param  array{estimated_balance_minor: int|null, movements_since_anchor: int}  $balance
     * @return array<string, mixed>
     */
    public static function make(FinancialAccount $bank, array $balance): array
    {
        return [
            'id' => $bank->id, 'name' => $bank->name, 'catalog_key' => $bank->catalog_key,
            'currency' => $bank->currency, 'is_active' => $bank->is_active,
            'anchor_balance_minor' => $bank->anchor_balance_minor,
            'anchored_at' => $bank->anchored_at?->copy()->utc()->toISOString(), 'last_offset_minor' => $bank->last_offset_minor,
            ...$balance,
            'created_at' => $bank->created_at->copy()->utc()->toISOString(),
            'updated_at' => $bank->updated_at->copy()->utc()->toISOString(),
        ];
    }
}
