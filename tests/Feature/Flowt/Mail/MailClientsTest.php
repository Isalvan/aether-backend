<?php

use Flowt\Mail\Clients\GeminiBankEmailParser;
use Flowt\Mail\Clients\RestGmailClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    mailDoubles();
    config(['services.google.client_id' => 'cliente-sintetico', 'services.google.client_secret' => 'secreto-sintetico']);
});

it('construye la autorización real con el cliente compartido y callback independiente', function () {
    $url = app(RestGmailClient::class)->authorizationUrl('estado-sintetico');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect($query['client_id'])->toBe('cliente-sintetico')->and($query['scope'])->toBe(RestGmailClient::SCOPE)
        ->and($query['redirect_uri'])->toBe(config('flowt.mail.redirect_uri'))->and($query['prompt'])->toBe('consent')
        ->and($query['access_type'])->toBe('offline')->and($query['include_granted_scopes'])->toBe('false')
        ->and($query['state'])->toBe('estado-sintetico');
    Http::assertNothingSent();
});

it('intercambia el código y consulta el perfil mediante HTTP simulado sin permisos de escritura', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'acceso-sintetico', 'refresh_token' => 'renovacion-sintetica', 'scope' => RestGmailClient::SCOPE, 'expires_in' => 3600]),
        'gmail.googleapis.com/gmail/v1/users/me/profile' => Http::response(['emailAddress' => 'buzon@example.test', 'historyId' => '42']),
    ]);
    $grant = app(RestGmailClient::class)->exchangeCode('codigo-sintetico');
    expect($grant['account'])->toBe('buzon@example.test')->and($grant['token']['refresh_token'])->toBe('renovacion-sintetica');
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['grant_type'] === 'authorization_code' && $request['redirect_uri'] === config('flowt.mail.redirect_uri'));
    Http::assertSentCount(2);
});

it('rechaza una concesión sin readonly o con permiso de escritura', function (string $scope) {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'acceso-sintetico', 'refresh_token' => 'renovacion-sintetica', 'scope' => $scope])]);
    expect(fn () => app(RestGmailClient::class)->exchangeCode('codigo-sintetico'))->toThrow(RuntimeException::class);
    Http::assertSentCount(1);
})->with(['https://www.googleapis.com/auth/gmail.modify', RestGmailClient::SCOPE.' https://www.googleapis.com/auth/gmail.modify', RestGmailClient::SCOPE.' https://www.googleapis.com/auth/gmail.labels']);

it('renueva y cifra el token recorre todas las páginas y nunca modifica mensajes', function () {
    $user = flowtUser();
    $connection = mailConfigure($user);
    $connection->update(['token' => ['access_token' => 'acceso-caducado', 'refresh_token' => 'renovacion-sintetica', 'expires_at' => now()->timestamp - 60]]);
    $pages = 0;
    Http::fake(function (ClientRequest $request) use (&$pages) {
        if ($request->url() === 'https://oauth2.googleapis.com/token') {
            return Http::response(['access_token' => 'acceso-renovado', 'expires_in' => 3600]);
        }
        $pages++;

        return Http::response($pages === 1 ? ['messages' => [['id' => 'primero']], 'nextPageToken' => 'pagina-2'] : ['messages' => [['id' => 'segundo']]]);
    });
    $ids = app(RestGmailClient::class)->listMessageIds($connection, ['avisos@banco.example.test']);
    expect($ids)->toBe(['primero', 'segundo'])->and($connection->fresh()->token['access_token'])->toBe('acceso-renovado')
        ->and($connection->fresh()->getRawOriginal('token'))->not->toContain('acceso-renovado', 'renovacion-sintetica');
    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'GET'
        && str_contains($request->url(), '/messages?') && str_contains($request['q'], 'from:avisos@banco.example.test')
        && ! str_contains($request['q'], 'is:unread') && $request->hasHeader('Authorization', 'Bearer acceso-renovado'));
    Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'modify') || str_contains($request->url(), 'trash'));
    Http::assertSentCount(3);
});

