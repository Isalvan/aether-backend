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
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([[
        'tipo' => 'gasto', 'importe' => 12.5, 'moneda' => 'EUR', 'fecha' => '2026-11-23', 'descripcion' => 'Comercio', 'confianza' => 'alta',
        'es_retirada_efectivo' => false, 'categoria_sugerida' => 'alimentacion', 'categoria_confianza' => 'media', 'renta_tipo' => 'ninguno',
    ]])]]]]]])]);
    $movements = app(GeminiBankEmailParser::class)->parse('Texto ficticio', 'Mon, 23 Nov 2026 10:00:00 +0100', 'clave-sintetica', 'models/gemini-3.5-flash', ['alimentacion' => '0198d1c2-0000-7000-8000-000000000001']);
    expect($movements[0])->toMatchArray(['kind' => 'expense', 'amount' => '12.5', 'confidence' => 100, 'date' => '2026-11-23',
        'category_id' => '0198d1c2-0000-7000-8000-000000000001', 'category_confidence' => 'media', 'tax_kind' => 'none', 'cash_withdrawal' => false]);
    Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('x-goog-api-key', 'clave-sintetica')
        && ! str_contains($request->url(), 'clave-sintetica')
        && str_contains($request->url(), 'models/gemini-3.5-flash:generateContent')
        && $request['generationConfig']['responseMimeType'] === 'application/json'
        && $request['generationConfig']['responseSchema']['type'] === 'ARRAY'
        && str_starts_with($request['systemInstruction']['parts'][0]['text'], "You are Flowt's bank transaction extraction engine.")
        && str_contains($request['contents'][0]['parts'][0]['text'], '<email_date>Mon, 23 Nov 2026 10:00:00 +0100</email_date>'));
});

it('traduce la respuesta de Gemini como Flowt: confianza, categorías de la dirección contraria, Renta y Trade Republic', function () {
    $categories = ['alimentacion' => '0198d1c2-0000-7000-8000-000000000001', 'nomina' => '0198d1c2-0000-7000-8000-000000000002'];
    $item = ['tipo' => 'ingreso', 'importe' => 100, 'fecha' => '2026-11-23', 'descripcion' => 'X', 'confianza' => 'media', 'categoria_sugerida' => 'alimentacion', 'renta_tipo' => 'intereses'];
    expect(GeminiBankEmailParser::movement($item, $categories))->toMatchArray(['kind' => 'income', 'amount' => '100.0', 'confidence' => 70, 'category_id' => null, 'tax_kind' => 'interest'])
        ->and(GeminiBankEmailParser::movement(['confianza' => 'baja', 'categoria_sugerida' => 'sin_categorizar'] + $item, $categories)['confidence'])->toBe(40)
        ->and(GeminiBankEmailParser::movement(['renta_tipo' => 'ninguno'] + $item, $categories, tradeRepublic: true)['kind'])->toBe('expense')
        ->and(GeminiBankEmailParser::movement(['tipo' => 'ingreso', 'categoria_sugerida' => 'nomina'] + $item, $categories)['category_id'])->toBe('0198d1c2-0000-7000-8000-000000000002')
        ->and(GeminiBankEmailParser::movement(array_diff_key($item, ['renta_tipo' => 1]), $categories))->not->toHaveKey('tax_kind');
});

it('aplica la regla de Trade Republic sobre el texto enviado', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([['tipo' => 'ingreso', 'importe' => 5, 'confianza' => 'alta']])]]]]]])]);
    expect(app(GeminiBankEmailParser::class)->parse('Aviso de Trade Republic: 5,00 €', 'Mon, 23 Nov 2026 10:00:00 +0100', 'k', 'gemini-3.5-flash', [])[0]['kind'])->toBe('expense');
});

