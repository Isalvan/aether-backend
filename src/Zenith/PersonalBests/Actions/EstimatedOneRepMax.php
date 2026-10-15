<?php

namespace Zenith\PersonalBests\Actions;

class EstimatedOneRepMax
{
    public static function calculate(float $weight, int $reps): float
    {
        if ($weight <= 0 || $reps <= 0) {
            return 0.0;
        }
        // Use integer hundredths, so half-up rounding does not depend on float multiplication.
        $hundredths = (int) round($weight * 100, 0, PHP_ROUND_HALF_UP);
        if ($reps === 1) {
            return $hundredths / 100;
        }
        $denominator = 37 - min($reps, 30);
        $rounded = intdiv($hundredths * 36 * 2 + $denominator, $denominator * 2);

        return $rounded / 100;
    }
}
