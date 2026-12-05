<?php

use Flowt\Categories\Models\Category;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    config(['flowt.mail.return_url' => '/console']);
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->owner = flowtUser();
    mailLogin($this, $this->owner);
});

it('muestra valores iniciales y guarda la clave cifrada sin devolverla nunca', function () {
    $this->getJson('/api/v1/flowt/mail/settings')->assertOk()->assertJsonPath('data.has_gemini_api_key', false)
        ->assertJsonPath('data.model', 'gemini-3.5-flash-lite')->assertJsonPath('data.retention_days', 90)->assertJsonPath('connection', null);
    expect(MailSettings::query()->count())->toBe(0);
    $response = $this->putJson('/api/v1/flowt/mail/settings', [
        'gemini_api_key' => 'clave-sintetica-secreta', 'senders' => ['AVISOS@banco.example.test'], 'enabled' => true,
    ])->assertOk()->assertJsonPath('data.has_gemini_api_key', true)->assertJsonPath('data.senders.0', 'avisos@banco.example.test');
    $ciphertext = DB::table('flowt_mail_settings')->where('user_id', $this->owner->id)->value('gemini_api_key');
    expect($ciphertext)->not->toContain('clave-sintetica-secreta')
        ->and(MailSettings::forUser($this->owner->id)->gemini_api_key)->toBe('clave-sintetica-secreta')
        ->and($response->getContent())->not->toContain('clave-sintetica-secreta', $ciphertext)
        ->and(MailSettings::forUser($this->owner->id)->toArray())->not->toHaveKey('gemini_api_key');
    $this->putJson('/api/v1/flowt/mail/settings', ['retention_days' => 30])->assertOk()->assertJsonPath('data.has_gemini_api_key', true);
    $this->getJson('/api/v1/flowt/mail/settings')->assertOk()->assertJsonMissingPath('data.gemini_api_key');
    $this->putJson('/api/v1/flowt/mail/settings', ['gemini_api_key' => null])->assertOk()->assertJsonPath('data.has_gemini_api_key', false);
});

it('valida los ajustes y no permite inyectar consultas Gmail o propietarios', function (array $input) {
    $this->putJson('/api/v1/flowt/mail/settings', $input)->assertUnprocessable();
})->with([
    'vacío' => [[]], 'retención nula' => [['retention_days' => 0]], 'retención excesiva' => [['retention_days' => 3651]],
    'confianza inválida' => [['confidence_threshold' => 101]], 'modelo usado como ruta' => [['model' => '../otro']],
    'remitente como consulta' => [['senders' => ['from:otro OR in:anywhere']]], 'otro propietario' => [['user_id' => 'ajeno']],
]);

it('conecta con scope readonly acceso offline y consentimiento y guarda el token cifrado', function () {
    $this->withSession(['state' => 'estado-del-login-independiente', 'google.intent' => 'login']);
    $response = $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $response->assertSessionHas('state', 'estado-del-login-independiente')->assertSessionHas('google.intent', 'login');
    parse_str(parse_url($response->json('data.url'), PHP_URL_QUERY), $query);
    expect($query['scope'])->toBe('https://www.googleapis.com/auth/gmail.readonly')
        ->and($query['access_type'])->toBe('offline')->and($query['prompt'])->toBe('consent');
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $query['state'], 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=connected');
    $connection = MailConnection::query()->where('user_id', $this->owner->id)->firstOrFail();
    $ciphertext = DB::table('flowt_mail_connections')->where('id', $connection->id)->value('token');
    expect($connection->status)->toBe('active')->and($connection->gmail_account)->toBe('buzon@example.test')
        ->and($connection->last_read_at)->toBeNull()->and($connection->read_from_at->gte(now()->subMinute()))->toBeTrue()
        ->and($connection->token['refresh_token'])->toBe('renovacion-sintetica')
        ->and($ciphertext)->not->toContain('renovacion-sintetica', 'acceso-sintetico')
        ->and($connection->toArray())->not->toHaveKey('token');
    $this->getJson('/api/v1/flowt/mail/settings')->assertOk()->assertJsonMissingPath('connection.token');
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $query['state'], 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=error');
    expect($this->gmail->exchanges)->toBe(1);
});

