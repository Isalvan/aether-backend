<?php

use Flowt\Mail\Clients\RestPubSubClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    Http::preventStrayRequests();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $this->privateKey = $pem;
    $this->publicKey = openssl_pkey_get_details($key)['key'];
    $this->credentialsPath = tempnam(sys_get_temp_dir(), 'flowt-pubsub-test-');
    file_put_contents($this->credentialsPath, json_encode([
        'type' => 'service_account', 'client_email' => 'lector@proyecto-pruebas.iam.gserviceaccount.com',
        'private_key' => $pem, 'token_uri' => 'https://destino-no-confiable.example.test/token',
    ], JSON_THROW_ON_ERROR));
    config(['flowt.mail.pubsub_credentials' => $this->credentialsPath]);
    $this->subscription = 'projects/proyecto-pruebas/subscriptions/gmail';
});

afterEach(function () {
    if (is_file($this->credentialsPath)) {
        unlink($this->credentialsPath);
    }
});

it('firma JWT RS256 obtiene un token en destino fijo y ejecuta pull y ack por REST', function () {
    $this->freezeTime();
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'token-servicio-sintetico', 'expires_in' => 3600]),
        'pubsub.googleapis.com/v1/*:pull' => Http::response(['receivedMessages' => [
            ['ackId' => 'recibo-sintetico', 'message' => ['data' => base64_encode('{"emailAddress":"buzon@example.test","historyId":"123"}')]],
        ]]),
        'pubsub.googleapis.com/v1/*:acknowledge' => Http::response([]),
    ]);
    $client = app(RestPubSubClient::class);
    $messages = $client->pull($this->subscription);
    $client->acknowledge($this->subscription, $messages[0]->ackId);
    expect($messages)->toHaveCount(1)->and($messages[0]->ackId)->toBe('recibo-sintetico');
    Http::assertSent(function (ClientRequest $request): bool {
        if ($request->url() !== 'https://oauth2.googleapis.com/token') {
            return false;
        }
        expect($request['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer');
        [$header, $claims, $signature] = explode('.', $request['assertion']);
        $decode = fn (string $value): string => base64_decode(strtr($value, '-_', '+/'));
        expect(json_decode($decode($header), true))->toBe(['alg' => 'RS256', 'typ' => 'JWT']);
        expect(json_decode($decode($claims), true))->toBe([
            'iss' => 'lector@proyecto-pruebas.iam.gserviceaccount.com', 'scope' => 'https://www.googleapis.com/auth/pubsub',
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => now()->timestamp, 'exp' => now()->timestamp + 3600,
        ]);
        expect(openssl_verify($header.'.'.$claims, $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256))->toBe(1);
        expect($request['assertion'])->not->toContain('PRIVATE KEY');

        return true;
    });
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://pubsub.googleapis.com/v1/'.$this->subscription.':pull'
        && $request['maxMessages'] === 1 && $request->hasHeader('Authorization', 'Bearer token-servicio-sintetico'));
    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), ':acknowledge') && $request['ackIds'] === ['recibo-sintetico']);
    Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'destino-no-confiable')
        || str_contains($request->url(), 'token-servicio-sintetico'));
    // La misma instancia reutiliza el token para ack.
    Http::assertSentCount(3);
});

it('renueva el token antes de caducar y no lo renueva entre peticiones vigentes', function () {
    $this->freezeTime();
    Http::fake([
        'oauth2.googleapis.com/token' => Http::sequence()
            ->push(['access_token' => 'token-primero', 'expires_in' => 3600])
            ->push(['access_token' => 'token-segundo', 'expires_in' => 3600]),
        'pubsub.googleapis.com/*' => Http::response([]),
    ]);
    $client = app(RestPubSubClient::class);
    $client->pull($this->subscription);
    $client->pull($this->subscription);
    Http::assertSentCount(3);
    $this->travel(3541)->seconds();
    $client->pull($this->subscription);
    Http::assertSentCount(5);
    Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'pubsub.googleapis.com')
        && $request->hasHeader('Authorization', 'Bearer token-segundo'));
});

