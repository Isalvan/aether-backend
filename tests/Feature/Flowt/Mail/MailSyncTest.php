<?php

use Carbon\CarbonImmutable;
use Flowt\Categories\Models\Category;
use Flowt\Mail\GmailMessage;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\Models\MailSettings;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Transactions\Models\Transaction;
use Flowt\Wallets\WalletBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../../Support/MailTesting.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    [$this->gmail, $this->parser] = mailDoubles();
    $this->owner = flowtUser();
    $this->connection = mailConfigure($this->owner);
    $this->wallet = flowtWallet($this->owner, ['wallet_type' => 'primary']);
});

it('contabiliza un correo claro y conserva la idempotencia entre sondeos', function () {
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    $transaction = Transaction::query()->sole();
    expect($email->status)->toBe('processed')->and($email->attempts)->toBe(1)
        ->and($email->transaction_ids)->toBe([$transaction->id])->and($this->parser->calls)->toBe(1)
        ->and($transaction->amount_minor)->toBe(1250)->and($transaction->source)->toBe('email')
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(-1250)
        ->and(DB::table('flowt_mail_movements')->count())->toBe(1);
});

it('envía baja confianza a revisión y permite aprobar con correcciones', function () {
    $this->parser->movements = [mailExtraction(['confidence' => 65])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [mailCorrection(['wallet_id' => $this->wallet->id])]])->assertOk();
    expect(Transaction::query()->sole()->amount_minor)->toBe(1234);
});

it('usa regex con confianza baja si la IA falla aunque se baje el umbral', function () {
    $this->parser->fail = true;
    MailSettings::forUser($this->owner->id)->update(['confidence_threshold' => 0]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')->and($email->extracted_movements[0]['confidence'])->toBe(25)
        ->and(Transaction::query()->count())->toBe(0);
});

it('manda a revisión un fallo total de extracción, como Flowt, sin reintentar la IA', function (bool $fail) {
    $this->parser->fail = $fail;
    $this->parser->movements = [];
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage('mensaje-sintetico', null, 'avisos@banco.example.test', 'Aviso de prueba', CarbonImmutable::now('UTC'), 'Sin importe identificable.', true);
    for ($i = 0; $i < 3; $i++) {
        $this->artisan('flowt:mail:sync')->assertSuccessful();
    }
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')->and($email->attempts)->toBe(1)->and($this->parser->calls)->toBe(1)
        ->and($email->error_reason)->toBe('Fallo total en extracción automática.')->and(Transaction::query()->count())->toBe(0);
})->with(['la IA falla' => [true], 'la IA no encuentra nada' => [false]]);

it('apunta los movimientos válidos de un correo y lo deja en revisión por los descartados', function () {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage('mensaje-sintetico', null, 'avisos@banco.example.test', 'Aviso', CarbonImmutable::now('UTC'), 'Compra de 12,50 EUR y compra de 7,25 EUR.', true);
    $this->parser->movements = [mailExtraction(), mailExtraction(['amount' => '7.25', 'description' => 'Otra', 'confidence' => 70])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')->and($email->error_reason)->toStartWith('Extracción parcial')
        ->and($email->transaction_ids)->toHaveCount(1)->and(Transaction::query()->sole()->amount_minor)->toBe(1250);
    mailLogin($this, $this->owner);
    $this->postJson('/api/v1/flowt/mail/emails/'.$email->id.'/approve', ['movements' => [mailCorrection(['amount_minor' => 725, 'wallet_id' => $this->wallet->id])]])->assertOk();
    expect(Transaction::query()->count())->toBe(2)->and($email->fresh()->status)->toBe('processed')->and($email->fresh()->transaction_ids)->toHaveCount(2);
});

it('manda entero a revisión un correo con más de diez movimientos', function () {
    $this->parser->movements = array_map(fn (int $i): array => mailExtraction(['description' => 'Compra '.$i]), range(1, 11));
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->error_reason)->toBe('Excede máximo de movimientos por correo.')->and(Transaction::query()->count())->toBe(0);
});

it('registra antes de leer y reintenta una lectura fallida sin depender del cursor', function () {
    $this->gmail->failReading = true;
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('failed');
    $this->gmail->failReading = false;
    $this->gmail->ids = [];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed')->and(BankEmail::query()->sole()->attempts)->toBe(2);
});

it('no avanza el cursor si falla Gmail y aun así reintenta correos registrados', function () {
    $before = $this->connection->last_read_at->toISOString();
    mailRecord($this->owner, ['status' => 'failed', 'attempts' => 1]);
    $this->gmail->failListing = true;
    $this->artisan('flowt:mail:sync')->assertFailed();
    expect($this->connection->fresh()->last_read_at->toISOString())->toBe($before)
        ->and(BankEmail::query()->sole()->status)->toBe('processed');
});

it('tapa datos sensibles antes de invocar el parser y limita a 2000 caracteres', function () {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', null, 'avisos@banco.example.test', 'Compra confirmada', CarbonImmutable::now('UTC'),
        'Compra 12,50 EUR. IBAN ES00 0000 0000 0000 0000 0000. Tarjeta 0000 1111 2222 3333. DNI 00000000T. NIE X0000000T. '.str_repeat('Texto ficticio. ', 300), true,
    );
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $text = $this->parser->texts[0];
    expect(mb_strlen($text))->toBeLessThanOrEqual(2000)
        ->and($text)->not->toContain('ES00 0000', '0000 1111 2222 3333', '00000000T', 'X0000000T')
        ->and($text)->toContain('[CUENTA_REDACTADA]', '[TARJETA_REDACTADA]', '[ID_REDACTADO]');
});

