<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\Actions\NotifyNewMailMovements;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\RegexBankEmailParser;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\Models\Wallet;
use Flowt\Wallets\WalletBalances;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo-sintetico', 'Banco de pruebas <avisos@banco.example.test>', 'Reintegro realizado',
        CarbonImmutable::now('UTC'), 'Se ha realizado un reintegro en cajero de 50,00 EUR con su tarjeta.', true,
    );
    $this->parser->movements = [mailExtraction(['amount' => '50.00', 'description' => 'Cajero de prueba', 'cash_withdrawal' => true])];
});

it('pasa un reintegro en cajero a la cartera de Efectivo existente sin contarlo como gasto', function () {
    $cash = flowtWallet($this->owner, ['name' => 'Efectivo', 'wallet_type' => 'cash']);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $transaction = Transaction::query()->sole();
    $balances = app(WalletBalances::class);
    expect(BankEmail::query()->sole()->status)->toBe('processed')
        ->and($transaction->kind)->toBe(Transaction::KIND_TRANSFER)->and($transaction->amount_minor)->toBe(5000)
        ->and($transaction->concept)->toBe('Retirada de efectivo: Cajero de prueba')->and($transaction->category_id)->toBeNull()
        ->and($transaction->source)->toBe('email')
        ->and($balances->forWallet($this->owner->id, $this->wallet->id))->toBe(-5000)
        ->and($balances->forWallet($this->owner->id, $cash->id))->toBe(5000)
        ->and(Wallet::query()->where('wallet_type', 'cash')->count())->toBe(1);
});

it('crea la cartera de Efectivo si no hay ninguna activa', function () {
    flowtWallet($this->owner, ['name' => 'Efectivo antiguo', 'wallet_type' => 'cash', 'is_active' => false]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $cash = Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'cash')->where('is_active', true)->sole();
    expect($cash->name)->toBe('Efectivo')->and($cash->currency)->toBe('EUR')
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $cash->id))->toBe(5000)
        ->and(Transaction::query()->sole()->kind)->toBe(Transaction::KIND_TRANSFER);
});

it('no usa la cartera de Efectivo de otra cuenta', function () {
    $other = flowtUser();
    $foreign = flowtWallet($other, ['name' => 'Efectivo', 'wallet_type' => 'cash']);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $cash = Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'cash')->sole();
    expect($cash->id)->not->toBe($foreign->id)
        ->and(app(WalletBalances::class)->forWallet($other->id, $foreign->id))->toBe(0);
});

it('trata como Flowt un reintegro marcado como ingreso y no como reintegro un booleano no estricto', function (array $changes, bool $cash) {
    $this->parser->movements = [mailExtraction(['amount' => '50.00', 'cash_withdrawal' => true, ...$changes])];
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage('mensaje-sintetico', 'hilo', 'Banco <avisos@banco.example.test>', 'Reintegro', CarbonImmutable::now('UTC'), 'Reintegro de 50,00 EUR en cajero.', true);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed')
        ->and(Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'cash')->exists())->toBe($cash);
})->with([
    'ingreso' => [['kind' => 'income'], true],
    'cadena' => [['cash_withdrawal' => 'true'], false],
]);

it('aprueba a mano un reintegro desde la cartera elegida', function () {
    $this->parser->movements = [mailExtraction(['amount' => '50.00', 'cash_withdrawal' => true, 'confidence' => 60])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')->and($email->extracted_movements[0]['cash_withdrawal'])->toBeTrue();
    $source = flowtWallet($this->owner, ['name' => 'Ahorro']);
    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [
        mailCorrection(['concept' => 'Cajero de prueba', 'amount_minor' => 5000, 'wallet_id' => $source->id, 'cash_withdrawal' => true]),
    ]])->assertOk();
    $cash = Wallet::query()->where('user_id', $this->owner->id)->where('wallet_type', 'cash')->sole();
    $balances = app(WalletBalances::class);
    expect(Transaction::query()->sole()->kind)->toBe(Transaction::KIND_TRANSFER)
        ->and($balances->forWallet($this->owner->id, $source->id))->toBe(-5000)
        ->and($balances->forWallet($this->owner->id, $cash->id))->toBe(5000);
});