it('lee MIME anidado y valida DMARC alineado con el remitente', function () {
    $connection = mailConfigure(flowtUser());
    Http::fake(['gmail.googleapis.com/*' => Http::response([
        'id' => 'mensaje-mime', 'threadId' => 'hilo-mime', 'internalDate' => '1760000000000',
        'payload' => ['mimeType' => 'multipart/mixed', 'headers' => [
            ['name' => 'From', 'value' => 'Banco de pruebas <avisos@banco.example.test>'],
            ['name' => 'Subject', 'value' => 'Aviso de prueba'],
            ['name' => 'Authentication-Results', 'value' => 'mx.google.com; dmarc=pass header.from=banco.example.test;'],
        ], 'parts' => [['mimeType' => 'multipart/alternative', 'parts' => [
            ['mimeType' => 'text/html', 'body' => ['data' => rtrim(strtr(base64_encode('<p>Versión HTML</p>'), '+/', '-_'), '=')]],
            ['mimeType' => 'text/plain', 'body' => ['data' => rtrim(strtr(base64_encode('Compra de 12,50 EUR.'), '+/', '-_'), '=')]],
        ]]]],
    ])]);
    $message = app(RestGmailClient::class)->readMessage($connection, 'mensaje-mime');
    expect($message->body)->toBe('Compra de 12,50 EUR.')->and($message->authenticated)->toBeTrue();
});

it('solicita JSON por esquema a Gemini con la clave en cabecera y no en la URL', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([mailExtraction()])]]]]]])]);
    $movements = app(GeminiBankEmailParser::class)->parse('Texto ficticio', now()->toDateString(), 'clave-sintetica', 'gemini-3.5-flash', []);
    expect($movements[0]['amount'])->toBe('12.50');
    Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('x-goog-api-key', 'clave-sintetica')
        && ! str_contains($request->url(), 'clave-sintetica')
        && $request['generationConfig']['responseMimeType'] === 'application/json'
        && $request['generationConfig']['responseSchema']['type'] === 'ARRAY'
        && str_contains($request['systemInstruction']['parts'][0]['text'], 'NO CONFIABLE'));
});

it('no propaga cuerpos de error de proveedores en las excepciones', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => 'respuesta-confidencial-sintetica'], 500)]);
    try {
        app(GeminiBankEmailParser::class)->parse('Texto ficticio', now()->toDateString(), 'clave-sintetica', 'gemini-3.5-flash', []);
        $this->fail('Debía fallar el proveedor simulado.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('respuesta-confidencial-sintetica', 'clave-sintetica');
    }
});

it('extrae una única dirección real del remitente y rechaza encabezados From ambiguos en DMARC', function () {
    expect(RestGmailClient::senderAddress('"x@evil.test <avisos@banco.test>" <x@evil.test>'))->toBeNull()
        ->and(RestGmailClient::senderAddress('Banco <avisos@banco.test>'))->toBe('avisos@banco.test')
        ->and(RestGmailClient::senderAddress('avisos@banco.test'))->toBe('avisos@banco.test');

    $connection = mailConfigure(flowtUser());
    Http::fake(['gmail.googleapis.com/*' => Http::response([
        'id' => 'mensaje-ambiguo', 'threadId' => 'hilo-ambiguo', 'internalDate' => '1760000000000',
        'payload' => ['mimeType' => 'text/plain', 'headers' => [
            ['name' => 'From', 'value' => '"x@evil.test <avisos@banco.test>" <x@evil.test>'],
            ['name' => 'Subject', 'value' => 'Aviso'],
            ['name' => 'Authentication-Results', 'value' => 'mx.google.com; dmarc=pass header.from=evil.test;'],
        ], 'body' => ['data' => rtrim(strtr(base64_encode('Compra de 12,50 EUR.'), '+/', '-_'), '=')]],
    ])]);
    $message = app(RestGmailClient::class)->readMessage($connection, 'mensaje-ambiguo');
    expect($message->authenticated)->toBeFalse();
});
