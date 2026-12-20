<?php

use Flowt\Mail\Actions\WatchGmailMailbox;
use Flowt\Mail\Clients\RestGmailClient;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Platform\Identity\Actions\DeleteUser;
use Platform\Identity\Actions\DisableUser;
use Platform\Identity\Enums\UserStatus;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail] = mailDoubles();
    config(['flowt.mail.pubsub_topic' => 'projects/proyecto-pruebas/topics/gmail', 'flowt.mail.return_url' => '/console']);
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->owner = flowtUser();
    mailLogin($this, $this->owner);
});

it('activa watch al conectar solo cuando hay tema y guarda el cursor y la caducidad UTC', function (bool $configured) {
    $this->freezeTime();
    if (! $configured) {
        config(['flowt.mail.pubsub_topic' => null]);
    }
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $this->gmail->state, 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=connected');
    $connection = MailConnection::query()->sole();
    expect($this->gmail->watches)->toHaveCount($configured ? 1 : 0)
        ->and($connection->watch_history_id)->toBe($configured ? '456' : null)
        ->and($connection->watch_expires_at?->timestamp)->toBe($configured ? now()->addDays(7)->timestamp : null)
        ->and($connection->last_history_id)->toBe('123');
    if ($configured) {
        expect($this->gmail->watches[0])->toBe(['user_id' => $this->owner->id, 'topic' => 'projects/proyecto-pruebas/topics/gmail']);
    }
    Http::assertNothingSent();
})->with(['con tema' => [true], 'sin tema' => [false]]);

it('mantiene el sondeo si falla watch y lo reintenta mediante la renovación', function () {
    $this->gmail->failWatch = true;
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $this->gmail->state, 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=connected');
    expect(MailConnection::query()->sole()->status)->toBe('active')
        ->and(MailConnection::query()->sole()->token)->not->toBeNull()
        ->and(MailConnection::query()->sole()->watch_expires_at)->toBeNull();
    $this->artisan('flowt:mail:watch-renew')->assertFailed();
    $this->gmail->failWatch = false;
    $this->artisan('flowt:mail:watch-renew')->assertSuccessful();
    expect(MailConnection::query()->sole()->watch_history_id)->toBe('456');
});

it('renueva solo las vigilancias sin fecha o que caducan en menos de dos días', function (int $seconds, bool $renew) {
    $this->freezeTime();
    $connection = mailConfigure($this->owner);
    $connection->update(['watch_history_id' => 'anterior', 'watch_expires_at' => $seconds === 0 ? null : now()->addSeconds($seconds)]);
    $this->artisan('flowt:mail:watch-renew')->assertSuccessful();
    expect($this->gmail->watches)->toHaveCount($renew ? 1 : 0)
        ->and($connection->fresh()->watch_history_id)->toBe($renew ? '456' : 'anterior');
})->with([
    'sin vigilancia' => [0, true], 'caducada' => [-60, true], 'a punto de caducar' => [172799, true],
    'exactamente dos días' => [172800, false], 'todavía vigente' => [432000, false],
]);

it('no renueva cuentas desconectadas sin token ni cuando falta el tema', function (string $case) {
    $connection = mailConfigure($this->owner);
    if ($case === 'desconectada') {
        $connection->update(['status' => 'disconnected']);
    } elseif ($case === 'sin token') {
        $connection->update(['token' => null]);
    } else {
        config(['flowt.mail.pubsub_topic' => '']);
    }
    $this->artisan('flowt:mail:watch-renew')->assertSuccessful();
    expect($this->gmail->watches)->toBe([]);
    expect(app(WatchGmailMailbox::class)->execute($connection))->toBeFalse();
})->with(['desconectada', 'sin token', 'sin tema']);

it('omite la renovación de Gmail sin una cuenta activa con acceso a Flowt', function (bool $disabled) {
    $user = $disabled ? flowtUser(['status' => UserStatus::DISABLED]) : userWithoutFlowt();
    $connection = mailConfigure($user);

    $this->artisan('flowt:mail:watch-renew')->assertSuccessful();

    expect($this->gmail->watches)->toBe([])
        ->and($connection->fresh()->watch_expires_at)->toBeNull();
})->with(['usuario deshabilitado' => [true], 'usuario sin acceso a Flowt' => [false]]);