it('bloquea el usuario antes que el correo y las carteras al aprobar un gasto seguido de un reintegro', function () {
    $email = mailRecord($this->owner);
    mailLogin($this, $this->owner);

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "(users|flowt_bank_emails|flowt_wallets)".*for (?:no key )?update$/i', $query->sql, $match) === 1) {
            $locks[] = $match[1];
        }
    });

    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [
        mailCorrection(['concept' => 'Compra', 'amount_minor' => 1000, 'wallet_id' => $this->wallet->id]),
        mailCorrection(['concept' => 'Cajero', 'amount_minor' => 5000, 'wallet_id' => $this->wallet->id, 'cash_withdrawal' => true]),
    ]])->assertOk();
    expect(array_values(array_unique($locks)))->toBe(['users', 'flowt_bank_emails', 'flowt_wallets'])
        ->and(Transaction::query()->count())->toBe(2);
});

it('rechaza aprobar a mano un reintegro como ingreso o desde la cartera de Efectivo', function (Closure $changes) {
    $email = mailRecord($this->owner, ['body' => 'Reintegro en cajero de 50,00 EUR.']);
    $cash = flowtWallet($this->owner, ['name' => 'Efectivo', 'wallet_type' => 'cash']);
    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [
        mailCorrection(['amount_minor' => 5000, ...$changes($cash)]),
    ]])->assertUnprocessable();
    expect(Transaction::query()->count())->toBe(0)->and($email->fresh()->status)->toBe('needs_review');
})->with([
    'ingreso' => [fn (Wallet $cash): array => ['kind' => 'income', 'cash_withdrawal' => true]],
    'desde efectivo' => [fn (Wallet $cash): array => ['wallet_id' => $cash->id, 'cash_withdrawal' => true]],
    'booleano no estricto' => [fn (Wallet $cash): array => ['cash_withdrawal' => 1]],
]);

it('reconoce los reintegros en el respaldo por expresiones regulares', function (string $text, bool $expected) {
    expect(RegexBankEmailParser::isCashWithdrawal($text))->toBe($expected);
    $movement = app(RegexBankEmailParser::class)->parse($text, '2026-11-23')[0];
    expect($movement['cash_withdrawal'])->toBe($expected);
    if ($expected) {
        expect($movement['kind'])->toBe('expense')->and($movement['description'])->toBe('Reintegro en cajero');
    }
})->with([
    'reintegro' => ['Se ha realizado un reintegro en cajero de 50,00 EUR con su tarjeta.', true],
    'retirada' => ['Retirada de efectivo de 20,00 EUR en el cajero de Plaza Mayor.', true],
    'autorización en cajero' => ['Ha autorizado una operación de 60,00 EUR en CAJERO UNICAJA CENTRO.', true],
    'disposición' => ['Disposición de efectivo a crédito: 30,00 EUR.', true],
    'cajero automático' => ['Operación en cajero automático por 10,00 EUR.', true],
    'ingreso en efectivo' => ['Ingreso en efectivo de 100,00 EUR en cajero.', false],
    'compra' => ['Compra confirmada de 12,50 EUR en Comercio de prueba.', false],
]);

it('avisa al móvil de un movimiento leído del banco', function () {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo-sintetico', 'Banco de pruebas <avisos@banco.example.test>', 'Compra con tarjeta',
        CarbonImmutable::now('UTC'), 'Se ha realizado una compra de 12,50 EUR en Comercio de prueba con su tarjeta.', true,
    );
    $this->parser->movements = [mailExtraction(['amount' => '12.50', 'description' => 'Comercio de prueba'])];
    $this->mock(NotifyNewMailMovements::class)->shouldReceive('execute')->once()
        ->with($this->owner->id, [['kind' => 'expense', 'amount_minor' => 1250, 'concept' => 'Comercio de prueba', 'currency' => 'EUR']]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed');
});

it('no avisa al móvil de un reintegro solo', function () {
    $this->mock(NotifyNewMailMovements::class)->shouldReceive('execute')->never();
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed');
});
