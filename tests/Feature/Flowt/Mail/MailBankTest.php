<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\Models\FinancialAccount;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner, ['senders' => [
        'no-reply@notifica.unicaja.es', 'avisos@ing.es', 'info@traderepublic.com', 'avisos@booking.com', 'avisos@banco.example.test',
    ]]);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $this->parser->movements = [mailExtraction(['amount' => '2.19', 'description' => 'Supeco'])];
});

function bankNotice(object $test, string $from, bool $reliable = true): void
{
    $test->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo', $from, 'Compra con tarjeta', CarbonImmutable::now('UTC'),
        'Se ha realizado una compra de 2,19 EUR en Supeco con su tarjeta.', true,
    );
    if (! $reliable) {
        $test->parser->movements = [mailExtraction(['amount' => '2.19', 'description' => 'Supeco', 'confidence' => 60])];
    }
    $test->artisan('flowt:mail:sync')->assertSuccessful();
}

function addedBank(string $userId, string $name, array $attributes = []): FinancialAccount
{
    return FinancialAccount::query()->create(['user_id' => $userId, 'name' => $name, 'currency' => 'EUR', ...$attributes]);
}

it('FLOWT-BANCOS-1: apunta el aviso con el banco que lo manda, si está añadido', function (string $from, string $name) {
    addedBank($this->owner->id, 'Otro');
    $bank = addedBank($this->owner->id, $name);
    bankNotice($this, $from);
    expect(Transaction::query()->sole()->financial_account_id)->toBe($bank->id);
})->with([
    'Unicaja' => ['Unicaja <no-reply@notifica.unicaja.es>', 'Unicaja'],
    'sin distinguir mayúsculas' => ['no-reply@notifica.unicaja.es', ' UNICAJA '],
    'ING' => ['ING <avisos@ing.es>', 'ING'],
    'Trade Republic' => ['Trade Republic <info@traderepublic.com>', 'Trade Republic'],
]);

it('FLOWT-BANCOS-1: también si el correo lo apruebas tú a mano', function () {
    $bank = addedBank($this->owner->id, 'Unicaja');
    bankNotice($this, 'Unicaja <no-reply@notifica.unicaja.es>', false);
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review');
    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [
        mailCorrection(['concept' => 'Supeco', 'amount_minor' => 219, 'wallet_id' => $this->wallet->id]),
    ]])->assertOk();
    expect(Transaction::query()->sole()->financial_account_id)->toBe($bank->id);
});

it('FLOWT-BANCOS-2: si no tienes añadido ese banco, se apunta sin banco y no se crea ninguno', function (string $from) {
    addedBank($this->owner->id, 'ING');
    addedBank($this->owner->id, 'Unicaja', ['is_active' => false]);
    addedBank(flowtUser()->id, 'Unicaja');
    $before = FinancialAccount::query()->count();
    bankNotice($this, $from);
    expect(Transaction::query()->sole()->financial_account_id)->toBeNull()
        ->and(FinancialAccount::query()->count())->toBe($before);
})->with([
    'banco quitado o de otra persona' => ['Unicaja <no-reply@notifica.unicaja.es>'],
    'remitente que solo contiene «ing»' => ['Booking <avisos@booking.com>'],
    'el nombre no es el dominio' => ['Unicaja <avisos@banco.example.test>'],
]);

it('FLOWT-BANCOS-3: el reintegro leído del correo baja el saldo estimado del banco', function () {
    $cash = flowtWallet($this->owner, ['name' => 'Efectivo', 'wallet_type' => 'cash']);
    $bank = addedBank($this->owner->id, 'Unicaja', ['anchor_balance_minor' => 100000, 'anchored_at' => CarbonImmutable::now('UTC')->subDay()]);
    $this->parser->movements = [mailExtraction(['amount' => '50.00', 'description' => 'Cajero', 'cash_withdrawal' => true])];
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo', 'Unicaja <no-reply@notifica.unicaja.es>', 'Reintegro', CarbonImmutable::now('UTC'),
        'Se ha realizado un reintegro en cajero de 50,00 EUR con su tarjeta.', true,
    );
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(Transaction::query()->sole()->financial_account_id)->toBe($bank->id);
    mailLogin($this, $this->owner);
    $this->getJson('/api/v1/flowt/banks')->assertOk()->assertJsonPath('data.0.estimated_balance_minor', 95000)
        ->assertJsonPath('data.0.movements_since_anchor', 1);
    expect(app(WalletBalances::class)->forWallet($this->owner->id, $cash->id))->toBe(5000);
});
