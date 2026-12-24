<?php

use Zenith\Achievements\AchievementEngine;
use Zenith\Achievements\Catalog;

/*
 * Mismos historiales sintéticos por la app (computeAchievements y tree de zenith-fit/src/stat-logic.ts)
 * y por AchievementEngine. La fixture se regenera con tools/zenith/achievements-parity.mjs.
 */

dataset('historiales de logros', function () {
    $fixture = json_decode(file_get_contents(__DIR__.'/../../Fixtures/zenith/achievements-parity.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($fixture as $name => $case) {
        yield $name => [$case['input'], $case['expected']];
    }
});

it('copia el catálogo de la app', function () {
    expect(Catalog::achievements())->toHaveCount(33)->and(Catalog::levels())->toHaveCount(4)->and(Catalog::treeNodes())->toHaveCount(10)
        ->and(array_unique(array_column(Catalog::achievements(), 'id')))->toHaveCount(33)
        ->and(array_unique(array_column(Catalog::achievements(), 'family')))->toHaveCount(6);
});

it('calcula los mismos niveles, avances, textos y árbol que la app', function (array $input, array $expected) {
    $result = app(AchievementEngine::class)->evaluate($input);
    foreach ($expected['list'] as $index => $item) {
        $actual = $result['list'][$index];
        $path = $item['id'];
        expect($actual['id'])->toBe($item['id'])
            ->and($actual['level'])->toBe($item['level'], $path.' nivel')
            ->and(abs($actual['ratio'] - $item['ratio']))->toBeLessThan(0.0002, $path.' avance')
            ->and($actual['progressLabel'])->toBe($item['progressLabel'], $path.' texto')
            ->and($actual['tiers'])->toBe($item['tiers'], $path.' niveles');
    }
    foreach ($expected['tree'] as $index => $node) {
        $actual = $result['tree']['nodes'][$index];
        expect($actual['id'])->toBe($node['id'])->and($actual['unlocked'])->toBe($node['unlocked'], $node['id'])
            ->and(array_column($actual['requirements'], 'met'))->toBe($node['met'], $node['id']);
    }
})->with('historiales de logros');
