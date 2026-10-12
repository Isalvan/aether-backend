<?php

use Database\Factories\UserFactory;
use Illuminate\Support\Str;
use Platform\Identity\Actions\AcceptInvitation;
use Platform\Identity\Actions\CreateInvitation;
use Platform\Identity\Models\Invitation;

it('serializes concurrent invitation consumers at the PostgreSQL row lock', function () {
    $email = 'concurrency-'.Str::lower(Str::random(12)).'@aether.local';
    $result = app(CreateInvitation::class)->execute($email);
    $user = UserFactory::new()->create(['email' => $email]);
    $invitation = $result['invitation'];

    $dsn = 'pgsql:host='.env('DB_HOST').';port='.env('DB_PORT').';dbname='.env('DB_DATABASE');
    $firstConnection = new PDO($dsn, env('DB_USERNAME'), env('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $firstConnection->beginTransaction();
    $firstConnection->query("SELECT id FROM invitations WHERE id = '{$invitation->id}' FOR UPDATE");

    $secondConnection = new PDO($dsn, env('DB_USERNAME'), env('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $secondConnection->exec("SET lock_timeout = '100ms'");
    $secondConnection->beginTransaction();

    expect(fn () => $secondConnection->query(
        "SELECT id FROM invitations WHERE id = '{$invitation->id}' FOR UPDATE"
    ))->toThrow(PDOException::class);

    $secondConnection->rollBack();
    $firstConnection->commit();

    app(AcceptInvitation::class)->execute($result['token'], $user);

    expect(Invitation::find($invitation->id)->isAccepted())->toBeTrue();
});
