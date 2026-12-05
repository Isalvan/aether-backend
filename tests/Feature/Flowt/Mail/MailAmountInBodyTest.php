<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\ValidateMailMovements;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
});

it('acepta importes que aparecen como número completo en formato español, inglés o con separador de miles', function (string $body, string $amount, int $expectedMinor) {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo-sintetico', 'Banco de pruebas <avisos@banco.example.test>', 'Compra confirmada',
        CarbonImmutable::now('UTC'), $body, true,
    );
    $this->parser->movements = [mailExtraction(['amount' => $amount])];

    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->sole()->status)->toBe('processed')
        ->and(Transaction::query()->sole()->amount_minor)->toBe($expectedMinor);
})->with([
    'coma decimal' => ['Compra de 12,34 en Comercio de prueba.', '12.34', 1234],
    'punto decimal' => ['Purchase of 12.34 at Test Merchant.', '12.34', 1234],
    'con símbolo euro' => ['Cargo realizado: 12,34 € en Comercio.', '12.34', 1234],
    'con signo negativo' => ['Movimiento en cuenta: -12,34 EUR.', '12.34', 1234],
    'miles con punto (español)' => ['Transferencia de 1.234,56 EUR recibida.', '1234.56', 123456],
    'miles con coma (inglés)' => ['Payment of 1,234.56 EUR confirmed.', '1234.56', 123456],
    'miles con espacio' => ['Compra de 1 234,56 EUR en Comercio.', '1234.56', 123456],
    'miles con espacio duro' => ["Compra de 1\u{00A0}234,56 EUR en Comercio.", '1234.56', 123456],
    'entero sin decimales' => ['Cuota mensual de 12 EUR cobrada.', '12.00', 1200],
    'entero con coma y ceros' => ['Cuota mensual de 12,00 EUR cobrada.', '12', 1200],
    'divisa delante' => ['Importe autorizado: EUR 12,34.', '12.34', 1234],
    'punto de final de frase' => ['El cargo confirmado es de 12,34.', '12.34', 1234],
    'fecha corta antes de importe de tres cifras' => ['Operación 12/03/26 123,45 EUR en Comercio.', '123.45', 12345],
]);

it('rechaza un importe de 12,34 EUR cuando sus dígitos solo aparecen dentro de otro número o texto', function (string $body) {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', 'hilo-sintetico', 'Banco de pruebas <avisos@banco.example.test>', 'Aviso bancario',
        CarbonImmutable::now('UTC'), $body, true,
    );
    $this->parser->movements = [mailExtraction(['amount' => '12.34'])];

    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->sole()->status)->toBe('needs_review')
        ->and(Transaction::query()->count())->toBe(0);
})->with([
    'IBAN' => ['Aviso de cuenta IBAN ES12 3456 7890 1234 5678 9012 sin importe.'],
    'IBAN parcial sin redactar' => ['Cuenta destino IBAN ES12 3456 en revisión.'],
    'fecha con barras' => ['Operación registrada el 12/03/40 en su oficina.'],
    'fecha corta' => ['Fecha de valor 12/03/4 en oficina central.'],
    'importe mayor con mismos dígitos finales' => ['Compra confirmada de 112,34 EUR en Comercio.'],
    'tres dígitos tras la coma' => ['Tipo aplicado 12,345 en operación internacional.'],
    'referencia numérica' => ['Operación confirmada con REF 9123401 en su tarjeta.'],
]);

it('comprueba números completos en céntimos enteros y rechaza fragmentos de miles o fechas con puntos', function (int $amountMinor, string $body, bool $expected) {
    expect(ValidateMailMovements::amountInBody($amountMinor, $body))->toBe($expected);
})->with([
    'fragmento de miles español' => [23456, 'Compra de 1.234,56 EUR', false],
    'fragmento de miles inglés' => [23456, 'Purchase of 1,234.56 EUR', false],
    'fragmento de miles con espacio' => [23456, 'Compra de 1 234,56 EUR', false],
    'prefijo de miles con espacio' => [100, 'Compra de 1 234,56 EUR', false],
    'fecha con puntos' => [1203, 'Operación realizada el 12.03.2026.', false],
    'decimal de cuatro cifras' => [1234, 'Cambio aplicado: 12,3456 EUR.', false],
    'punto delante de decimales sin entero' => [5000, 'Comisión de .50 EUR.', false],
    'entero con miles español' => [123400, 'Transferencia de 1.234 EUR.', true],
    'entero con miles inglés' => [123400, 'Transfer of 1,234 EUR.', true],
    'céntimos exactos con cero inicial' => [50, 'Comisión de 0,50 EUR.', true],
]);
