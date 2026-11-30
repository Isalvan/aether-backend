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

    /**
     * Las carteras e importe de la última multa del worker antiguo de ZenithFit importada a Flowt (concepto
     * «Multa ZenithFit…»), para configurar la regla igual que estaba. Null si no hay ninguna clara.
     *
     * @return array{source_wallet_id: string, target_wallet_id: string, amount_minor: int, currency: string}|null
     */
    public function legacyPenaltyWallets(string $userId): ?array;
}