it('reintenta una sola vez con token nuevo tras recibir 401', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::sequence()
            ->push(['access_token' => 'token-primero', 'expires_in' => 3600])
            ->push(['access_token' => 'token-segundo', 'expires_in' => 3600]),
        'pubsub.googleapis.com/*' => Http::sequence()->push(['error' => 'token-confidencial-sintetico'], 401)->push([]),
    ]);
    expect(app(RestPubSubClient::class)->pull($this->subscription))->toBe([]);
    Http::assertSentCount(4);
});

it('acota el lote a diez mensajes y devuelve un lote vacío cuando no hay avisos', function () {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'token-servicio-sintetico', 'expires_in' => 3600]),
        'pubsub.googleapis.com/*' => Http::response([]),
    ]);
    expect(app(RestPubSubClient::class)->pull($this->subscription, 500))->toBe([]);
    Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), ':pull') && $request['maxMessages'] === 10);
});

it('rechaza rutas de suscripción inválidas antes de leer credenciales o llamar a la red', function (string $subscription) {
    expect(fn () => app(RestPubSubClient::class)->pull($subscription))->toThrow(RuntimeException::class, 'La suscripción Pub/Sub no tiene un formato válido.');
    Http::assertNothingSent();
})->with(['', 'https://otro.example.test', 'projects/proyecto/topics/tema', 'projects/proyecto/subscriptions/sub?token=secreto']);

it('no revela la ruta ni el contenido de credenciales ausentes o inválidas', function (string $case) {
    if ($case === 'ausente') {
        config(['flowt.mail.pubsub_credentials' => $this->credentialsPath.'-inexistente']);
    } elseif ($case === 'json') {
        file_put_contents($this->credentialsPath, 'clave-privada-confidencial-sintetica no JSON');
    } else {
        file_put_contents($this->credentialsPath, json_encode([
            'type' => 'service_account', 'client_email' => 'lector@example.test', 'private_key' => 'clave-privada-confidencial-sintetica',
        ], JSON_THROW_ON_ERROR));
    }
    Log::spy();
    try {
        app(RestPubSubClient::class)->pull($this->subscription);
        $this->fail('Debía rechazar las credenciales de pruebas.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('No se pudo completar la petición a Pub/Sub.')
            ->not->toContain($this->credentialsPath, 'clave-privada-confidencial-sintetica')
            ->and($exception->getPrevious())->toBeNull();
    }
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
    Http::assertNothingSent();
})->with(['ausente', 'json', 'clave']);

it('elimina claves tokens y cuerpos de error de las excepciones de proveedores y transporte', function (string $stage) {
    Log::spy();
    $privateKey = $this->privateKey;
    Http::fake(function (ClientRequest $request) use ($stage, $privateKey) {
        $tokenRequest = $request->url() === 'https://oauth2.googleapis.com/token';
        if ($tokenRequest && $stage === 'oauth') {
            return Http::response(['error' => 'token-confidencial-sintetico '.$privateKey], 400);
        }
        if (($tokenRequest && $stage === 'transporte oauth') || (! $tokenRequest && $stage === 'transporte pubsub')) {
            throw new ConnectionException('token-confidencial-sintetico '.$privateKey);
        }

        return $tokenRequest
            ? Http::response(['access_token' => 'token-confidencial-sintetico', 'expires_in' => 3600])
            : Http::response(['error' => 'token-confidencial-sintetico '.$privateKey], 403);
    });
    try {
        app(RestPubSubClient::class)->pull($this->subscription);
        $this->fail('Debía fallar el proveedor de pruebas.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('No se pudo completar la petición a Pub/Sub.')
            ->not->toContain('token-confidencial-sintetico', 'PRIVATE KEY', $this->credentialsPath)
            ->and($exception->getPrevious())->toBeNull();
    }
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
})->with(['oauth', 'pubsub', 'transporte oauth', 'transporte pubsub']);

it('rechaza una respuesta OAuth que no contiene un token utilizable', function (array $response) {
    Http::fake(['oauth2.googleapis.com/token' => Http::response($response)]);
    expect(fn () => app(RestPubSubClient::class)->pull($this->subscription))->toThrow(RuntimeException::class);
    Http::assertSentCount(1);
})->with([
    'sin token' => [['expires_in' => 3600]],
    'token vacío' => [['access_token' => '', 'expires_in' => 3600]],
    'sin caducidad' => [['access_token' => 'sintetico']],
    'caducado' => [['access_token' => 'sintetico', 'expires_in' => 0]],
]);
