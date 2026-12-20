<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\Actions\VoidTransaction;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
    $this->notice = function (string $id, CarbonImmutable $receivedAt, string $body = 'Compra confirmada de 12,50 EUR en Comercio de prueba.'): void {
        $this->gmail->messages[$id] = new GmailMessage($id, null, 'avisos@banco.example.test', 'Aviso', $receivedAt, $body, true);
    };
});

it('envía a revisión el segundo aviso del mismo pago y apunta el dinero una sola vez', function () {
    $this->gmail->ids = ['autorizacion', 'cargo'];
    ($this->notice)('autorizacion', CarbonImmutable::now('UTC')->subMinutes(3));
    ($this->notice)('cargo', CarbonImmutable::now('UTC')->subMinutes(2));
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $second = BankEmail::query()->where('gmail_message_id', 'cargo')->sole();
    expect(BankEmail::query()->where('gmail_message_id', 'autorizacion')->sole()->status)->toBe('processed')
        ->and($second->status)->toBe('needs_review')
        ->and($second->error_reason)->toContain('Posible duplicado')
        ->and(Transaction::query()->count())->toBe(1);
});

it('no sospecha de avisos alejados en el tiempo, de otro importe o de otro tipo', function (Closure $second, array $movement) {
    $this->gmail->ids = ['primero'];
    ($this->notice)('primero', CarbonImmutable::now('UTC')->subHours(3));
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $this->gmail->ids = ['segundo'];
    $second->call($this);
    $this->parser->movements = [mailExtraction($movement)];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->where('gmail_message_id', 'segundo')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->count())->toBe(2);
})->with([
    'dos horas después' => [fn () => ($this->notice)('segundo', CarbonImmutable::now('UTC')->subHour()), []],
    'otro importe' => [fn () => ($this->notice)('segundo', CarbonImmutable::now('UTC')->subHours(3)->addMinute(), 'Compra confirmada de 13,50 EUR.'), ['amount' => '13.50']],
    'un ingreso' => [fn () => ($this->notice)('segundo', CarbonImmutable::now('UTC')->subHours(3)->addMinute(), 'Ingreso recibido de 12,50 EUR.'), ['kind' => 'income']],
]);

it('no cuenta como duplicado un movimiento anulado', function () {
    $this->gmail->ids = ['primero'];
    ($this->notice)('primero', CarbonImmutable::now('UTC')->subMinutes(5));
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    app(VoidTransaction::class)->execute($this->owner, Transaction::query()->sole()->id);

    $this->gmail->ids = ['segundo'];
    ($this->notice)('segundo', CarbonImmutable::now('UTC')->subMinutes(4));
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->where('gmail_message_id', 'segundo')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->where('status', '!=', Transaction::STATUS_VOIDED)->count())->toBe(1);
});

it('apunta los demás movimientos de un aviso con un posible duplicado y lo deja en revisión', function () {
    $this->gmail->ids = ['primero'];
    ($this->notice)('primero', CarbonImmutable::now('UTC')->subMinutes(5));
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $this->gmail->ids = ['resumen'];
    ($this->notice)('resumen', CarbonImmutable::now('UTC')->subMinutes(4), 'Compras: 12,50 EUR en Comercio de prueba y 7,25 EUR en Otra tienda.');
    $this->parser->movements = [mailExtraction(), mailExtraction(['amount' => '7.25', 'description' => 'Otra tienda'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    $summary = BankEmail::query()->where('gmail_message_id', 'resumen')->sole();
    expect($summary->status)->toBe('needs_review')
        ->and($summary->error_reason)->toContain('Posible duplicado')
        ->and($summary->transaction_ids)->toHaveCount(1)
        ->and(Transaction::query()->pluck('amount_minor')->sort()->values()->all())->toBe([725, 1250]);
});