it('desactiva el correo y desconecta Gmail al dar de baja la cuenta', function (string $action, bool $failStop) {
    $connection = mailConfigure($this->owner);
    $connection->update(['watch_history_id' => '456', 'watch_expires_at' => now()->addDays(7), 'last_history_id' => '123']);
    $email = mailRecord($this->owner);
    $other = flowtUser();
    $otherConnection = mailConfigure($other);
    $this->gmail->failStop = $failStop;

    app($action)->execute($this->owner);

    $connection->refresh();
    expect($connection->status)->toBe('disconnected')
        ->and($connection->token)->toBeNull()
        ->and($connection->watch_expires_at)->toBeNull()
        ->and($connection->watch_history_id)->toBeNull()
        ->and($connection->last_history_id)->toBe('123')
        ->and($email->fresh())->not->toBeNull()
        ->and(MailSettings::forUser($this->owner->id)->enabled)->toBeFalse()
        ->and($this->gmail->stops)->toBe([$this->owner->id])
        ->and($this->gmail->watches)->toBe([['user_id' => $other->id, 'topic' => 'projects/proyecto-pruebas/topics/gmail']])
        ->and($otherConnection->fresh()->status)->toBe('active')
        ->and(MailSettings::forUser($other->id)->enabled)->toBeTrue();
})->with([
    'deshabilitar' => [DisableUser::class, false],
    'eliminar incluso si falla Google' => [DeleteUser::class, true],
]);

it('detiene watch al desconectar y borra sus datos sin afectar al historial', function () {
    $connection = mailConfigure($this->owner);
    $connection->update(['watch_history_id' => '456', 'watch_expires_at' => now()->addDays(7), 'last_history_id' => '123']);
    $email = mailRecord($this->owner);
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    expect($this->gmail->stops)->toBe([$this->owner->id])->and($connection->fresh()->token)->toBeNull()
        ->and($connection->fresh()->watch_expires_at)->toBeNull()->and($connection->fresh()->watch_history_id)->toBeNull()
        ->and($connection->fresh()->last_history_id)->toBe('123');
    $this->getJson('/api/v1/flowt/mail/emails/'.$email->id)->assertOk();
});

it('desconecta localmente aunque users stop falle y no llama a Google sin tema', function (bool $configured) {
    $connection = mailConfigure($this->owner);
    $this->gmail->failStop = true;
    if (! $configured) {
        config(['flowt.mail.pubsub_topic' => null]);
    }
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    expect($connection->fresh()->status)->toBe('disconnected')->and($connection->fresh()->token)->toBeNull()
        ->and($this->gmail->stops)->toHaveCount($configured ? 1 : 0);
})->with([true, false]);

it('repone la vigilancia de otra conexión activa al desconectar un buzón compartido', function () {
    $connection = mailConfigure($this->owner);
    $other = flowtUser();
    $otherConnection = mailConfigure($other);
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    expect($this->gmail->stops)->toBe([$this->owner->id])
        ->and($this->gmail->watches)->toBe([['user_id' => $other->id, 'topic' => 'projects/proyecto-pruebas/topics/gmail']])
        ->and($connection->fresh()->status)->toBe('disconnected')->and($otherConnection->fresh()->watch_history_id)->toBe('456');
});

it('renueva watch también al reconectar la misma cuenta sin alterar el inicio de lectura', function () {
    $connection = mailConfigure($this->owner);
    $started = now()->subDays(20)->startOfSecond();
    $connection->update(['read_from_at' => $started, 'watch_expires_at' => now()->addDays(5)]);
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $this->gmail->state, 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=connected');
    expect($this->gmail->watches)->toHaveCount(1)->and($this->gmail->stops)->toBe([])
        ->and($connection->fresh()->read_from_at->timestamp)->toBe($started->timestamp);
});

it('detiene la cuenta anterior y repone sus otras conexiones cuando cambia el buzón', function () {
    $connection = mailConfigure($this->owner);
    $connection->update(['gmail_account' => 'anterior@example.test']);
    $other = flowtUser();
    $otherConnection = mailConfigure($other);
    $otherConnection->update(['gmail_account' => 'anterior@example.test']);
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $this->gmail->state, 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=connected');
    expect($this->gmail->stops)->toBe([$this->owner->id])->and($this->gmail->watches)->toHaveCount(2)
        ->and($connection->fresh()->gmail_account)->toBe('buzon@example.test')
        ->and($otherConnection->fresh()->watch_history_id)->toBe('456');
});

