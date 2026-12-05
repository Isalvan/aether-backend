<?php

use Flowt\Categories\Models\Category;
use Flowt\Mail\Models\MailSettings;
use Flowt\Receipts\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->parse('2026-11-20 12:00:00', 'UTC'));
    $this->owner = flowtUser();
    $this->wallet = flowtWallet($this->owner);
    MailSettings::query()->create(['user_id' => $this->owner->id, 'gemini_api_key' => 'clave-sintetica']);
    $this->category = Category::query()->create(['user_id' => $this->owner->id, 'label' => 'Súper', 'kind' => 'expense']);
    Auth::forgetGuards();
    $this->actingAs($this->owner, 'web')->withSession(['session_version' => $this->owner->session_version]);
});

function geminiReturns(mixed $ticket, string $finish = 'STOP'): void
{
    // Cada llamada sustituye la respuesta anterior: Http::fake acumula y gana el primer patrón.
    Http::swap(new HttpFactory);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
        'finishReason' => $finish, 'content' => ['parts' => [['text' => is_string($ticket) ? $ticket : json_encode($ticket)]]],
    ]]])]);
}

function ticketFromModel(array $overrides = []): array
{
    return [
        'es_ticket' => true, 'comercio' => 'Mercadona', 'fecha' => '2026-11-17', 'total' => 23.45, 'moneda' => 'eur',
        'category_id' => null, 'lineas' => [
            ['descripcion' => 'Leche entera 6x1L', 'cantidad' => 1, 'importe' => 5.94],
            ['descripcion' => 'Pizza', 'cantidad' => 2, 'importe' => '12,005'],
            ['descripcion' => 'Cupón', 'cantidad' => 1, 'importe' => -0.5],
        ], ...$overrides,
    ];
}

function scanTicket($test): TestResponse
{
    return $test->post('/api/v1/flowt/receipts/scan', ['image' => UploadedFile::fake()->image('ticket.jpg', 40, 60)], ['Accept' => 'application/json']);
}

it('lee el ticket, sanea importes y categoría y no guarda nada', function () {
    geminiReturns(ticketFromModel(['category_id' => strtoupper($this->category->id)]));
    scanTicket($this)->assertOk()
        ->assertJsonPath('data.merchant', 'Mercadona')->assertJsonPath('data.date', '2026-11-17')
        ->assertJsonPath('data.total_minor', 2345)->assertJsonPath('data.currency', 'EUR')
        ->assertJsonPath('data.lines.1.amount_minor', 1201)->assertJsonPath('data.lines.2.amount_minor', -50)
        ->assertJsonPath('data.lines_total_minor', 1745)->assertJsonPath('data.difference_minor', 600)
        ->assertJsonPath('data.balanced', false)->assertJsonPath('data.category.id', $this->category->id)
        ->assertJsonPath('data.category.code', null)->assertJsonPath('data.match', null);

    $food = Category::query()->whereNull('user_id')->where('code', 'alimentacion')->sole();
    geminiReturns(ticketFromModel(['category_id' => $food->id]));
    scanTicket($this)->assertOk()->assertJsonPath('data.category.code', 'alimentacion');

    Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('x-goog-api-key', 'clave-sintetica')
        && str_contains($request->url(), 'gemini-3.5-flash-lite:generateContent')
        && $request['contents'][0]['parts'][1]['inlineData']['mimeType'] === 'image/jpeg');
    expect(Receipt::query()->count())->toBe(0);
});

it('escanea con el modelo de Gemini que la cuenta eligió en Flowt', function () {
    MailSettings::query()->update(['model' => 'gemini-3.5-flash']);
    geminiReturns(ticketFromModel());
    scanTicket($this)->assertOk();

    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/models/gemini-3.5-flash:generateContent'));
});