it('descarta solo el movimiento inválido y apunta el válido del mismo correo', function (array $changes) {
    $this->parser->movements = [mailExtraction(), mailExtraction(['description' => 'Otro', ...$changes])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and(Transaction::query()->sole()->amount_minor)->toBe(1250);
})->with([
    'importe inventado' => [['amount' => '98.76']], 'importe cero' => [['amount' => '0.00']],
    'importe excesivo' => [['amount' => '100000.00']], 'divisa no admitida' => [['currency' => 'USD']],
    'tipo no admitido' => [['kind' => 'transfer']], 'concepto largo' => [['description' => str_repeat('x', 101)]],
    'importe no numérico' => [['amount' => '12,50']], 'confianza no entera' => [['confidence' => 'alta']],
]);

it('requiere revisar correos sin autenticación alineada aunque la IA esté segura', function () {
    $message = $this->gmail->messages['mensaje-sintetico'];
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage($message->id, null, $message->sender, $message->subject, $message->receivedAt, $message->body, false);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
});

it('ignora categorías ajenas o incompatibles sin perder el movimiento claro', function () {
    $category = Category::query()->create(['user_id' => flowtUser()->id, 'label' => 'Categoría ajena', 'kind' => 'expense']);
    $this->parser->movements = [mailExtraction(['category_id' => $category->id])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(Transaction::query()->sole()->category_id)->toBeNull()->and(Transaction::query()->sole()->suggested_category_id)->toBeNull();
});

it('usa la cartera de una suscripción inequívoca existente', function () {
    $wallet = flowtWallet($this->owner, ['name' => 'Suscripciones', 'wallet_type' => 'subscriptions']);
    $subscription = Subscription::query()->create([
        'user_id' => $this->owner->id, 'wallet_id' => $wallet->id, 'name' => 'Comercio de prueba', 'total_amount_minor' => 1250,
        'currency' => 'EUR', 'frequency' => 'monthly', 'start_date' => now()->subYear()->toDateString(), 'payment_day' => 1, 'category' => 'software', 'color' => '#8b5cf6',
    ]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $transaction = Transaction::query()->sole();
    expect($transaction->subscription_id)->toBe($subscription->id)->and($transaction->entries()->sole()->wallet_id)->toBe($wallet->id);
});

it('aísla el mismo id Gmail por usuario y permite limitar el sondeo por cuenta', function () {
    $other = flowtUser();
    mailConfigure($other);
    flowtWallet($other, ['wallet_type' => 'primary']);
    $this->artisan('flowt:mail:sync', ['--user' => $this->owner->id])->assertSuccessful();
    expect($this->gmail->listedUsers)->toBe([$this->owner->id])->and(BankEmail::query()->count())->toBe(1);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->count())->toBe(2)->and(Transaction::query()->count())->toBe(2)
        ->and(Transaction::query()->where('user_id', $other->id)->sole()->amount_minor)->toBe(1250);
});

it('no consulta cuentas desactivadas ni configuraciones deshabilitadas', function () {
    MailSettings::forUser($this->owner->id)->update(['enabled' => false]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect($this->gmail->listedUsers)->toBe([]);
    MailSettings::forUser($this->owner->id)->update(['enabled' => true]);
    $this->owner->update(['status' => 'disabled']);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect($this->gmail->listedUsers)->toBe([]);
});

it('comprueba el remitente exacto sin confiar solo en el filtro de Gmail', function () {
    $message = $this->gmail->messages['mensaje-sintetico'];
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage($message->id, null, 'suplantador@example.test', $message->subject, $message->receivedAt, $message->body, true);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and($this->parser->calls)->toBe(0);
});

it('propone una categoría propia válida sin asignarla y revisa si falta la cartera principal', function () {
    $category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Propia', 'kind' => 'expense']);
    $this->parser->movements = [mailExtraction(['category_id' => $category->id, 'category_confidence' => 'media'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $transaction = Transaction::query()->sole();
    expect($transaction->category_id)->toBeNull()->and($transaction->suggested_category_id)->toBe($category->id)
        ->and($transaction->suggested_category_confidence)->toBe('media');
    $this->wallet->update(['is_active' => false]);
    $this->gmail->ids = ['otro-mensaje'];
    $message = $this->gmail->messages['mensaje-sintetico'];
    $this->gmail->messages['otro-mensaje'] = new GmailMessage('otro-mensaje', null, $message->sender, $message->subject, $message->receivedAt, $message->body, true);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->where('gmail_message_id', 'otro-mensaje')->sole()->status)->toBe('needs_review')
        ->and(Transaction::query()->count())->toBe(1);
});

it('recupera processing abandonado y cierra como failed el tercer intento interrumpido', function () {
    $email = mailRecord($this->owner, ['status' => 'processing', 'attempts' => 1, 'processing_started_at' => now()->subMinutes(11), 'processing_token' => (string) Str::uuid7()]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect($email->fresh()->status)->toBe('processed')->and($email->fresh()->attempts)->toBe(2);
    $third = mailRecord($this->owner, ['gmail_message_id' => 'interrumpido', 'status' => 'processing', 'attempts' => 3, 'processing_started_at' => now()->subMinutes(11), 'processing_token' => (string) Str::uuid7()]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect($third->fresh()->status)->toBe('failed')->and($third->fresh()->attempts)->toBe(3)
        ->and($third->fresh()->processing_token)->toBeNull()->and(Transaction::query()->count())->toBe(1);
});

it('valida importes europeos completos sin juntar dígitos de fechas o referencias', function () {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage('mensaje-sintetico', null, 'avisos@banco.example.test', 'Compra', CarbonImmutable::now('UTC'), 'Compra confirmada de 1.234,56 EUR.', true);
    $this->parser->movements = [mailExtraction(['amount' => '1234.56'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(Transaction::query()->sole()->amount_minor)->toBe(123456);
});

it('no usa una nueva cuenta Gmail para leer pendientes de la anterior ni mueve su cursor', function () {
    $cursor = now()->utc()->subDays(20)->startOfSecond();
    $this->gmail->duringListing = function () use ($cursor): void {
        $this->connection->newQuery()->whereKey($this->connection->id)->update(['gmail_account' => 'otra-cuenta@example.test', 'last_read_at' => $cursor]);
    };
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and($this->gmail->reads)->toBe(0)
        ->and($this->connection->fresh()->last_read_at->toISOString())->toBe($cursor->toISOString())
        ->and(Transaction::query()->count())->toBe(0);
});

it('respeta una desactivación de cuenta o un nuevo umbral durante la extracción', function (string $change) {
    $this->parser->duringParsing = function () use ($change): void {
        if ($change === 'cuenta') {
            $this->owner->update(['status' => 'disabled']);
        } else {
            MailSettings::forUser($this->owner->id)->update(['confidence_threshold' => 100]);
        }
    };
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
})->with(['cuenta', 'umbral']);

it('no contabiliza avisos anteriores al comienzo de la conexión', function () {
    $this->connection->update(['read_from_at' => now()->utc()->addMinute()]);
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and($this->parser->calls)->toBe(0)
        ->and(Transaction::query()->count())->toBe(0);
});

it('contabiliza un ingreso confirmado con signo positivo en la cartera principal', function () {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage('mensaje-sintetico', null, 'avisos@banco.example.test', 'Ingreso confirmado', CarbonImmutable::now('UTC'), 'Ingreso confirmado de 12,50 EUR por concepto de devolución.', true);
    $this->parser->movements = [mailExtraction(['kind' => 'income', 'description' => 'Devolución'])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(Transaction::query()->sole()->kind)->toBe('income')
        ->and(app(WalletBalances::class)->forWallet($this->owner->id, $this->wallet->id))->toBe(1250);
});

it('impide que un procesador con permiso de trabajo caducado contabilice y recupera el correo después', function () {
    $this->parser->duringParsing = function (): void {
        BankEmail::query()->sole()->update(['processing_token' => (string) Str::uuid7()]);
    };
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processing')->and(Transaction::query()->count())->toBe(0);
    $this->parser->duringParsing = null;
    $this->travel(11)->minutes();
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed')->and(Transaction::query()->count())->toBe(1);
});

it('envía a revisión una extracción con movimientos duplicados y confianza alta sin contabilizar ninguno', function () {
    $this->parser->movements = [mailExtraction(['confidence' => 99]), mailExtraction(['confidence' => 99])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')
        ->and($email->error_reason)->toContain('duplicados')
        ->and(Transaction::query()->count())->toBe(0)
        ->and(DB::table('flowt_mail_movements')->count())->toBe(0);
});

it('envía a revisión un remitente ambiguo y acepta remitente con nombre o dirección suelta', function () {
    MailSettings::forUser($this->owner->id)->update(['senders' => ['avisos@banco.test', 'x@evil.test']]);
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', null, '"x@evil.test <avisos@banco.test>" <x@evil.test>', 'Compra confirmada',
        CarbonImmutable::now('UTC'), 'Compra confirmada de 12,50 EUR en Comercio de prueba.', true,
    );
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $ambiguous = BankEmail::query()->where('gmail_message_id', 'mensaje-sintetico')->sole();
    expect($ambiguous->status)->toBe('needs_review')
        ->and($ambiguous->error_reason)->not->toBeNull()
        ->and($this->parser->calls)->toBe(0)
        ->and(Transaction::query()->count())->toBe(0);

    $this->gmail->ids = ['con-nombre', 'direccion-suelta'];
    $this->gmail->messages['con-nombre'] = new GmailMessage(
        'con-nombre', null, 'Banco <avisos@banco.test>', 'Compra confirmada',
        CarbonImmutable::now('UTC'), 'Compra confirmada de 12,50 EUR en Comercio de prueba.', true,
    );
    $this->gmail->messages['direccion-suelta'] = new GmailMessage(
        'direccion-suelta', null, 'avisos@banco.test', 'Compra confirmada',
        // Dos horas después: dos avisos iguales del mismo minuto irían a revisión como posible duplicado.
        CarbonImmutable::now('UTC')->subHours(2), 'Compra confirmada de 12,50 EUR en Comercio de prueba.', true,
    );
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->where('gmail_message_id', 'con-nombre')->sole()->status)->toBe('processed')
        ->and(BankEmail::query()->where('gmail_message_id', 'direccion-suelta')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->count())->toBe(2);
});

it('comprueba que el importe exacto aparece escrito en el cuerpo', function (string $body, string $validAmount, int $expectedMinor, ?string $rejectedAmount) {
    $this->gmail->messages['mensaje-sintetico'] = new GmailMessage(
        'mensaje-sintetico', null, 'avisos@banco.example.test', 'Compra', CarbonImmutable::now('UTC'), $body, true,
    );
    if ($rejectedAmount !== null) {
        $this->parser->movements = [mailExtraction(['amount' => $rejectedAmount])];
        $this->artisan('flowt:mail:sync')->assertSuccessful();
        expect(BankEmail::query()->where('gmail_message_id', 'mensaje-sintetico')->sole()->status)->toBe('needs_review')
            ->and(Transaction::query()->count())->toBe(0);
    }

    $this->gmail->ids = ['mensaje-valido'];
    $this->gmail->messages['mensaje-valido'] = new GmailMessage(
        'mensaje-valido', null, 'avisos@banco.example.test', 'Compra', CarbonImmutable::now('UTC'), $body, true,
    );
    $this->parser->movements = [mailExtraction(['amount' => $validAmount])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->where('gmail_message_id', 'mensaje-valido')->sole()->status)->toBe('processed')
        ->and(Transaction::query()->sole()->amount_minor)->toBe($expectedMinor);
})->with([
    'miles con espacio' => ['Compra de 1 234,56 EUR', '1234.56', 123456, '1234.65'],
    'miles con espacio duro' => ["Compra de 1\u{00A0}234,56 EUR", '1234.56', 123456, '4321.56'],
    'miles con punto' => ['Compra de 1.234,56 EUR', '1234.56', 123456, '99.99'],
    'decimales simples' => ['Compra de 12,50 EUR', '12.50', 1250, '13.50'],
    'entero' => ['Compra de 30 EUR', '30.00', 3000, '31.00'],
    'el saldo no es el importe' => ['Compra de 2,50 EUR. Saldo disponible 1.312,50 EUR', '2.50', 250, '12.50'],
    'mismas cifras, otro valor' => ['Compra de 1.250,00 EUR', '1250.00', 125000, '125.00'],
    'una fecha con puntos' => ['Compra de 9,99 EUR el 19.12.2026', '9.99', 999, '19.12'],
    'miles en inglés' => ['Compra de 1,234.56 EUR', '1234.56', 123456, '234.56'],
    'decimal con punto' => ['Compra de 12.5 EUR', '12.50', 1250, '125.00'],
]);

it('acota los campos de texto de la extracción antes de guardarla aunque el movimiento se rechace', function () {
    $longText = str_repeat('Texto libre del cuerpo ', 20).'COLA-SECRETA';
    $this->parser->movements = [mailExtraction(['description' => $longText])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    $email = BankEmail::query()->sole();
    expect($email->status)->toBe('needs_review')
        ->and(mb_strlen($email->extracted_movements[0]['description']))->toBe(100)
        ->and($email->extracted_movements[0]['description'])->not->toContain('COLA-SECRETA')
        ->and(Transaction::query()->count())->toBe(0);
});
