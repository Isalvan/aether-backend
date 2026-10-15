<?php

namespace Zenith\Planning\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class ActiveScheduleWeek
{
    public static function calculate(string $startDate, string $date, int $weeksCount, ?int $manualWeek = null): int
    {
        if ($manualWeek !== null) {
            return $manualWeek;
        }
        if ($date < $startDate) {
            return 0;
        }
        $start = CarbonImmutable::parse($startDate, 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $day = CarbonImmutable::parse($date, 'UTC')->startOfWeek(CarbonInterface::MONDAY);

        return intdiv((int) $start->diffInDays($day), 7) % $weeksCount;
    }
}
