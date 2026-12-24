<?php

use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Contracts\GmailClient;
use Flowt\Mail\Exceptions\GmailAccessRevoked;
use Flowt\Mail\Models\BankEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    $this->connection->update([
        'token' => ['access_token' => 'acceso-sintetico', 'refresh_token' => 'renovacion-sintetica', 'expires_at' => now()->timestamp - 10],
        'watch_history_id' => '456', 'watch_expires_at' => now()->addDays(3),
    ]);
    config(['services.google.client_id' => 'cliente-sintetico', 'services.google.client_secret' => 'secreto-sintetico']);
});

it('desconecta la cuenta y lo deja en el log cuando Google rechaza la renovación', function () {
    Log::spy();
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);
    $cursor = $this->connection->last_read_at->toISOString();

    expect(fn () => app(RestGmailClient::class)->listMessageIds($this->connection, ['avisos@banco.example.test']))
        ->toThrow(GmailAccessRevoked::class, 'Vuelve a conectar Gmail.');

    $connection = $this->connection->fresh();
    expect($connection->status)->toBe('disconnected')
        ->and($connection->token)->toBeNull()
        ->and($connection->watch_history_id)->toBeNull()
        ->and($connection->watch_expires_at)->toBeNull()
        // Al reconectar la misma cuenta se recupera desde aquí.
        ->and($connection->last_read_at->toISOString())->toBe($cursor);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'retiró el acceso')
        && $context === ['connection_id' => $this->connection->id]);
    Http::assertSentCount(1);
});

it('no desconecta por un fallo pasajero de Google al renovar', function (int $status, array $body) {
    Http::fake(['oauth2.googleapis.com/token' => Http::response($body, $status)]);

    expect(fn () => app(RestGmailClient::class)->listMessageIds($this->connection, ['avisos@banco.example.test']))
        ->toThrow(RuntimeException::class, 'No se pudo completar la petición a Gmail.');

    expect($this->connection->fresh()->status)->toBe('active')
        ->and($this->connection->fresh()->token['refresh_token'])->toBe('renovacion-sintetica');
})->with([
    'error del servidor' => [500, ['error' => 'internal_failure']],
    'otra petición inválida' => [400, ['error' => 'invalid_request']],
    'límite' => [429, []],
]);

it('tras la desconexión el sondeo deja de fallar y no vuelve a llamar a Google', function () {
    app()->instance(GmailClient::class, app(RestGmailClient::class));
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

    $this->artisan('flowt:mail:sync')->assertFailed();
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect($this->connection->fresh()->status)->toBe('disconnected')
        ->and(BankEmail::query()->count())->toBe(0);
    Http::assertSentCount(1);
});

it('registra la clase del error, sin su mensaje, cuando el sondeo no puede consultar Gmail', function () {
    Log::spy();
    $this->gmail->failListing = true;

    $this->artisan('flowt:mail:sync')->assertFailed();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'No se pudo buscar avisos nuevos en Gmail.'
        && $context['connection_id'] === $this->connection->id && is_string($context['error']) && ! str_contains($context['error'], ' '));
});

it('registra la cuenta cuyo watch no se pudo renovar', function () {
    config(['flowt.mail.pubsub_topic' => 'projects/proyecto-pruebas/topics/gmail']);
    Log::spy();
    app()->instance(GmailClient::class, app(RestGmailClient::class));
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $this->connection->update(['watch_expires_at' => now()->addDay()]);

    $this->artisan('flowt:mail:watch-renew')->assertFailed();

    // La renovación va dentro de la transacción de WatchGmailMailbox: la baja la deja el siguiente sondeo.
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'No se pudo renovar la vigilancia de Gmail de una cuenta.'
        && $context['connection_id'] === $this->connection->id);
});
