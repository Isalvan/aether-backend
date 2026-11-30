<?php

use Zenith\Achievements\AchievementEngine;
use Zenith\Achievements\Catalog;

/*
 * Mismos historiales sintéticos por el motor de la aplicación (zenith-fit/src/utils/achievements/engine.js)
 * y por el port PHP. La fixture se regenera con tools/zenith/achievements-parity.mjs.
 */

dataset('historiales de logros', function () {
    $fixture = json_decode(file_get_contents(__DIR__.'/../../Fixtures/zenith/achievements-parity.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($fixture as $name => $case) {
        yield $name => [$case['input'], $case['expected']];
    }
});

/** Compara con tolerancia de coma flotante y sin distinguir 5 de 5.0. */
function expectSameValues(mixed $actual, mixed $expected, string $path): void
{
    if (is_array($expected)) {
        expect($actual)->toBeArray($path)->and(array_keys($actual))->toEqual(array_keys($expected), $path);
        foreach ($expected as $key => $value) {
            expectSameValues($actual[$key], $value, $path.'.'.$key);
        }

        return;
    }
    if (is_int($expected) || is_float($expected)) {
        expect(is_int($actual) || is_float($actual))->toBeTrue($path)->and(abs($actual - $expected))->toBeLessThan(1e-9, $path);

        return;
    }
    expect($actual)->toBe($expected, $path);
}

it('copia el catálogo de la aplicación', function () {
    expect(Catalog::achievements())->toHaveCount(33)->and(Catalog::levels())->toHaveCount(4)->and(Catalog::treeNodes())->toHaveCount(10)
        ->and(array_unique(array_column(Catalog::achievements(), 'id')))->toHaveCount(33);
});

it('calcula los mismos logros, árbol y resumen que la aplicación', function (array $input, array $expected) {
    $result = app(AchievementEngine::class)->evaluate($input);
    expectSameValues($result['list'], $expected['list'], 'list');
    expectSameValues($result['tree'], $expected['tree'], 'tree');
    expectSameValues($result['summary'], $expected['summary'], 'summary');
})->with('historiales de logros');
