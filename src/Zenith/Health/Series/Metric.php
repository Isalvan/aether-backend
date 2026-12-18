<?php

namespace Zenith\Health\Series;

/** Métricas de las series por minuto, con su rango válido y cómo se agregan. */
final class Metric
{
    /** métrica => [mínimo, máximo, se suma (true) o se promedia (false)] */
    public const ALL = [
        'heart_rate' => [20, 250, false],
        'hrv' => [1, 500, false],
        'spo2' => [50, 100, false],
        'respiratory_rate' => [3, 80, false],
        'steps' => [0, 5000, true],
        'active_kcal' => [0, 500, true],
    ];

    public const STAGES = ['in_bed', 'asleep', 'awake', 'light', 'deep', 'rem'];

    public static function summed(string $metric): bool
    {
        return self::ALL[$metric][2];
    }
}
