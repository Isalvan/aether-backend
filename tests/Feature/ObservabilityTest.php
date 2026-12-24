<?php

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Platform\Events\Correlation;
use Platform\System\Observability\SentryScrubber;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\UserDataBag;

afterEach(function () {
    Correlation::forget();
});

it('removes request bodies, cookies, session headers and query strings before sending to Sentry', function () {
    $event = Event::createEvent();
    $event->setRequest([
        'method' => 'POST',
        'url' => 'https://api.example.test/api/v1/auth/google/callback?code=synthetic-oauth-code&state=abc',
        'query_string' => 'code=synthetic-oauth-code',
        'data' => ['email' => 'persona@example.test', 'password' => 'synthetic-password'],
        'cookies' => ['aether_session' => 'synthetic-session'],
        'headers' => [
            'Cookie' => ['aether_session=synthetic-session'],
            'Authorization' => ['Bearer synthetic'],
            'X-XSRF-TOKEN' => ['synthetic-xsrf'],
            'User-Agent' => ['Pest'],
            'Accept' => ['application/json'],
        ],
    ]);

    $request = SentryScrubber::beforeSend($event)->getRequest();

    expect($request)->toHaveKeys(['method', 'url', 'headers'])
        ->and($request['url'])->toBe('https://api.example.test/api/v1/auth/google/callback')
        ->and(array_keys($request['headers']))->toEqualCanonicalizing(['User-Agent', 'Accept'])
        ->and(json_encode($request))->not->toContain('synthetic');
});

it('keeps only the internal identifier of the user', function () {
    $event = Event::createEvent();
    $user = UserDataBag::createFromArray([
        'id' => '01900000-0000-7000-8000-000000000001', 'email' => 'persona@example.test',
        'username' => 'Persona', 'ip_address' => '203.0.113.9', 'name' => 'Persona Real',
    ]);
    $event->setUser($user);

    $scrubbed = SentryScrubber::beforeSend($event)->getUser();

    expect($scrubbed->getId())->toBe('01900000-0000-7000-8000-000000000001')
        ->and($scrubbed->getEmail())->toBeNull()
        ->and($scrubbed->getUsername())->toBeNull()
        ->and($scrubbed->getIpAddress())->toBeNull()
        ->and($scrubbed->getMetadata())->toBe([]);
});

it('masks emails and secrets in messages, drops local variables, extra data and breadcrumb metadata', function () {
    $uuid = '01900000-0000-7000-8000-000000000002';
    $secret = str_repeat('a1B2', 16);
    $frame = new Frame('handle', 'src/Example.php', 10);
    $frame->setVars(['password' => 'synthetic-password']);
    $exception = new ExceptionDataBag(new RuntimeException("Fallo con persona@example.test, token {$secret} y cuenta {$uuid}"), new Stacktrace([$frame]));
    $event = Event::createEvent();
    $event->setExceptions([$exception]);
    $event->setMessage('Aviso para otra@example.test');
    $event->setExtra(['model' => ['email' => 'persona@example.test']]);
    $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'sql.query', 'select * from users where email = persona@example.test', ['bindings' => ['persona@example.test']])]);

    $scrubbed = SentryScrubber::beforeSend($event);
    $value = $scrubbed->getExceptions()[0]->getValue();

    expect($value)->not->toContain('persona@example.test')->not->toContain($secret)->toContain($uuid)
        ->and($scrubbed->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars())->toBe([])
        ->and($scrubbed->getMessage())->not->toContain('otra@example.test')
        ->and($scrubbed->getExtra())->toBe([])
        ->and($scrubbed->getBreadcrumbs()[0]->getMetadata())->toBe([])
        ->and($scrubbed->getBreadcrumbs()[0]->getMessage())->not->toContain('persona@example.test');
});