it('rechaza state inválido caducado o perteneciente a otra cuenta antes de intercambiar códigos', function (string $case) {
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $state = $this->gmail->state;
    if ($case === 'inválido') {
        $state = 'estado-incorrecto';
    } elseif ($case === 'caducado') {
        $this->travel(11)->minutes();
    } else {
        mailLogin($this, flowtUser());
    }
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $state, 'code' => 'codigo-sintetico']))
        ->assertRedirect('/console?gmail=error');
    expect($this->gmail->exchanges)->toBe(0)->and(MailConnection::query()->count())->toBe(0);
})->with(['inválido', 'caducado', 'otra cuenta']);

it('respeta la URL de retorno configurada con consulta y fragmento', function () {
    config(['flowt.mail.return_url' => 'https://frontend.example.test/ajustes?tab=correo#gmail']);
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertOk();
    $this->get('/api/v1/flowt/mail/gmail/callback?'.http_build_query(['state' => $this->gmail->state, 'code' => 'codigo-sintetico']))
        ->assertRedirect('https://frontend.example.test/ajustes?tab=correo&gmail=connected#gmail');
});

it('desconecta de forma idempotente y elimina el token sin eliminar los recibos', function () {
    $connection = mailConfigure($this->owner);
    $email = mailRecord($this->owner);
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    expect($connection->fresh()->token)->toBeNull()->and($connection->fresh()->status)->toBe('disconnected')
        ->and(DB::table('flowt_mail_connections')->where('id', $connection->id)->value('token'))->toBeNull();
    $this->getJson('/api/v1/flowt/mail/emails/'.$email->id)->assertOk();
});

it('filtra correos propios y devuelve el cuerpo en el detalle o con include=body', function () {
    $email = mailRecord($this->owner);
    mailRecord(flowtUser(), ['status' => 'failed']);
    $this->getJson('/api/v1/flowt/mail/emails?status=needs_review')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $email->id)->assertJsonMissingPath('data.0.body');
    $this->getJson('/api/v1/flowt/mail/emails?status=processed')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/flowt/mail/emails/'.$email->id)->assertOk()->assertJsonPath('data.body', $email->body);
    $this->getJson('/api/v1/flowt/mail/emails?status=needs_review&include=body')->assertOk()->assertJsonPath('data.0.body', $email->body);
    $this->getJson('/api/v1/flowt/mail/emails?status=inventado')->assertUnprocessable();
    $this->getJson('/api/v1/flowt/mail/emails?include=extracted_movements')->assertUnprocessable();
});

it('aprueba con correcciones una sola vez y no exige conservar el importe original', function () {
    $wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $email = mailRecord($this->owner, ['body' => null]);
    $input = ['movements' => [mailCorrection()]];
    $response = $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', $input)->assertOk()->assertJsonPath('data.status', 'processed');
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', $input)->assertOk()->assertJsonPath('data.transaction_ids', $response->json('data.transaction_ids'));
    $transaction = Transaction::query()->sole();
    expect($transaction->amount_minor)->toBe(1234)->and($transaction->concept)->toBe('Concepto corregido')
        ->and($transaction->source)->toBe('email')->and($transaction->entries()->sole()->wallet_id)->toBe($wallet->id);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/discard')->assertConflict();
});

it('descarta sin contabilizar y rechaza aprobar después', function () {
    $email = mailRecord($this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/discard')->assertOk()->assertJsonPath('data.status', 'discarded');
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/discard')->assertOk();
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [mailCorrection()]])->assertConflict();
    expect(Transaction::query()->count())->toBe(0);
});

