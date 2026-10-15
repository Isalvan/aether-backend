<?php

use Flowt\Imports\ImportReport;
use Flowt\Imports\ImportSkipped;
use Flowt\Imports\SourceValue;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('convierte el decimal de diez posiciones a céntimos con enteros', function (int|float $source, int $expected, ?bool $rounded) {
    $report = new ImportReport;
    expect(SourceValue::minor($source, $report, 'synthetic'))->toBe($expected);
    if ($rounded !== null) {
        expect(isset($report->incidents['importe_redondeado']))->toBe($rounded);
    }
})->with([
    'suma binaria' => [0.1 + 0.2, 30, false],
    'medio céntimo' => [12.345, 1235, true],
    'exponente' => [1e-7, 0, true],
    'importe grande' => [1234567.89, 123456789, null],
    'entero' => [12, 1200, false],
    'cero' => [0, 0, false],
    'negativo' => [-12.345, -1235, true],
]);

it('rechaza valores que no representan dinero numérico y desbordamientos', function (mixed $value) {
    expect(fn () => SourceValue::minor($value))->toThrow(ImportSkipped::class);
})->with(['texto' => ['12.00'], 'nulo' => [null], 'booleano' => [true], 'lista' => [[1]], 'máximo' => [10000000001]]);

it('normaliza claves, decimales y campos volátiles al calcular el hash', function () {
    $first = ['id' => 'synthetic', 'nested' => ['b' => 0.1 + 0.2, 'a' => 1], 'updated_at' => '2026-10-13'];
    $second = ['updated_at' => '2026-10-14', 'nested' => ['a' => 1.0, 'b' => 0.3], 'id' => 'synthetic'];
    expect(SourceValue::hash($first))->toBe(SourceValue::hash($second));
});

it('solo admite fechas explícitas válidas de origen y las sitúa en UTC', function () {
    expect(SourceValue::date('2026-10-13'))->toBe('2026-10-13T00:00:00.000000Z')
        ->and(SourceValue::date('2026-10-13T12:34:56.123Z'))->toBe('2026-10-13T12:34:56.123000Z');
    expect(fn () => SourceValue::date('2026-02-30'))->toThrow(ImportSkipped::class);
    expect(fn () => SourceValue::date('tomorrow'))->toThrow(ImportSkipped::class);
    expect(fn () => SourceValue::date(null))->toThrow(ImportSkipped::class);
});
