<?php

use Flowt\Mail\Actions\SyncBankEmails;
use Flowt\Mail\Contracts\PubSubClient;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\PubSubMailWorker;
use Flowt\Mail\PubSubMessage;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Mail\FakePubSubClient;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

function gmailPushMessage(string $email = 'buzon@example.test', string $ackId = 'recibo-sintetico'): PubSubMessage
{
    return new PubSubMessage($ackId, base64_encode(json_encode(['emailAddress' => $email, 'historyId' => '789'], JSON_THROW_ON_ERROR)));
}

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    config(['flowt.mail.pubsub_subscription' => 'projects/proyecto-pruebas/subscriptions/gmail']);
    $this->pubsub = new FakePubSubClient;
    app()->instance(PubSubClient::class, $this->pubsub);
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    flowtWallet($this->owner, ['wallet_type' => 'primary']);
});

it('sincroniza solo las cuentas de la dirección notificada y confirma después de persistir', function () {
    $other = flowtUser();
    mailConfigure($other)->update(['gmail_account' => 'otro-buzon@example.test']);
    $this->pubsub->messages = [gmailPushMessage('BUZON@example.test')];
    $this->gmail->duringListing = function (): void {
        expect($this->pubsub->acknowledged)->toBe([]);
    };
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->gmail->listedUsers)->toBe([$this->owner->id])->and($this->pubsub->acknowledged)->toBe(['recibo-sintetico'])
        ->and(BankEmail::query()->sole()->status)->toBe('processed')->and(Transaction::query()->sole()->user_id)->toBe($this->owner->id);
    Http::assertNothingSent();
});

it('confirma direcciones desconocidas y conexiones dadas de baja sin sincronizarlas', function (string $case) {
    if ($case === 'desconectada') {
        $this->connection->update(['status' => 'disconnected', 'token' => null]);
    }
    $this->pubsub->messages = [gmailPushMessage($case === 'desconocida' ? 'desconocido@example.test' : 'buzon@example.test')];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe(['recibo-sintetico'])->and($this->gmail->listedUsers)->toBe([])
        ->and(BankEmail::query()->count())->toBe(0);
})->with(['desconocida', 'desconectada']);

it('no confirma si falla la sincronización y acepta la reentrega sin duplicar movimientos', function () {
    $this->gmail->failListing = true;
    $this->pubsub->messages = [gmailPushMessage()];
    $this->artisan('flowt:mail:listen', ['--max-messages' => 1])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe([])->and(Transaction::query()->count())->toBe(0);
    $this->gmail->failListing = false;
    $this->pubsub->messages = [gmailPushMessage(), gmailPushMessage(ackId: 'recibo-reentregado')];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe(['recibo-sintetico', 'recibo-reentregado'])
        ->and(Transaction::query()->count())->toBe(1)->and($this->parser->calls)->toBe(1);
});

it('no confirma si la acción de sincronización lanza una excepción', function () {
    $sync = Mockery::mock(SyncBankEmails::class);
    $sync->shouldReceive('execute')->once()->andThrow(new RuntimeException('token-confidencial-sintetico'));
    app()->instance(SyncBankEmails::class, $sync);
    $this->pubsub->messages = [gmailPushMessage()];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe([]);
});

it('respeta el bloqueo de la cuenta y deja el aviso pendiente para reentrega', function () {
    $lock = Cache::lock('flowt:mail:sync:'.$this->owner->id, 600);
    expect($lock->get())->toBeTrue();
    try {
        $this->pubsub->messages = [gmailPushMessage()];
        $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
        expect($this->pubsub->acknowledged)->toBe([])->and($this->gmail->listedUsers)->toBe([]);
    } finally {
        $lock->release();
    }
    $this->pubsub->messages = [gmailPushMessage()];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe(['recibo-sintetico'])->and(Transaction::query()->count())->toBe(1);
});

it('impide sincronizar dos veces la misma cuenta durante el sondeo pero permite otra cuenta', function () {
    $other = flowtUser();
    $otherConnection = mailConfigure($other);
    flowtWallet($other, ['wallet_type' => 'primary']);
    $this->gmail->duringListing = function () use ($otherConnection): void {
        $this->gmail->duringListing = null;
        expect(app(SyncBankEmails::class)->execute($this->connection))->toBeFalse();
        expect(app(SyncBankEmails::class)->execute($otherConnection))->toBeTrue();
        expect(app(PubSubMailWorker::class)->process('projects/proyecto-pruebas/subscriptions/gmail', gmailPushMessage()))->toBeFalse();
    };
    // Usar direcciones distintas para que el aviso anidado solo encuentre la cuenta bloqueada.
    $otherConnection->update(['gmail_account' => 'otro@example.test']);
    $this->artisan('flowt:mail:sync', ['--user' => $this->owner->id])->assertSuccessful();
    expect($this->gmail->listedUsers)->toBe([$this->owner->id, $other->id])->and($this->pubsub->acknowledged)->toBe([])
        ->and(Transaction::query()->count())->toBe(2);
});

it('libera el bloqueo tras un fallo y el siguiente sondeo puede sincronizar', function () {
    $this->gmail->failListing = true;
    expect(app(SyncBankEmails::class)->execute($this->connection))->toBeFalse();
    $this->gmail->failListing = false;
    $this->artisan('flowt:mail:sync', ['--user' => $this->owner->id])->assertSuccessful();
    expect(Transaction::query()->count())->toBe(1);
});

