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

it('manda a revisión fechas no ISO, sin desfase o imposibles', function (string $date) {
    $this->parser->movements = [mailExtraction(['date' => $date])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review')->and(Transaction::query()->count())->toBe(0);
})->with([
    'española' => ['23/11/2026'], 'hora sin desfase' => ['2026-11-23T14:05:00'],
    'hora imposible' => ['2026-11-23T25:00:00+01:00'], 'día imposible' => ['2026-02-30T10:00:00Z'],
    'texto' => ['23 de noviembre de 2026'],
]);

it('manda a revisión una fecha ISO con hora más de un día en el futuro', function () {
    $this->parser->movements = [mailExtraction(['date' => CarbonImmutable::now('UTC')->addDays(3)->format('Y-m-d\TH:i:sP')])];
    $this->artisan('flowt:mail:sync')->assertSuccessful();
    expect(BankEmail::query()->sole()->status)->toBe('needs_review');
});

it('calcula el instante de cada forma admitida', function (string $value, ?string $expected) {
    expect(ValidateMailMovements::occurredAt($value, 'Europe/Madrid')?->utc()->toISOString())->toBe($expected);
})->with([
    'día' => ['2026-11-23', '2026-11-22T23:00:00.000000Z'],
    'desfase' => ['2026-11-23T14:05:00+01:00', '2026-11-23T13:05:00.000000Z'],
    'zulu sin segundos' => ['2026-07-01T08:30Z', '2026-07-01T08:30:00.000000Z'],
    'mes imposible' => ['2026-13-01', null],
]);

it('lee en el respaldo la fecha española con el día antes que el mes', function (string $text, string $expected) {
    expect(app(RegexBankEmailParser::class)->parse($text, '2026-11-28')[0]['date'])->toBe($expected);
})->with([
    'barras' => ['Compra de 12,50 EUR el 03/11/2026 en Comercio.', '2026-11-03'],
    'guiones y año corto' => ['Compra de 12,50 EUR el 3-11-26 en Comercio.', '2026-11-03'],
    'sin fecha' => ['Compra de 12,50 EUR en Comercio.', '2026-11-28'],
]);
