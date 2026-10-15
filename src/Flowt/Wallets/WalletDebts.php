<?php

namespace Flowt\Wallets;

use Flowt\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

/** Deuda derivada exclusivamente de apuntes de movimientos contabilizados. */
class WalletDebts
{
    /** @return array<string, array{lender_wallet_id: string, lender_wallet_name: string, outstanding_minor: int}> */
    public function forUser(string $userId): array
    {
        $rows = DB::table('flowt_wallet_debt_entries as d')
            ->join('flowt_transactions as t', 't.id', '=', 'd.transaction_id')
            ->join('flowt_wallets as lender', 'lender.id', '=', 'd.lender_wallet_id')
            ->where('d.user_id', $userId)->where('t.user_id', $userId)->where('lender.user_id', $userId)
            ->where('t.status', Transaction::STATUS_POSTED)
            ->groupBy('d.borrower_wallet_id', 'd.lender_wallet_id', 'lender.name')
            ->havingRaw('SUM(d.amount_minor) <> 0')
            ->selectRaw('d.borrower_wallet_id, d.lender_wallet_id, lender.name AS lender_wallet_name, SUM(d.amount_minor)::text AS outstanding_minor')
            ->get();

        $debts = [];
        foreach ($rows as $row) {
            if (isset($debts[$row->borrower_wallet_id])) {
                throw new LogicException('Una cartera no puede tener deuda pendiente con dos prestamistas.');
            }
            $debts[$row->borrower_wallet_id] = [
                'lender_wallet_id' => $row->lender_wallet_id, 'lender_wallet_name' => $row->lender_wallet_name,
                'outstanding_minor' => self::exact($row->outstanding_minor),
            ];
        }

        return $debts;
    }

    public function involves(string $userId, string $walletId): bool
    {
        foreach ($this->forUser($userId) as $borrowerId => $debt) {
            if ($borrowerId === $walletId || $debt['lender_wallet_id'] === $walletId) {
                return true;
            }
        }

        return false;
    }

    public function forPair(string $userId, string $borrowerId, string $lenderId): int
    {
        return self::exact(DB::table('flowt_wallet_debt_entries as d')
            ->join('flowt_transactions as t', 't.id', '=', 'd.transaction_id')
            ->where('d.user_id', $userId)->where('t.user_id', $userId)
            ->where('d.borrower_wallet_id', $borrowerId)->where('d.lender_wallet_id', $lenderId)
            ->where('t.status', Transaction::STATUS_POSTED)
            ->selectRaw('COALESCE(SUM(d.amount_minor), 0)::text AS outstanding_minor')->value('outstanding_minor'));
    }

    private static function exact(mixed $value): int
    {
        $text = (string) ($value ?? '0');
        if (preg_match('/^-?\d{1,18}$/', $text) !== 1) {
            throw new OverflowException('Una deuda supera el rango exacto admitido.');
        }

        return (int) $text;
    }
}
