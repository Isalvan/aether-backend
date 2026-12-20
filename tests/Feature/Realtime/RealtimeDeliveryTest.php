<?php

use Database\Factories\UserFactory;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Platform\Realtime\Actions\NotifyChange;
use Platform\Realtime\Events\ResourceChanged;

// Commits reales: ninguna transacción exterior de pruebas oculta afterCommit.
uses(DatabaseMigrations::class);

it('difunde solo el contrato mínimo en el canal del propietario', function () {
    $userId = (string) Str::uuid7();
    $id = (string) Str::uuid7();
    $event = new ResourceChanged($userId, 'flowt', 'wallets', 'updated', [$id]);

    expect($event)->toBeInstanceOf(ShouldBroadcastNow::class)
        ->and($event->broadcastAs())->toBe('resource.changed')
        ->and($event->broadcastOn()[0]->name)->toBe('private-users.'.$userId)
        ->and($event->broadcastWith())->toBe(['app' => 'flowt', 'resource' => 'wallets', 'action' => 'updated', 'ids' => [$id]]);
});

it('autoriza el canal solo para su dueño sin conectar con Reverb', function (string $identity, int $status) {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'clave-publica-sintetica',
        'broadcasting.connections.reverb.secret' => 'secreto-sintetico-solo-prueba',
        'broadcasting.connections.reverb.app_id' => 'aplicacion-sintetica',
        'broadcasting.connections.reverb.options.host' => 'localhost',
        'broadcasting.connections.reverb.options.port' => 8080,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
    ]);
    app(BroadcastManager::class)->purge('reverb');
    // La app arrancó con el broadcaster null de phpunit.xml: registrar los canales
    // también en la conexión Reverb de esta prueba, con firma local y claves falsas.
    require base_path('routes/channels.php');
    $owner = UserFactory::new()->create();
    if ($identity !== 'anonimo') {
        $user = $identity === 'dueno' ? $owner : UserFactory::new()->create();
        Auth::forgetGuards();
        $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    }

    $response = $this->postJson('/broadcasting/auth', [
        'socket_id' => '123.456', 'channel_name' => 'private-users.'.$owner->id,
    ])->assertStatus($status);
    if ($status === 200) {
        $signature = hash_hmac('sha256', '123.456:private-users.'.$owner->id, 'secreto-sintetico-solo-prueba');
        $response->assertExactJson(['auth' => 'clave-publica-sintetica:'.$signature]);
    }
})->with([['dueno', 200], ['otra', 403], ['anonimo', 401]]);

it('espera al commit y agrupa ids sin mezclar cuentas ni acciones', function () {
    Event::fake([ResourceChanged::class]);
    $notify = app(NotifyChange::class);
    $one = (string) Str::uuid7();
    $two = (string) Str::uuid7();
    $first = (string) Str::uuid7();
    $second = (string) Str::uuid7();

    DB::beginTransaction();
    $notify->execute($one, 'flowt', 'wallets', 'updated', [$first]);
    $notify->flush();
    Event::assertNotDispatched(ResourceChanged::class);
    DB::commit();
    $notify->execute($one, 'flowt', 'wallets', 'updated', [$first, $second]);
    $notify->execute($two, 'flowt', 'wallets', 'updated', [$second]);
    $notify->execute($one, 'flowt', 'wallets', 'deleted', [$second]);
    $notify->flush();

    Event::assertDispatched(ResourceChanged::class, 3);
    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->broadcastOn()[0]->name === 'private-users.'.$one && $event->action === 'updated' && $event->ids === [$first, $second]);
    $notify->flush();
    Event::assertDispatched(ResourceChanged::class, 3);
});

it('descarta los avisos revertidos incluso en transacciones anidadas', function () {
    Event::fake([ResourceChanged::class]);
    $notify = app(NotifyChange::class);
    $userId = (string) Str::uuid7();
    $kept = (string) Str::uuid7();
    $discarded = (string) Str::uuid7();

    DB::beginTransaction();
    $notify->execute($userId, 'flowt', 'wallets', 'updated', [$discarded]);
    DB::rollBack();
    $notify->flush();
    Event::assertNotDispatched(ResourceChanged::class);

    DB::beginTransaction();
    $notify->execute($userId, 'flowt', 'wallets', 'updated', [$kept]);
    DB::beginTransaction();
    $notify->execute($userId, 'flowt', 'wallets', 'updated', [$discarded]);
    DB::rollBack();
    DB::commit();
    $notify->flush();
    Event::assertDispatched(ResourceChanged::class, 1);
    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->ids === [$kept]);
});

