<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Identity\Actions\ChangeUserRole;
use Platform\Identity\Actions\DeleteUser;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Models\User;

uses(RefreshDatabase::class);

it('locks the other valid administrator while an account removal remains uncommitted', function (string $action) {
    // RefreshDatabase mantiene abierta la transacción de Laravel. Otra conexión crea únicamente
    // estas dos cuentas sintéticas para que ambas conexiones puedan verlas.
    $configuration = config('database.connections.pgsql');
    $dsn = 'pgsql:host='.$configuration['host'].';port='.$configuration['port'].';dbname='.$configuration['database'];
    $contender = new PDO($dsn, $configuration['username'], $configuration['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $firstId = (string) Str::uuid7();
    $secondId = (string) Str::uuid7();

    // RefreshDatabase registró antes su rollback de Laravel; limpiar estas filas después de él.
    $this->beforeApplicationDestroyed(function () use ($contender, $firstId, $secondId) {
        if ($contender->inTransaction()) {
            $contender->rollBack();
        }
        $cleanup = $contender->prepare('DELETE FROM users WHERE id IN (?, ?)');
        $cleanup->execute([$firstId, $secondId]);
    });

    $insert = $contender->prepare(
        "INSERT INTO users (id, name, email, status, role, created_at, updated_at) VALUES (?, ?, ?, 'active', 'admin', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
    );
    $insert->execute([$firstId, 'Administrador de prueba', 'lock-'.$firstId.'@aether.local']);
    $insert->execute([$secondId, 'Administrador de prueba', 'lock-'.$secondId.'@aether.local']);

    $first = User::findOrFail($firstId);
    if ($action === ChangeUserRole::class) {
        app($action)->execute($first, UserRole::USER);
    } else {
        app($action)->execute($first);
    }

    // El cambio y los bloqueos permanecen en la transacción exterior de RefreshDatabase.
    $contender->beginTransaction();
    try {
        $contender->exec("SET LOCAL lock_timeout = '100ms'");
        $statement = $contender->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        expect(fn () => $statement->execute([$secondId]))->toThrow(PDOException::class, '55P03');
    } finally {
        $contender->rollBack();
    }
})->with([DisableUser::class, DeleteUser::class, ChangeUserRole::class]);
