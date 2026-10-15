<?php

namespace Zenith\Compliance\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Platform\Accounts\Models\UserPreference;

class EvaluateAffectedWeeks
{
    public function __construct(private EvaluateWeek $evaluate) {}

    public function execute(string $userId, string ...$dates): void
    {
        $now = CarbonImmutable::now(UserPreference::forUser($userId)->timezone);
        $weeks = [];
        foreach ($dates as $date) {
            $start = CarbonImmutable::parse($date, $now->timezone)->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
            if ($start->lte($now)) {
                $weeks[$start->toDateString()] = true;
            }
        }
        foreach (array_keys($weeks) as $week) {
            $this->evaluate->execute($userId, $week);
        }
    }
}
