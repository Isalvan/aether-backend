<?php

use Carbon\CarbonImmutable;
use Flowt\Mail\Models\BankEmail;
use Flowt\Mail\RegexBankEmailParser;
use Flowt\Mail\ValidateMailMovements;
use Flowt\Transactions\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('conserva el instante de una fecha ISO con hora y desfase', function () {
    $local = CarbonImmutable::now('Europe/Madrid')->subHours(2)->startOfSecond();
    $this->parser->movements = [mailExtraction(['date' => $local->format('Y-m-d\TH:i:sP')])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed')
        ->and(Transaction::query()->sole()->occurred_at->toISOString())->toBe($local->utc()->toISOString());
});

it('interpreta una fecha sola como el inicio del día local', function () {
    $day = CarbonImmutable::now($this->timezone)->subDay();
    $this->parser->movements = [mailExtraction(['date' => $day->toDateString()])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(Transaction::query()->sole()->occurred_at->toISOString())->toBe($day->startOfDay()->utc()->toISOString());
});

it('lee las fechas españolas, la hora sin desfase en la zona del usuario y lo que no entiende como la fecha del correo', function (Closure $date, Closure $expected) {
    // Reloj congelado: la fecha de entrada y la esperada se calculan en el mismo segundo.
    $this->freezeSecond();
    $this->parser->movements = [mailExtraction(['date' => $date()])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('processed')
        ->and(Transaction::query()->sole()->occurred_at->toISOString())->toBe($expected()->utc()->toISOString());
})->with([
    'española' => [fn () => now('Europe/Madrid')->subDay()->format('d/m/Y'), fn () => CarbonImmutable::now('Europe/Madrid')->subDay()->startOfDay()],
    'hora sin desfase' => [fn () => now('Europe/Madrid')->subHour()->format('Y-m-d\TH:i:s'), fn () => CarbonImmutable::now('Europe/Madrid')->subHour()->startOfSecond()],
    'hora imposible' => [fn () => now()->format('Y-m-d').'T25:00:00+01:00', fn () => BankEmail::query()->sole()->received_at],
    'texto' => [fn () => '23 de noviembre', fn () => BankEmail::query()->sole()->received_at],
]);

it('descarta a revisión un movimiento a más de siete días de la fecha del correo', function (int $days) {
    $this->parser->movements = [mailExtraction(['date' => CarbonImmutable::now('UTC')->addDays($days)->format('Y-m-d\TH:i:sP')])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
})->with(['futuro' => [9], 'pasado' => [-9]]);

it('calcula el instante de cada forma admitida', function (string $value, ?string $expected) {
    $email = CarbonImmutable::parse('2026-11-23T12:00:00Z');
    expect(ValidateMailMovements::movementDate($value, $email, 'Europe/Madrid')?->utc()->toISOString())->toBe($expected);
})->with([
    'día' => ['2026-11-23', '2026-11-22T23:00:00.000000Z'],
    'desfase' => ['2026-11-23T14:05:00+01:00', '2026-11-23T13:05:00.000000Z'],
    'zulu sin segundos' => ['2026-11-23T08:30Z', '2026-11-23T08:30:00.000000Z'],
    'barras' => ['20/11/26', '2026-11-19T23:00:00.000000Z'],
    'hora local sin desfase' => ['2026-11-23T10:30:00', '2026-11-23T09:30:00.000000Z'],
    'siete días naturales antes' => ['2026-11-16', '2026-11-15T23:00:00.000000Z'],
    'siete días naturales después' => ['30/11/2026', '2026-11-29T23:00:00.000000Z'],
    'ocho días naturales antes' => ['2026-11-15', null],
    'ocho días con hora' => ['2026-11-15T23:30:00+01:00', null],
    'mes imposible' => ['2026-13-01', '2026-11-23T12:00:00.000000Z'],
    'lejana' => ['2026-10-01', null],
]);

it('lee en el respaldo la fecha española con el día antes que el mes', function (string $text, string $expected) {
    expect(app(RegexBankEmailParser::class)->parse($text, '2026-11-28')[0]['date'])->toBe($expected);
})->with([
    'barras' => ['Compra de 12,50 EUR el 03/11/2026 en Comercio.', '2026-11-03'],
    'guiones y año corto' => ['Compra de 12,50 EUR el 3-11-26 en Comercio.', '2026-11-03'],
    'sin fecha' => ['Compra de 12,50 EUR en Comercio.', '2026-11-28'],
]);
