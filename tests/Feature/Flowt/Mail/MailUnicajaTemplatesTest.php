<?php

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\SanitizeBankEmail;
use Flowt\Mail\UnicajaNoticeParser;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

/** Un aviso con la estructura de Unicaja: saludo, frase del movimiento y despedida. Datos sintéticos. */
function unicajaTemplateBody(string $sentence): string
{
    return '<html><body><p>Pulsa aquí si no visualizas correctamente este email</p><h1>Tienes un aviso nuevo</h1>'
        .'<p>Hola, Cliente: '.$sentence.' Atentamente, El equipo de Unicaja.</p><p>¿Te podemos ayudar? 900 00 00 00</p></body></html>';
}

beforeEach(function () {
    $this->emailDate = CarbonImmutable::parse('2026-12-18T13:21:49+01:00');
    $this->categories = Category::query()->whereNull('user_id')->whereNotNull('code')->pluck('id', 'code')->all();
    $this->read = fn (string $sentence): ?array => app(UnicajaNoticeParser::class)
        ->parse(app(SanitizeBankEmail::class)->clean(unicajaTemplateBody($sentence)), $this->emailDate, $this->categories);
});

it('lee sin IA las plantillas de Unicaja', function (string $sentence, string $kind, string $amount, string $description, int $confidence, bool $cash, ?string $category) {
    $movement = ($this->read)($sentence)[0];
    expect($movement)->toMatchArray([
        'kind' => $kind, 'amount' => $amount, 'description' => $description, 'confidence' => $confidence,
        'cash_withdrawal' => $cash, 'date' => '2026-12-18T13:21:49+01:00',
        'category_id' => $category === null ? null : $this->categories[$category],
    ]);
})->with([
    'compra con tarjeta' => ['Ha autorizado una operación de <b>57,86 EUR</b> con su tarjeta **1234 en tienda online, para cualquier aclaración puede llamar al teléfono de atención de tarjetas:900000000', 'expense', '57.86', 'tienda online', 100, false, null],
    'reintegro autorizado en cajero' => ['Ha autorizado una operación de 40,00 EUR con su tarjeta **1234 en cajero centro, para cualquier aclaración puede llamar', 'expense', '40.00', 'Reintegro en cajero', 100, true, null],
    'anulación' => ['Se ha anulado la autorización de 200,00 EUR en la cuenta xxxx-xxxxxx1234 en concepto de tienda de prueba.', 'income', '200.00', 'Anulación tienda de prueba', 100, false, 'reembolsos'],
    'cargo de tarjeta' => ['Se ha cargado la cantidad de <b>14,80 EUR</b> en la cuenta <b>1234-xxxxxx5678</b> en concepto de <b>"restaurante de prueba"</b>.', 'expense', '14.80', 'restaurante de prueba', 100, false, null],
    'reintegro cargado' => ['Se ha cargado la cantidad de 40,00 EUR en la cuenta 1234-xxxxxx5678 en concepto de "reintegro cajero".', 'expense', '40.00', 'Reintegro en cajero', 100, true, null],
    'bizum enviado' => ['Te informamos de que se ha cargado la cantidad de <b>8,50 EUR</b> en tu cuenta <b>1234-xxxxxx5678</b> en concepto de <b>bizum:cine</b>. En breve podrás ver la operación reflejada en tu Banca Digital.', 'expense', '8.50', 'bizum:cine', 100, false, null],
    'bizum sin concepto' => ['Te informamos de que se ha cargado la cantidad de 0,70 EUR en tu cuenta 1234-xxxxxx5678 en concepto de bizum:sin concepto. En breve podrás ver la operación reflejada en tu Banca Digital.', 'expense', '0.70', 'Bizum', 100, false, null],
    'traspaso a otra cuenta' => ['Te informamos de que se ha cargado la cantidad de 150,00 EUR en tu cuenta 1234-xxxxxx5678 en concepto de traspaso de dinero. En breve podrás ver la operación reflejada en tu Banca Digital.', 'expense', '150.00', 'Traspaso de dinero', 70, false, null],
    'ingreso recibido' => ['Se ha recibido un ingreso en la cuenta 1234-xxxxxx5678 por importe de 52,00 EUR en concepto de persona de prueba. Accede a tu Banca Digital para conocer todos los detalles.', 'income', '52.00', 'persona de prueba', 100, false, null],
    'nómina' => ['Te informamos de que se ha ingresado la nómina de <b>1.288,32 EUR</b> en tu cuenta <b>1234-xxxxxx5678</b>. Puedes comprobar tu saldo desde tu Banca Digital.', 'income', '1288.32', 'Nómina', 100, false, 'nomina'],
]);

it('no inventa nada con avisos que no encajan en una plantilla', function (string $sentence) {
    expect(($this->read)($sentence))->toBeNull();
})->with([
    'recarga' => ['Ha autorizado una operación de 10,00 EUR con su tarjeta **1234 en sistema de recargas, para cualquier aclaración puede llamar'],
    'operación denegada' => ['Se ha denegado una operación de 10,00 EUR con su tarjeta **1234 en tienda.'],
    'texto libre' => ['Tu tarjeta caduca pronto, pide la nueva en la app.'],
    'publicidad con importe' => ['Te regalamos 20,00 EUR si traes a un amigo.'],
]);

it('contabiliza un aviso de Unicaja aunque falle la IA y deja el resto a la revisión', function () {
    [$gmail, $parser] = mailDoubles();
    $owner = flowtUser();
    mailConfigure($owner, ['senders' => ['avisos@unicaja.example.test']]);
    flowtWallet($owner, ['wallet_type' => 'primary']);
    $parser->fail = true;
    $gmail->ids = ['cargo', 'raro'];
    $gmail->messages['cargo'] = new GmailMessage('cargo', null, 'avisos@unicaja.example.test', 'Nuevo movimiento', CarbonImmutable::now('UTC'),
        unicajaTemplateBody('Se ha cargado la cantidad de 14,80 EUR en la cuenta 1234-xxxxxx5678 en concepto de "restaurante de prueba".'), true);
    $gmail->messages['raro'] = new GmailMessage('raro', null, 'avisos@unicaja.example.test', 'Aviso', CarbonImmutable::now('UTC')->subHour(),
        unicajaTemplateBody('Se ha realizado una operación especial de 9,99 EUR en concepto de algo nuevo.'), true);
    $this->artisan('flowt:mail:sync')->assertSuccessful();

    expect(BankEmail::query()->where('gmail_message_id', 'cargo')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->sole())->amount_minor->toBe(1480)->concept->toBe('restaurante de prueba')
        ->and(BankEmail::query()->where('gmail_message_id', 'raro')->sole()->status)->toBe('needs_review');
});

it('no usa las plantillas de Unicaja para otros remitentes', function () {
    [$gmail, $parser] = mailDoubles();
    $owner = flowtUser();
    mailConfigure($owner);
    flowtWallet($owner, ['wallet_type' => 'primary']);
    $parser->fail = true;
    $gmail->messages['mensaje-sintetico'] = new GmailMessage('mensaje-sintetico', null, 'avisos@banco.example.test', 'Aviso', CarbonImmutable::now('UTC'),
        unicajaTemplateBody('Se ha cargado la cantidad de 14,80 EUR en la cuenta 1234-xxxxxx5678 en concepto de "restaurante de prueba".'), true);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
});
