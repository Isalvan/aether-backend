<?php

namespace Zenith\Compliance\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Platform\Accounts\Models\UserPreference;
use Zenith\Compliance\Models\WeeklyCompliance;

class EvaluateRecentWeeks
{
    public const MAX_WEEKS = 104;

    public function __construct(private EvaluateWeek $evaluate) {}

    /** @return list<WeeklyCompliance> */
    public function execute(string $userId, int $weeks = 8): array
    {
        if ($weeks < 1 || $weeks > self::MAX_WEEKS) {
            throw new InvalidArgumentException('El número de semanas debe estar entre 1 y '.self::MAX_WEEKS.'.');
        }
        $start = CarbonImmutable::now(UserPreference::forUser($userId)->timezone)->startOfWeek(CarbonInterface::MONDAY);
        $states = [];
        for ($index = 0; $index < $weeks; $index++) {
            $states[] = $this->evaluate->execute($userId, $start->subWeeks($index)->toDateString());
        }

        return $states;
    }
}
