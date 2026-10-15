<?php

use Zenith\Planning\Actions\ActiveScheduleWeek;

it('calculates the rotating Monday week with manual overrides and year boundaries', function (string $start, string $date, int $count, ?int $manual, int $expected) {
    expect(ActiveScheduleWeek::calculate($start, $date, $count, $manual))->toBe($expected);
})->with([
    'same week' => ['2026-10-14', '2026-10-18', 3, null, 0],
    'next Monday' => ['2026-10-14', '2026-10-19', 3, null, 1],
    'two weeks' => ['2026-10-14', '2026-10-26', 3, null, 2],
    'cycle wraps' => ['2026-10-14', '2026-11-02', 3, null, 0],
    'before start in same week' => ['2026-10-14', '2026-10-12', 3, null, 0],
    'before start in earlier week' => ['2026-10-14', '2026-09-12', 3, null, 0],
    'manual wins' => ['2026-10-14', '2026-11-02', 3, 2, 2],
    'manual zero' => ['2026-10-14', '2026-10-26', 3, 0, 0],
    'manual before start' => ['2026-10-14', '2026-10-12', 3, 2, 2],
    'year boundary same week' => ['2025-12-31', '2026-01-04', 3, null, 0],
    'year boundary next Monday' => ['2025-12-31', '2026-01-05', 3, null, 1],
    'one week cycle' => ['2025-12-31', '2026-10-13', 1, null, 0],
]);