it('AETHER-ERRORES-2: no envía a Sentry importes, correos ni datos de salud', function (string $message, string $expected) {
    $event = Event::createEvent();
    $event->setExceptions([new ExceptionDataBag(new RuntimeException($message))]);
    $event->setMessage($message);
    $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', $message)]);

    $scrubbed = SentryScrubber::beforeSend($event);

    expect($scrubbed->getExceptions()[0]->getValue())->toBe($expected)
        ->and($scrubbed->getMessage())->toBe($expected)
        ->and($scrubbed->getBreadcrumbs()[0]->getMessage())->toBe($expected);
})->with([
    'consulta con sus valores' => [
        "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(persona@example.test) already exists. (Connection: pgsql, SQL: insert into \"movements\" (\"amount\", \"concept\") values (1234.56, Farmacia))",
        'SQLSTATE[23505]: Unique violation: # ERROR:  duplicate key value violates unique constraint "users_email_unique"',
    ],
    'valor mal escrito' => [
        'SQLSTATE[22P02]: ERROR:  invalid input syntax for type integer: "Farmacia" (Connection: pgsql, SQL: select 1)',
        'SQLSTATE[22P02]: ERROR:  invalid input syntax for type integer: [filtrado]',
    ],
    'importe' => ['La hucha «Viaje» no tiene 1.234,56 € para persona@example.test', 'La hucha [filtrado] no tiene # € para [filtrado]'],
    'salud' => ['Pulso 182 y peso 71.5 fuera de rango', 'Pulso # y peso # fuera de rango'],
    'clase del código' => ["Class 'Flowt\\Mail\\Reader' not found", "Class 'Flowt\\Mail\\Reader' not found"],
]);

it('tags the event with the correlation identifier of the request', function () {
    $id = (string) Str::uuid7();
    Correlation::set($id);

    expect(SentryScrubber::beforeSend(Event::createEvent())->getTags())->toMatchArray(['correlation_id' => $id]);
});

it('is wired in the Sentry configuration and never sends personal data by default', function () {
    expect(config('sentry.send_default_pii'))->toBeFalse()
        ->and(config('sentry.before_send'))->toBe([SentryScrubber::class, 'beforeSend'])
        ->and(config('sentry.before_send_transaction'))->toBe([SentryScrubber::class, 'beforeSendTransaction'])
        ->and(config('sentry.before_breadcrumb'))->toBe([SentryScrubber::class, 'beforeBreadcrumb'])
        ->and(config('sentry.breadcrumbs.sql_bindings'))->toBeFalse();
});

it('returns a correlation identifier on every response and accepts a valid incoming one', function () {
    $generated = $this->getJson('/api/v1/health')->headers->get('X-Correlation-Id');
    expect(Str::isUuid($generated))->toBeTrue();

    Correlation::forget();
    $incoming = (string) Str::uuid7();
    $this->getJson('/api/v1/health', ['X-Correlation-Id' => $incoming])->assertHeader('X-Correlation-Id', $incoming);
});

it('ignores an incoming correlation identifier that is not a UUID', function () {
    $response = $this->getJson('/api/v1/health', ['X-Correlation-Id' => "inyectado\nen-el-log"]);

    expect(Str::isUuid($response->headers->get('X-Correlation-Id')))->toBeTrue();
});

it('adds the correlation identifier to the log context', function () {
    $this->getJson('/api/v1/health');

    expect(Str::isUuid(Context::get('correlation_id')))->toBeTrue();
});

it('reports the deployed version and never leaks the reason of a failed dependency', function () {
    config(['app.version' => '9.9.9-test', 'platform.events.connection.host' => 'host-interno-inexistente.invalid', 'platform.events.connection.port' => 1]);

    $response = $this->getJson('/api/v1/health');

    $response->assertStatus(503)
        ->assertJsonPath('status', 'error')
        ->assertJsonPath('version', '9.9.9-test')
        ->assertJsonPath('services.database.status', 'ok')
        ->assertExactJson([
            'status' => 'error', 'timestamp' => $response->json('timestamp'), 'version' => '9.9.9-test',
            'services' => ['database' => ['status' => 'ok', 'driver' => 'postgresql'], 'redis' => ['status' => 'ok'], 'rabbitmq' => ['status' => 'error']],
        ]);
    expect($response->getContent())->not->toContain('host-interno-inexistente');
});
