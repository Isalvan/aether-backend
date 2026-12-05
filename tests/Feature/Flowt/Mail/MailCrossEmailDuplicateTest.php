<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Accounts\Models\UserPreference;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $this->timezone = UserPreference::forUser($this->owner->id)->timezone;
});

function crossEmailBankNotice(string $id, string $body = 'Compra confirmada de 12,50 EUR en Comercio de prueba.', ?CarbonImmutable $receivedAt = null): GmailMessage
{
    return new GmailMessage(
        $id, 'hilo-'.$id, 'Banco de pruebas <avisos@banco.example.test>', 'Aviso bancario',
        $receivedAt ?? CarbonImmutable::now('UTC'), $body, true,
    );
}

it('manda a revisión un segundo correo distinto con un movimiento igual el mismo día sin contabilizar nada', function () {
    $today = CarbonImmutable::now($this->timezone)->toDateString();
    $this->gmail->ids = ['correo-1'];
    $this->gmail->messages['correo-1'] = crossEmailBankNotice('correo-1');
    $this->parser->movements = [mailExtraction(['date' => $today, 'description' => 'Compra tarjeta'])];

    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $this->gmail->ids = ['correo-2'];
    $this->gmail->messages['correo-2'] = crossEmailBankNotice('correo-2', 'Cargo de 12,50 EUR y gasto nuevo de 7,00 EUR.');
    $this->parser->movements = [
        mailExtraction(['amount' => '7.00', 'date' => $today, 'description' => 'Otro gasto']),
        mailExtraction(['amount' => '12.50', 'date' => $today, 'description' => 'Cargo en cuenta']),
    ];

    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $second = BankEmail::query()->where('gmail_message_id', 'correo-2')->sole();
    expect(BankEmail::query()->where('gmail_message_id', 'correo-1')->sole()->status)->toBe('processed')
        ->and($second->status)->toBe('needs_review')
        ->and($second->error_reason)->toBe('Posible duplicado: ya hay un movimiento igual apuntado desde otro correo del banco.')
        ->and(Transaction::query()->count())->toBe(1)
        ->and(DB::table('flowt_mail_movements')->where('bank_email_id', $second->id)->count())->toBe(0);
});