it('respeta en Trade Republic los ingresos claros y fuerza a gasto el resto', function (array $item, string $expected) {
    expect(GeminiBankEmailParser::movement($item + ['importe' => 5, 'confianza' => 'alta'], [], tradeRepublic: true)['kind'])->toBe($expected);
})->with([
    'intereses por la Renta' => [['tipo' => 'ingreso', 'descripcion' => 'Trade Republic', 'renta_tipo' => 'intereses'], 'income'],
    'dividendos por la Renta' => [['tipo' => 'ingreso', 'descripcion' => 'Trade Republic', 'renta_tipo' => 'dividendos'], 'income'],
    'venta por la Renta' => [['tipo' => 'ingreso', 'descripcion' => 'Trade Republic', 'renta_tipo' => 'venta_inversion'], 'income'],
    'intereses por el concepto' => [['tipo' => 'ingreso', 'descripcion' => 'Pago de intereses'], 'income'],
    'devolución de una compra' => [['tipo' => 'ingreso', 'descripcion' => 'Devolución Amazon'], 'income'],
    'ingreso sin motivo claro' => [['tipo' => 'ingreso', 'descripcion' => 'Mercadona', 'renta_tipo' => 'ninguno'], 'expense'],
    'compra de inversión' => [['tipo' => 'ingreso', 'descripcion' => 'Plan de ahorro', 'renta_tipo' => 'compra_inversion'], 'expense'],
    'gasto con concepto de interés' => [['tipo' => 'gasto', 'descripcion' => 'Intereses del préstamo'], 'expense'],
]);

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

it('acepta la alineación relajada de DMARC con el dominio principal y nada más', function (string $from, string $verified, bool $expected) {
    $connection = mailConfigure(flowtUser());
    Http::fake(['gmail.googleapis.com/*' => Http::response([
        'id' => 'mensaje-relajado', 'threadId' => 'hilo-relajado', 'internalDate' => '1760000000000',
        'payload' => ['mimeType' => 'text/plain', 'headers' => [
            ['name' => 'From', 'value' => "Aviso <{$from}>"],
            ['name' => 'Subject', 'value' => 'Aviso'],
            ['name' => 'Authentication-Results', 'value' => "mx.google.com; dkim=pass; spf=pass; dmarc=pass (p=REJECT sp=REJECT dis=NONE) header.from={$verified}"],
        ], 'body' => ['data' => rtrim(strtr(base64_encode('Compra de 7,00 EUR.'), '+/', '-_'), '=')]],
    ])]);
    expect(app(RestGmailClient::class)->readMessage($connection, 'mensaje-relajado')->authenticated)->toBe($expected);
})->with([
    'subdominio del dominio validado' => ['no-reply@notifica.banco.test', 'banco.test', true],
    'mismo dominio' => ['no-reply@banco.test', 'banco.test', true],
    'mayúsculas' => ['no-reply@Notifica.Banco.Test', 'banco.test', true],
    'dominio distinto que termina igual' => ['no-reply@malobanco.test', 'banco.test', false],
    'dominio validado de un solo nivel' => ['no-reply@banco.test', 'test', false],
    'el validado es subdominio del remitente' => ['no-reply@banco.test', 'notifica.banco.test', false],
]);

it('solo autentica un resultado DMARC válido de la primera cabecera de Gmail', function (string $results, bool $expected) {
    $connection = mailConfigure(flowtUser());
    Http::fake(['gmail.googleapis.com/*' => Http::response([
        'id' => 'mensaje-dmarc', 'internalDate' => '1760000000000',
        'payload' => ['mimeType' => 'text/plain', 'headers' => [
            ['name' => 'From', 'value' => 'avisos@banco.test'],
            ['name' => 'Authentication-Results', 'value' => $results],
            ['name' => 'Authentication-Results', 'value' => 'mx.google.com; dmarc=pass header.from=banco.test'],
        ], 'body' => ['data' => base64_encode('Aviso de prueba')]],
    ])]);

    expect(app(RestGmailClient::class)->readMessage($connection, 'mensaje-dmarc')->authenticated)->toBe($expected);
})->with([
    'resultado en mailfrom' => ['mx.google.com; spf=pass smtp.mailfrom=dmarc=pass@atacante.test; dmarc=fail header.from=banco.test', false],
    'DMARC válido con comentarios anidados' => ['mx.google.com; dmarc=pass (p=REJECT (nota; header.from=otro.test)) header.from=banco.test', true],
    'DMARC falso en comentario anidado' => ['mx.google.com; spf=pass (nota (interna); dmarc=pass header.from=banco.test; ); dmarc=fail header.from=banco.test', false],
    'dominio en otra cláusula' => ['mx.google.com; dmarc=pass header.from=otro.test; dmarc=fail header.from=banco.test', false],
    'resultado dentro de un valor entre comillas' => ['mx.google.com; spf=pass smtp.mailfrom="x; dmarc=pass header.from=banco.test; y"@atacante.test', false],
    'dominio oculto dentro de un comentario' => ['mx.google.com; dmarc=pass (header.from=banco.test) header.from=otro.test', false],
]);