it('aísla todas las operaciones de correos ajenos incluso para administradores', function () {
    $other = flowtUser();
    $email = mailRecord($other);
    $this->owner->update(['role' => 'admin']);
    $missing = (string) Str::uuid();
    foreach ([$email->id, $missing] as $id) {
        $this->getJson('/api/v1/flowt/mail/emails/'.$id)->assertNotFound();
        $this->postJson('/api/v1/flowt/mail/emails/'.$id.'/approve', ['movements' => [mailCorrection()]])->assertNotFound();
        $this->postJson('/api/v1/flowt/mail/emails/'.$id.'/discard')->assertNotFound();
        $this->postJson('/api/v1/flowt/mail/emails/'.$id.'/retry')->assertNotFound();
    }
    $this->getJson('/api/v1/flowt/mail/emails')->assertOk()->assertJsonCount(0, 'data');
    expect($email->fresh()->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
});

it('rechaza cartera y categoría ajenas y revierte toda la aprobación múltiple', function () {
    flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $foreign = flowtWallet(flowtUser());
    $email = mailRecord($this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [mailCorrection(), mailCorrection(['wallet_id' => $foreign->id])]])->assertUnprocessable();
    expect(Transaction::query()->count())->toBe(0)->and($email->fresh()->status)->toBe('needs_review')
        ->and(DB::table('flowt_mail_movements')->count())->toBe(0);
});

it('rechaza una categoría ajena en la corrección manual', function () {
    flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $category = Category::query()->create(['user_id' => flowtUser()->id, 'label' => 'Ajena', 'kind' => 'expense']);
    $email = mailRecord($this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [mailCorrection(['category_id' => $category->id])]])->assertUnprocessable();
    expect(Transaction::query()->count())->toBe(0);
});

it('valida correcciones sin admitir importes flotantes ni campos contables internos', function (array $changes) {
    $email = mailRecord($this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [mailCorrection($changes)]])->assertUnprocessable();
})->with([
    'float' => [['amount_minor' => 1234.5]], 'cadena' => [['amount_minor' => '1234']],
    'cero' => [['amount_minor' => 0]], 'límite' => [['amount_minor' => 10_000_000]],
    'sin zona' => [['occurred_at' => '2026-10-15T12:00:00']], 'fecha imposible' => [['occurred_at' => '2026-02-30T12:00:00Z']],
    'campo interno' => [['source' => 'manual']],
]);

it('reencola solo fallidos y restablece el presupuesto de reintentos explícitos', function () {
    $email = mailRecord($this->owner, ['status' => 'failed', 'attempts' => 3]);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/retry')->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.attempts', 0);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/retry')->assertConflict();
});

it('exige acceso a Flowt para ajustes y conexión', function () {
    mailLogin($this, userWithoutFlowt());
    $this->getJson('/api/v1/flowt/mail/settings')->assertForbidden();
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertForbidden();
    $this->getJson('/api/v1/flowt/mail/emails')->assertForbidden();
});

it('exige sesión para consultar correos ajustes y conectar Gmail', function () {
    Auth::guard('web')->logout();
    $this->getJson('/api/v1/flowt/mail/emails')->assertUnauthorized();
    $this->getJson('/api/v1/flowt/mail/settings')->assertUnauthorized();
    $this->postJson('/api/v1/flowt/mail/gmail/connect')->assertUnauthorized();
});

it('mantiene ajustes y tokens independientes entre cuentas', function () {
    $other = flowtUser();
    $otherConnection = mailConfigure($other, ['model' => 'gemini-modelo-sintetico']);
    $this->putJson('/api/v1/flowt/mail/settings', ['gemini_api_key' => 'otra-clave-sintetica', 'retention_days' => 14])->assertOk();
    $this->deleteJson('/api/v1/flowt/mail/gmail')->assertNoContent();
    mailLogin($this, $other);
    $this->getJson('/api/v1/flowt/mail/settings')->assertOk()->assertJsonPath('data.model', 'gemini-modelo-sintetico')
        ->assertJsonPath('data.retention_days', 90)->assertJsonPath('data.has_gemini_api_key', true)->assertJsonPath('connection.status', 'active');
    expect($otherConnection->fresh()->token)->not->toBeNull()->and(MailSettings::forUser($other->id)->gemini_api_key)->toBe('clave-sintetica');
});
