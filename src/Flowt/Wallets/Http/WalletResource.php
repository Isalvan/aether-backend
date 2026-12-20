<?php

namespace Flowt\Wallets\Http;

use Flowt\Wallets\Models\Wallet;

class WalletResource
{
    /**
     * @param  array{lender_wallet_id: string, lender_wallet_name: string, outstanding_minor: int}|null  $debt
     * @return array<string, mixed>
     */
    public static function make(Wallet $wallet, int $balance, ?array $debt = null): array
    {
        return [
            'id' => $wallet->id, 'name' => $wallet->name, 'currency' => $wallet->currency,
            'wallet_type' => $wallet->wallet_type, 'allocation_type' => $wallet->allocation_type,
            'fixed_allocation_minor' => $wallet->fixed_allocation_minor, 'allocation_basis_points' => $wallet->allocation_basis_points,
            'goal_amount_minor' => $wallet->goal_amount_minor, 'cap_at_goal' => $wallet->cap_at_goal,
            'top_up_source_wallet_id' => $wallet->top_up_source_wallet_id, 'top_up_target_minor' => $wallet->top_up_target_minor,
            'extra_allocation_minor' => $wallet->extra_allocation_minor, 'extra_allocation_months' => $wallet->extra_allocation_months,
            'debt' => $debt, 'debt_installment_minor' => $debt === null ? null : $wallet->debt_installment_minor,
            'sort_order' => $wallet->sort_order, 'is_active' => $wallet->is_active, 'balance_minor' => $balance,
            'created_at' => $wallet->created_at->toISOString(), 'updated_at' => $wallet->updated_at->toISOString(),
        ];
    }
}
