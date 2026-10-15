<?php

namespace Flowt\Contracts;

interface WalletDirectory
{
    /**
     * Devuelve null también para carteras ajenas o eliminadas, sin revelar su existencia.
     *
     * @return array{is_active: bool, currency: string}|null
     */
    public function findForUser(string $userId, string $walletId): ?array;
}
