<?php

use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

it('entrega solo la clave pública configurada con sesión válida y sin caché', function () {
    config([
        'platform.console.enabled' => true,
        'broadcasting.connections.reverb.key' => 'clave-publica-sintetica',
        'broadcasting.connections.reverb.secret' => 'secreto-sintetico-no-publicable',
    ]);
    $this->getJson('/console/realtime-config')->assertUnauthorized();
    $user = UserFactory::new()->create();
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->withSession(['session_version' => $user->session_version]);
    $response = $this->getJson('/console/realtime-config')->assertOk()->assertExactJson(['key' => 'clave-publica-sintetica']);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->getContent())->not->toContain('secreto-sintetico-no-publicable');
});

it('oculta la configuración de tiempo real al desactivar la consola o salir de local y pruebas', function () {
    config(['platform.console.enabled' => false]);
    $this->getJson('/console/realtime-config')->assertNotFound();
    config(['platform.console.enabled' => true]);
    $this->app['env'] = 'production';
    $this->getJson('/console/realtime-config')->assertNotFound();
});

it('sirve los controles y permite únicamente el script fijado y el websocket local en CSP', function () {
    config(['platform.console.enabled' => true]);
    $response = $this->get('/console')->assertOk();
    $html = file_get_contents(resource_path('console/index.html'));
    foreach (['nav-item-realtime', 'view-realtime', 'btn-realtime-connect', 'btn-realtime-disconnect', 'btn-realtime-clear', 'realtime-status', 'realtime-events'] as $id) {
        expect($html)->toContain('id="'.$id.'"');
    }
    expect($response->headers->get('Content-Security-Policy'))
        ->toContain('https://cdnjs.cloudflare.com/ajax/libs/pusher/8.4.0/pusher.min.js', "connect-src 'self' ws://localhost:8080");
});