it('envía users watch solo para INBOX y permite detenerlo con respuesta vacía', function () {
    $this->freezeTime();
    $connection = mailConfigure($this->owner);
    Http::fake([
        'gmail.googleapis.com/gmail/v1/users/me/watch' => Http::response(['historyId' => '456', 'expiration' => (string) (now()->addDays(7)->timestamp * 1000)]),
        'gmail.googleapis.com/gmail/v1/users/me/stop' => Http::response('', 204),
    ]);
    $watch = app(RestGmailClient::class)->watch($connection, 'projects/proyecto-pruebas/topics/gmail');
    app(RestGmailClient::class)->stop($connection);
    expect($watch)->toBe(['history_id' => '456', 'expires_at' => now()->addDays(7)->timestamp]);
    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/watch')
        && $request->method() === 'POST' && $request['labelIds'] === ['INBOX'] && $request['labelFilterBehavior'] === 'include'
        && $request['topicName'] === 'projects/proyecto-pruebas/topics/gmail'
        && $request->hasHeader('Authorization', 'Bearer acceso-sintetico'));
    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/stop') && $request->method() === 'POST' && $request->body() === '');
    Http::assertSentCount(2);
});

it('renueva el token y repite watch una sola vez si Gmail responde 401', function () {
    $connection = mailConfigure($this->owner);
    Http::fake([
        'gmail.googleapis.com/gmail/v1/users/me/watch' => Http::sequence()->push([], 401)
            ->push(['historyId' => '456', 'expiration' => (string) (now()->addDays(7)->timestamp * 1000)]),
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'acceso-renovado', 'expires_in' => 3600]),
    ]);
    app(RestGmailClient::class)->watch($connection, 'projects/proyecto-pruebas/topics/gmail');
    expect($connection->fresh()->token['access_token'])->toBe('acceso-renovado');
    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/watch')
        && $request->hasHeader('Authorization', 'Bearer acceso-renovado'));
    Http::assertSentCount(3);
});

it('no filtra tokens ni cuerpos de error al fallar watch o stop', function (string $operation) {
    $connection = mailConfigure($this->owner);
    Log::spy();
    Http::fake(function () {
        throw new ConnectionException('acceso-sintetico renovacion-sintetica contenido-confidencial-sintetico');
    });
    try {
        $client = app(RestGmailClient::class);
        if ($operation === 'watch') {
            $client->watch($connection, 'projects/proyecto-pruebas/topics/gmail');
        } else {
            $client->stop($connection);
        }
        $this->fail('Debía fallar el transporte de Gmail simulado.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('No se pudo actualizar la vigilancia de Gmail.')
            ->not->toContain('acceso-sintetico', 'renovacion-sintetica', 'contenido-confidencial-sintetico')
            ->and($exception->getPrevious())->toBeNull();
    }
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
})->with(['watch', 'stop']);

it('no conserva una respuesta de watch incompleta o caducada', function (array $response) {
    $connection = mailConfigure($this->owner);
    Http::fake(['gmail.googleapis.com/*' => Http::response($response)]);
    expect(fn () => app(RestGmailClient::class)->watch($connection, 'projects/proyecto-pruebas/topics/gmail'))->toThrow(RuntimeException::class);
})->with([
    'sin caducidad' => [['historyId' => '456']],
    'caducada' => [['historyId' => '456', 'expiration' => '1000']],
    'sin cursor' => [['expiration' => '9999999999999']],
]);

it('programa la renovación diaria y conserva el sondeo de cinco minutos', function () {
    $events = collect(app(Schedule::class)->events());
    $renew = $events->first(fn ($event): bool => str_contains($event->command ?? '', 'flowt:mail:watch-renew'));
    $poll = $events->first(fn ($event): bool => str_contains($event->command ?? '', 'flowt:mail:sync'));
    expect($renew)->not->toBeNull()->and($renew->expression)->toBe('30 3 * * *')->and($renew->withoutOverlapping)->toBeTrue()
        ->and($renew->expiresAt)->toBe(30)->and($renew->runInBackground)->toBeTrue()
        ->and($poll)->not->toBeNull()->and($poll->expression)->toBe('*/5 * * * *')->and($poll->withoutOverlapping)->toBeTrue()
        ->and($poll->expiresAt)->toBe(15)->and($poll->runInBackground)->toBeTrue();
});
