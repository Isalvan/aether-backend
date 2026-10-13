<?php

use Zenith\Streak\Actions\StreakCalculator;

it('calculates streaks from date sets with a table of weekly rules', function (array $trained, array $protected, int $goal, string $today, array $expected) {
    $result = (new StreakCalculator)->calculate($trained, $protected, $goal, $today);
    foreach ($expected as $key => $value) {
        $actual = array_key_exists($key, $result) ? $result[$key] : $result['current_week'][$key];
        expect($actual)->toBe($value);
    }
    expect($result['current_week']['days'])->toHaveCount(7)
        ->and($result['current_week']['days'][0]['date'])->toBe($result['current_week']['week_start']);
})->with([
    'no history, alive Tuesday' => [[], [], 4, '2026-10-13', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0, 'alive' => true, 'needed' => 4, 'remaining_days' => 6, 'completed' => false]],
    'no history, dead Sunday' => [[], [], 4, '2026-10-18', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0, 'alive' => false, 'remaining_days' => 1]],
    'two distinct training days, alive' => [['2026-10-12', '2026-10-13', '2026-10-13'], [], 4, '2026-10-13', ['training_days' => 2, 'current_days' => 2, 'needed' => 2, 'remaining_days' => 5, 'alive' => true]],
    'target already completed' => [['2026-10-12', '2026-10-13', '2026-10-14'], [], 3, '2026-10-14', ['current_days' => 3, 'current_weeks' => 1, 'best_weeks' => 1, 'completed' => true, 'bridge' => false, 'needed' => 0]],
    'protection reduces target' => [['2026-10-12'], ['2026-10-13'], 4, '2026-10-13', ['effective_target' => 3, 'protected_days' => 1, 'training_days' => 1, 'needed' => 2, 'remaining_days' => 5, 'alive' => true]],
    'completed through protection' => [['2026-10-12'], ['2026-10-13'], 2, '2026-10-13', ['current_days' => 1, 'current_weeks' => 1, 'best_weeks' => 1, 'completed' => true, 'bridge' => false]],
    'training wins on protected date' => [['2026-10-12'], ['2026-10-12'], 4, '2026-10-13', ['protected_days' => 0, 'training_days' => 1, 'effective_target' => 4, 'current_days' => 1]],
    'future dates ignored' => [['2026-10-12', '2026-10-14'], ['2026-10-15', '2027-10-15'], 4, '2026-10-13', ['training_days' => 1, 'protected_days' => 0, 'effective_target' => 4, 'current_days' => 1]],
    'only future dates' => [['2027-10-12'], ['2027-10-13'], 4, '2026-10-13', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0]],
    'previous bridge preserves earlier week' => [['2026-09-28', '2026-09-29', '2026-10-12'], ['2026-10-05', '2026-10-06'], 2, '2026-10-13', ['current_days' => 3, 'current_weeks' => 1, 'best_weeks' => 1, 'alive' => true]],
    'current bridge preserves preceding week without incrementing' => [['2026-10-05', '2026-10-06'], ['2026-10-12', '2026-10-13'], 2, '2026-10-13', ['current_days' => 2, 'current_weeks' => 1, 'best_weeks' => 1, 'bridge' => true, 'completed' => true, 'effective_target' => 0]],
    'all bridge weeks add zero' => [[], ['2026-10-05', '2026-10-06', '2026-10-12', '2026-10-13'], 2, '2026-10-13', ['current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 0, 'bridge' => true]],
    'dead current week drops current but preserves best' => [['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-12'], [], 4, '2026-10-18', ['alive' => false, 'current_days' => 0, 'current_weeks' => 0, 'best_weeks' => 1]],
    'incomplete week breaks previous chain' => [['2026-09-14', '2026-09-15', '2026-09-21', '2026-09-22', '2026-10-05', '2026-10-06', '2026-10-12'], [], 2, '2026-10-13', ['current_days' => 3, 'current_weeks' => 1, 'best_weeks' => 2]],
    'year boundary shares Monday week' => [['2025-12-22', '2025-12-23', '2025-12-29', '2025-12-30'], [], 2, '2026-01-01', ['week_start' => '2025-12-29', 'current_days' => 4, 'current_weeks' => 2, 'best_weeks' => 2, 'remaining_days' => 4]],
    'minimum goal is one' => [[], [], 0, '2026-10-18', ['weekly_goal' => 1, 'effective_target' => 1, 'needed' => 1, 'alive' => true]],
    'Sunday used today gives zero remaining' => [['2026-10-18'], [], 2, '2026-10-18', ['remaining_days' => 0, 'needed' => 1, 'alive' => false, 'current_days' => 0]],
    'today is still available when unused' => [['2026-10-12'], [], 2, '2026-10-18', ['remaining_days' => 1, 'needed' => 1, 'alive' => true, 'current_days' => 1]],
]);

it('marks future days without training or protection and resolves overlap in the daily detail', function () {
    $result = (new StreakCalculator)->calculate(['2026-10-12', '2026-10-14'], ['2026-10-12', '2026-10-13', '2026-10-14'], 4, '2026-10-13');
    expect($result['current_week']['days'][0])->toEqual(['date' => '2026-10-12', 'trained' => true, 'protected' => false, 'future' => false])
        ->and($result['current_week']['days'][1])->toEqual(['date' => '2026-10-13', 'trained' => false, 'protected' => true, 'future' => false])
        ->and($result['current_week']['days'][2])->toEqual(['date' => '2026-10-14', 'trained' => false, 'protected' => false, 'future' => true]);
});