it('propone el gasto ya registrado y prefiere el que nombra al comercio', function () {
    flowtPosted($this->owner, 'expense', 2345, [$this->wallet->id => -2345], ['concept' => 'Compra', 'occurred_at' => '2026-11-17T10:00:00Z']);
    $named = flowtPosted($this->owner, 'expense', 2346, [$this->wallet->id => -2346], ['concept' => 'Tarjeta MÉRCADONA Sevilla', 'occurred_at' => '2026-11-19T10:00:00Z']);
    flowtPosted($this->owner, 'expense', 2345, [$this->wallet->id => -2345], ['concept' => 'Mercadona lejos', 'occurred_at' => '2026-11-11T10:00:00Z']);
    geminiReturns(ticketFromModel());
    scanTicket($this)->assertOk()->assertJsonPath('data.match.id', $named->id);

    Receipt::query()->create(['user_id' => $this->owner->id, 'transaction_id' => $named->id, 'merchant' => 'Mercadona', 'lines' => [['description' => 'x', 'quantity' => 1, 'amount_minor' => 2346, 'people' => []]]]);
    geminiReturns(ticketFromModel());
    expect(scanTicket($this)->assertOk()->json('data.match.concept'))->toBe('Compra');
});

it('no propone gastos ajenos, ingresos ni sin fecha legible', function () {
    $other = flowtUser();
    flowtPosted($other, 'expense', 2345, [flowtWallet($other)->id => -2345], ['concept' => 'Mercadona', 'occurred_at' => '2026-11-17T10:00:00Z']);
    flowtPosted($this->owner, 'income', 2345, [$this->wallet->id => 2345], ['concept' => 'Mercadona', 'occurred_at' => '2026-11-17T10:00:00Z']);
    geminiReturns(ticketFromModel());
    scanTicket($this)->assertOk()->assertJsonPath('data.match', null);

    flowtPosted($this->owner, 'expense', 2345, [$this->wallet->id => -2345], ['concept' => 'Mercadona', 'occurred_at' => '2026-11-17T10:00:00Z']);
    geminiReturns(ticketFromModel(['fecha' => '2026-11-25']));
    scanTicket($this)->assertOk()->assertJsonPath('data.date', null)->assertJsonPath('data.match', null);
});

it('responde 422 cuando el modelo no devuelve un ticket válido', function (mixed $ticket, string $finish = 'STOP') {
    geminiReturns($ticket, $finish);
    scanTicket($this)->assertUnprocessable()->assertJsonValidationErrors('image')
        ->assertJsonPath('message', 'No he podido leer el ticket. Prueba con más luz y el ticket entero.');
})->with([
    'no es ticket' => [ticketFromModel(['es_ticket' => false])],
    'basura' => ['esto no es json'],
    'sin líneas' => [ticketFromModel(['lineas' => []])],
    'total cero' => [ticketFromModel(['total' => 0])],
    'total enorme' => [ticketFromModel(['total' => 10000.01])],
    'moneda inválida' => [ticketFromModel(['moneda' => 'euros'])],
    'cortado' => [ticketFromModel(), 'MAX_TOKENS'],
    'total ilegible' => [ticketFromModel(['total' => 'veinte'])],
]);

it('valida la imagen y exige clave de Gemini', function () {
    Http::fake();
    $this->post('/api/v1/flowt/receipts/scan', ['image' => UploadedFile::fake()->create('ticket.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('image');
    $this->post('/api/v1/flowt/receipts/scan', ['image' => UploadedFile::fake()->image('grande.jpg')->size(2049)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('image');
    MailSettings::query()->update(['gemini_api_key' => null]);
    scanTicket($this)->assertConflict();
    Http::assertNothingSent();
});

it('responde 503 si Gemini falla y limita a 10 lecturas por minuto', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 500)]);
    scanTicket($this)->assertStatus(503);
    foreach (range(2, 10) as $ignored) {
        scanTicket($this)->assertStatus(503);
    }
    scanTicket($this)->assertTooManyRequests();
});