it('contabiliza un segundo correo con el mismo importe y tipo si pertenece a otro día local', function () {
    $yesterday = CarbonImmutable::now($this->timezone)->subDay()->toDateString();
    $today = CarbonImmutable::now($this->timezone)->toDateString();

    $this->gmail->ids = ['correo-ayer'];
    $this->gmail->messages['correo-ayer'] = crossEmailBankNotice('correo-ayer');
    $this->parser->movements = [mailExtraction(['date' => $yesterday])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $this->gmail->ids = ['correo-hoy'];
    $this->gmail->messages['correo-hoy'] = crossEmailBankNotice('correo-hoy');
    $this->parser->movements = [mailExtraction(['date' => $today])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->where('gmail_message_id', 'correo-ayer')->sole()->status)->toBe('processed')
        ->and(BankEmail::query()->where('gmail_message_id', 'correo-hoy')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->count())->toBe(2);
});

it('usa el día natural en la zona horaria del usuario aunque difiera el día UTC', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-23T12:00:00Z'));

    // 22:30Z y 23:30Z del 22/11 son días distintos en Europe/Madrid (23:30 del 22 vs 00:30 del 23).
    $this->gmail->ids = ['madrid-dia-22'];
    $this->gmail->messages['madrid-dia-22'] = crossEmailBankNotice('madrid-dia-22');
    $this->parser->movements = [mailExtraction(['date' => '2026-11-22T22:30:00Z'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $this->gmail->ids = ['madrid-dia-23-a'];
    $this->gmail->messages['madrid-dia-23-a'] = crossEmailBankNotice('madrid-dia-23-a');
    $this->parser->movements = [mailExtraction(['date' => '2026-11-22T23:30:00Z'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    // 23:30Z del 22/11 y 15:00Z del 23/11 son el mismo día 23/11 en Europe/Madrid.
    $this->gmail->ids = ['madrid-dia-23-b'];
    $this->gmail->messages['madrid-dia-23-b'] = crossEmailBankNotice('madrid-dia-23-b');
    $this->parser->movements = [mailExtraction(['date' => '2026-11-23T15:00:00Z'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->where('gmail_message_id', 'madrid-dia-22')->sole()->status)->toBe('processed')
        ->and(BankEmail::query()->where('gmail_message_id', 'madrid-dia-23-a')->sole()->status)->toBe('processed')
        ->and(BankEmail::query()->where('gmail_message_id', 'madrid-dia-23-b')->sole()->status)->toBe('needs_review')
        ->and(Transaction::query()->count())->toBe(2);
});

it('contabiliza el segundo correo si la transacción del primero está anulada', function () {
    $today = CarbonImmutable::now($this->timezone)->toDateString();

    $this->gmail->ids = ['correo-1'];
    $this->gmail->messages['correo-1'] = crossEmailBankNotice('correo-1');
    $this->parser->movements = [mailExtraction(['date' => $today])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $first = Transaction::query()->sole();
    app(VoidTransaction::class)->execute($this->owner, $first->id);

    $this->gmail->ids = ['correo-2'];
    $this->gmail->messages['correo-2'] = crossEmailBankNotice('correo-2');
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->where('gmail_message_id', 'correo-2')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->where('status', Transaction::STATUS_POSTED)->count())->toBe(1)
        ->and(Transaction::query()->count())->toBe(2);
});

it('permite aprobar manualmente el segundo correo aunque coincida con el primero', function () {
    $today = CarbonImmutable::now($this->timezone)->toDateString();

    $this->gmail->ids = ['correo-1'];
    $this->gmail->messages['correo-1'] = crossEmailBankNotice('correo-1');
    $this->parser->movements = [mailExtraction(['date' => $today])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $this->gmail->ids = ['correo-2'];
    $this->gmail->messages['correo-2'] = crossEmailBankNotice('correo-2');
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $second = BankEmail::query()->where('gmail_message_id', 'correo-2')->sole();
    expect($second->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(1);

    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$second->id.'/approve', ['movements' => [
        mailCorrection([
            'kind' => 'expense',
            'amount_minor' => 1250,
            'occurred_at' => CarbonImmutable::now($this->timezone)->startOfDay()->utc()->toISOString(),
            'wallet_id' => $this->wallet->id,
        ]),
    ]])->assertOk()->assertJsonPath('data.status', 'processed');

    expect($second->fresh()->status)->toBe('processed')
        ->and(Transaction::query()->count())->toBe(2);
});

it('no bloquea por distinto tipo, por un movimiento manual ni por otro usuario, pero sí un segundo reintegro igual', function () {
    $today = CarbonImmutable::now($this->timezone)->toDateString();

    // Un movimiento manual no está en flowt_mail_movements y no bloquea el correo.
    flowtPosted($this->owner, 'expense', 1250, [$this->wallet->id => -1250], [
        'occurred_at' => CarbonImmutable::now($this->timezone)->startOfDay()->utc(),
    ]);

    // Otro usuario con el mismo correo el mismo día tampoco bloquea a $this->owner.
    $other = flowtUser();
    mailConfigure($other);
    flowtWallet($other, ['wallet_type' => 'primary']);

    $this->gmail->ids = ['correo-gasto'];
    $this->gmail->messages['correo-gasto'] = crossEmailBankNotice('correo-gasto');
    $this->parser->movements = [mailExtraction(['kind' => 'expense', 'amount' => '12.50', 'date' => $today])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->where('user_id', $this->owner->id)->where('gmail_message_id', 'correo-gasto')->sole()->status)->toBe('processed')
        ->and(BankEmail::query()->where('user_id', $other->id)->where('gmail_message_id', 'correo-gasto')->sole()->status)->toBe('processed');

    // Mismo importe y día, pero ingreso en vez de gasto: se contabiliza.
    $this->gmail->ids = ['correo-ingreso'];
    $this->gmail->messages['correo-ingreso'] = crossEmailBankNotice('correo-ingreso', 'Ingreso confirmado de 12,50 EUR.');
    $this->parser->movements = [mailExtraction(['kind' => 'income', 'amount' => '12.50', 'date' => $today])];
    $this->artisan('flowt:mail:sync', ['--user' => $this->owner->id])->assertSuccessful();

    expect(BankEmail::query()->where('user_id', $this->owner->id)->where('gmail_message_id', 'correo-ingreso')->sole()->status)->toBe('processed');

    // Dos correos distintos por el mismo reintegro en cajero (transfer): el segundo va a revisión.
    $this->gmail->ids = ['reintegro-1'];
    $this->gmail->messages['reintegro-1'] = crossEmailBankNotice('reintegro-1', 'Reintegro en cajero de 50,00 EUR.');
    $this->parser->movements = [mailExtraction(['amount' => '50.00', 'date' => $today, 'cash_withdrawal' => true])];
    $this->artisan('flowt:mail:sync', ['--user' => $this->owner->id])->assertSuccessful();

    $this->gmail->ids = ['reintegro-2'];
    $this->gmail->messages['reintegro-2'] = crossEmailBankNotice('reintegro-2', 'Retirada en cajero de 50,00 EUR.');
    $this->artisan('flowt:mail:sync', ['--user' => $this->owner->id])->assertSuccessful();

    expect(BankEmail::query()->where('user_id', $this->owner->id)->where('gmail_message_id', 'reintegro-1')->sole()->status)->toBe('processed')
        ->and(BankEmail::query()->where('user_id', $this->owner->id)->where('gmail_message_id', 'reintegro-2')->sole()->status)->toBe('needs_review')
        ->and(Transaction::query()->where('user_id', $this->owner->id)->where('kind', Transaction::KIND_TRANSFER)->count())->toBe(1);
});