it('mantiene la exclusión de sesión aunque caduque el bloqueo de caché', function () {
    $default = config('database.default');
    config(['database.connections.mail_lock_testing' => config('database.connections.'.$default)]);
    $otherDatabase = DB::connection('mail_lock_testing');
    $lockKey = 'flowt:mail:sync:'.$this->owner->id;
    $this->gmail->duringListing = function () use ($otherDatabase, $lockKey): void {
        $this->travel(11)->minutes();
        $cacheLock = Cache::lock($lockKey, 600);
        expect($cacheLock->get())->toBeTrue();
        try {
            $acquired = (int) $otherDatabase->selectOne('SELECT CASE WHEN pg_try_advisory_lock(hashtextextended(?, 0)) THEN 1 ELSE 0 END AS acquired', [$lockKey], false)->acquired === 1;
            // Una conexión PostgreSQL distinta representa el segundo proceso real.
            if ($acquired) {
                $otherDatabase->selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey], false);
            }
            expect($acquired)->toBeFalse();
        } finally {
            $cacheLock->release();
        }
    };
    try {
        expect(app(SyncBankEmails::class)->execute($this->connection))->toBeTrue();
        $acquired = (int) $otherDatabase->selectOne('SELECT CASE WHEN pg_try_advisory_lock(hashtextextended(?, 0)) THEN 1 ELSE 0 END AS acquired', [$lockKey], false)->acquired === 1;
        if ($acquired) {
            $otherDatabase->selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey], false);
        }
        expect($acquired)->toBeTrue();
    } finally {
        DB::purge('mail_lock_testing');
    }
});

it('sincroniza todas las conexiones activas que comparten el mismo buzón', function () {
    $other = flowtUser();
    mailConfigure($other);
    flowtWallet($other, ['wallet_type' => 'primary']);
    $this->pubsub->messages = [gmailPushMessage()];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->gmail->listedUsers)->toHaveCount(2)->toContain($this->owner->id, $other->id)
        ->and($this->pubsub->acknowledged)->toBe(['recibo-sintetico'])->and(Transaction::query()->count())->toBe(2);
});

it('confirma mensajes mal formados sin consultar Gmail ni registrar su contenido', function (string $data) {
    $this->pubsub->messages = [new PubSubMessage('recibo-invalido', $data)];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe(['recibo-invalido'])->and($this->gmail->listedUsers)->toBe([]);
})->with(['no-base64!', base64_encode('no es JSON'), base64_encode('{"emailAddress":"buzon@example.test"}'), base64_encode('[]')]);

it('respeta los límites y una petición de parada sin consumir el siguiente mensaje', function () {
    $this->pubsub->messages = [gmailPushMessage(), gmailPushMessage(ackId: 'segundo-recibo')];
    $this->artisan('flowt:mail:listen', ['--max-messages' => 1])->assertSuccessful();
    expect($this->pubsub->messages)->toHaveCount(1)->and($this->pubsub->acknowledged)->toBe(['recibo-sintetico']);
    $count = app(PubSubMailWorker::class)->run(shouldStop: fn (): bool => true);
    expect($count)->toBe(0)->and($this->pubsub->messages)->toHaveCount(1);
});

it('termina ordenadamente después del mensaje en curso al solicitar parada durante la sincronización', function () {
    $stop = false;
    $this->pubsub->messages = [gmailPushMessage(), gmailPushMessage(ackId: 'segundo-recibo')];
    $this->gmail->duringListing = function () use (&$stop): void {
        $stop = true;
    };
    $count = app(PubSubMailWorker::class)->run(shouldStop: function () use (&$stop): bool {
        return $stop;
    });
    expect($count)->toBe(1)->and($this->pubsub->acknowledged)->toBe(['recibo-sintetico'])->and($this->pubsub->messages)->toHaveCount(1);
});

it('sin suscripción informa y espera hasta el límite temporal sin hacer pull', function () {
    config(['flowt.mail.pubsub_subscription' => null]);
    $started = microtime(true);
    $this->artisan('flowt:mail:listen', ['--max-time' => 1])
        ->expectsOutput('Sin suscripción Pub/Sub configurada; el lector espera y se mantiene el sondeo.')->assertSuccessful();
    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(0.9)->and($this->pubsub->subscriptions)->toBe([]);
});

it('rechaza límites inválidos antes de consultar la suscripción', function () {
    $this->artisan('flowt:mail:listen', ['--max-messages' => '-1'])->assertExitCode(2);
    expect($this->pubsub->subscriptions)->toBe([]);
});

it('no registra tokens ni excepciones originales cuando fallan pull o ack', function (string $operation) {
    Log::spy();
    $this->pubsub->failPull = $operation === 'pull';
    $this->pubsub->failAck = $operation === 'ack';
    $this->pubsub->messages = [gmailPushMessage()];
    $this->artisan('flowt:mail:listen', ['--once' => true])->assertSuccessful();
    expect($this->pubsub->acknowledged)->toBe([]);
    Log::shouldHaveReceived('warning')->once()->with($operation === 'pull'
        ? 'No se pudo leer Pub/Sub; se reintentará la conexión.'
        : 'No se pudo atender un aviso de Gmail; Pub/Sub podrá reentregarlo.');
})->with(['pull', 'ack']);
