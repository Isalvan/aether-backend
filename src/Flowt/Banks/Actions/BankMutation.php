<?php

namespace Flowt\Banks\Actions;

use Closure;
use Flowt\Banks\Exceptions\BankException;
use Flowt\Transactions\Models\FinancialAccount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Identity\Models\User;

class BankMutation
{
    /**
     * @template T
     *
     * @param  Closure(Collection<int, FinancialAccount>): T  $change
     * @return T
     */
    public function execute(User $actor, Closure $change): mixed
    {
        try {
            return DB::transaction(function () use ($actor, $change) {
                User::query()->whereKey($actor->id)->lock('FOR NO KEY UPDATE')->firstOrFail();
                $banks = FinancialAccount::query()->where('user_id', $actor->id)->orderBy('id')->lockForUpdate()->get();

                return $change($banks);
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505' && str_contains($exception->getMessage(), 'flowt_financial_accounts_name_index')) {
                throw BankException::field('name', 'Ya existe un banco activo con este nombre.');
            }

            throw $exception;
        }
    }

    /** @param Collection<int, FinancialAccount> $banks */
    public function find(Collection $banks, string $id): FinancialAccount
    {
        return $banks->firstWhere('id', strtolower($id)) ?? throw new BankException('Banco no encontrado.', 404);
    }

    /** @param Collection<int, FinancialAccount> $banks */
    public function validateName(string $name, Collection $banks, ?string $except = null): void
    {
        $key = self::nameKey($name);
        if ($banks->contains(fn (FinancialAccount $bank): bool => $bank->is_active && $bank->id !== $except && self::nameKey($bank->name) === $key)) {
            throw BankException::field('name', 'Ya existe un banco activo con este nombre.');
        }
    }

    private static function nameKey(string $name): string
    {
        return mb_strtolower(Str::ascii(trim(preg_replace('/\s+/u', ' ', $name) ?? $name)));
    }
}
