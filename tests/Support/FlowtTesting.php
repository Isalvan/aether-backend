<?php

use Database\Factories\ApplicationFactory;
use Database\Factories\UserApplicationFactory;
use Database\Factories\UserFactory;
use Flowt\Transactions\Models\Transaction;
use Flowt\Transactions\Models\TransactionEntry;
use Flowt\Wallets\Models\Wallet;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;

/**
 * Ayudas compartidas por las pruebas de Flowt. Crean datos directamente en la base, sin pasar por la API.
 */

/** Crea (una vez por prueba) la aplicación Flowt en el catálogo, activa y restringida a quien tenga acceso concedido. */
function flowtApplication(): Application
{
    return Application::query()->where('key', 'flowt')->first()
        ?? ApplicationFactory::new()->create(['key' => 'flowt', 'name' => 'Flowt', 'status' => 'active', 'availability' => 'restricted']);
}

/** Cuenta activa con acceso concedido y activado a Flowt. */
function flowtUser(array $attributes = []): User
{
    $user = UserFactory::new()->create($attributes);
    UserApplicationFactory::new()->activated()->create([
        'user_id' => $user->id,
        'application_id' => flowtApplication()->id,
        'granted_at' => now(),
    ]);

    return $user;
}

/** Cuenta activa que existe pero no tiene acceso a Flowt. */
function userWithoutFlowt(array $attributes = []): User
{
    flowtApplication();

    return UserFactory::new()->create($attributes);
}

function flowtWallet(User $user, array $attributes = []): Wallet
{
    return Wallet::query()->create(['user_id' => $user->id, 'name' => 'Cartera', 'currency' => 'EUR', ...$attributes]);
}

/**
 * Movimiento contabilizado con sus asientos, creado directamente en la base.
 *
 * @param  array<string, int>  $entries  Identificador de cartera => importe con signo.
 */
function flowtPosted(User $user, string $kind, int $amountMinor, array $entries, array $attributes = []): Transaction
{
    $transaction = Transaction::query()->create([
        'user_id' => $user->id, 'kind' => $kind, 'status' => 'posted', 'concept' => 'Movimiento de prueba',
        'amount_minor' => $amountMinor, 'currency' => 'EUR', 'occurred_at' => now(), 'source' => 'manual',
        'posted_at' => now(), ...$attributes,
    ]);
    foreach ($entries as $walletId => $amount) {
        TransactionEntry::query()->create([
            'transaction_id' => $transaction->id, 'user_id' => $user->id, 'wallet_id' => $walletId, 'amount_minor' => $amount,
        ]);
    }

    return $transaction;
}
