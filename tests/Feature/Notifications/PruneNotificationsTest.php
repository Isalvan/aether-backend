<?php

use Database\Factories\UserFactory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Notifications\Actions\PruneNotifications;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Commands\PruneNotificationsCommand;
use Platform\Notifications\Models\Notification;

uses(RefreshDatabase::class);

it('prunes only expired notifications including the current instant and reports the count', function () {
    $this->travelTo(now()->startOfSecond());
    $user = UserFactory::new()->create();
    $other = UserFactory::new()->create();
    $send = app(SendNotification::class);
    $past = $send->execute($user->id, 'valid', 'Título', 'Cuerpo', expiresAt: now()->addSecond());
    $boundary = $send->execute($other->id, 'valid', 'Título', 'Cuerpo', expiresAt: now()->addSeconds(2));
    $boundary->read_at = now();
    $boundary->save();
    $future = $send->execute($user->id, 'valid', 'Título', 'Cuerpo', expiresAt: now()->addDay());
    $forever = $send->execute($user->id, 'valid', 'Título', 'Cuerpo');
    $this->travel(2)->seconds();

    // Registro local al test: el proveedor compartido lo registra al integrar.
    $this->app->make(Kernel::class)->registerCommand(app(PruneNotificationsCommand::class));
    $this->artisan('aether:notifications:prune')->expectsOutput('Notificaciones caducadas eliminadas: 2.')->assertSuccessful();
    expect(Notification::whereKey($past->id)->exists())->toBeFalse()
        ->and(Notification::whereKey($boundary->id)->exists())->toBeFalse()
        ->and(Notification::whereKey($future->id)->exists())->toBeTrue()
        ->and(Notification::whereKey($forever->id)->exists())->toBeTrue()
        ->and(app(PruneNotifications::class)->execute())->toBe(0);
});