it('agrupa varias escrituras dentro de una misma petición HTTP', function () {
    Event::fake([ResourceChanged::class]);
    $userId = (string) Str::uuid7();
    $ids = [(string) Str::uuid7(), (string) Str::uuid7()];
    Route::post('/realtime-agrupacion-prueba', function () use ($userId, $ids) {
        foreach ($ids as $id) {
            DB::transaction(fn () => app(NotifyChange::class)->execute($userId, 'flowt', 'wallets', 'updated', [$id]));
        }

        return response()->noContent();
    });

    $this->postJson('/realtime-agrupacion-prueba')->assertNoContent();
    Event::assertDispatched(ResourceChanged::class, 1);
    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event): bool => $event->ids === $ids);
    $this->postJson('/realtime-agrupacion-prueba')->assertNoContent();
    Event::assertDispatched(ResourceChanged::class, 2);
});

it('mantiene la respuesta HTTP y el cambio confirmado si el broadcaster falla', function () {
    $user = flowtUser();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $failure = new RuntimeException('Servidor websocket no disponible en la prueba');
    $broadcaster = Mockery::mock(Broadcaster::class);
    $broadcaster->shouldReceive('broadcast')->once()->andThrow($failure);
    $manager = app(BroadcastManager::class);
    $manager->extend('realtime-failure', fn () => $broadcaster);
    config(['broadcasting.default' => 'realtime-failure', 'broadcasting.connections.realtime-failure' => ['driver' => 'realtime-failure']]);
    $handler = Mockery::mock(ExceptionHandler::class);
    $handler->shouldReceive('report')->once()->with($failure);
    $this->app->instance(ExceptionHandler::class, $handler);

    $response = $this->postJson('/api/v1/flowt/wallets', ['name' => 'Cartera de prueba'])->assertCreated();
    $this->assertDatabaseHas('flowt_wallets', ['id' => $response->json('data.id'), 'user_id' => $user->id]);
});

it('la autorización del canal solo admite POST, con el grupo web y sin presencia ni canales públicos', function (string $channel) {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'clave-publica-sintetica',
        'broadcasting.connections.reverb.secret' => 'secreto-sintetico-solo-prueba',
        'broadcasting.connections.reverb.app_id' => 'aplicacion-sintetica',
        'broadcasting.connections.reverb.options.host' => 'localhost',
        'broadcasting.connections.reverb.options.port' => 8080,
        'broadcasting.connections.reverb.options.scheme' => 'http',
        'broadcasting.connections.reverb.options.useTLS' => false,
    ]);
    app(BroadcastManager::class)->purge('reverb');
    require base_path('routes/channels.php');
    $owner = UserFactory::new()->create();
    $this->actingAs($owner, 'web')->withSession(['session_version' => $owner->session_version]);

    $this->postJson('/broadcasting/auth', [
        'socket_id' => '123.456', 'channel_name' => str_replace('{id}', $owner->id, $channel),
    ])->assertForbidden();

    $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === 'broadcasting/auth');
    expect($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('web')
        ->and($route->excludedMiddleware())->toBe([]);
    $this->getJson('/broadcasting/auth?socket_id=123.456&channel_name=private-users.'.$owner->id)->assertStatus(405);
})->with(['presence-users.{id}', 'users.{id}', 'private-otro.{id}']);

it('rechaza socket_id inválido o no escalar en la autorización del canal con 422', function (mixed $socketId) {
    $owner = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($owner, 'web')->withSession(['session_version' => $owner->session_version]);

    $this->postJson('/broadcasting/auth', [
        'socket_id' => $socketId, 'channel_name' => 'private-users.'.$owner->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('socket_id');
})->with([
    'array' => [['x']],
    'sin punto' => ['123456'],
    'letras' => ['abc.def'],
    'vacío' => [''],
    'nulo' => [null],
]);
