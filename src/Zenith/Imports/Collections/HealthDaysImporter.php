<?php

namespace Zenith\Imports\Collections;

use Illuminate\Support\Carbon;
use Throwable;
use Zenith\Health\Actions\PutHealthDays;
use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportContext;

/**
 * Colección opcional `health_days` (health_daily/{uid}/days de Firestore, un documento por día).
 * Cada métrica fuera de rango se descarta sola; el resto del día se importa. Repetible: fusiona por día.
 */
class HealthDaysImporter
{
    /** Campo de Firestore → [campo del contrato, decimales, mínimo, máximo]. */
    private const FLAT = [
        'steps' => ['steps', 0, 0, 200000], 'distanceKm' => ['distance_km', 2, 0, 500], 'activeKcal' => ['active_kcal', 0, 0, 20000],
        'restingHr' => ['resting_heart_rate', 0, 20, 200], 'hrv' => ['hrv_ms', 0, 1, 500],
        'respRate' => ['respiratory_rate', 1, 3, 80], 'vo2max' => ['vo2max', 1, 5, 100],
    ];

    private const SLEEP = ['minutes' => 'minutes', 'inBedMinutes' => 'in_bed_minutes', 'deep' => 'deep_minutes', 'rem' => 'rem_minutes', 'light' => 'light_minutes', 'awake' => 'awake_minutes'];

    public function __construct(private PutHealthDays $put) {}

    /** @param list<mixed> $documents */
    public function import(ImportContext $context, array $documents): void
    {
        $days = [];
        foreach ($documents as $document) {
            $id = is_array($document) ? ($document['id'] ?? null) : null;
            if (! is_array($document) || ! ExportReader::day($id)) {
                $context->report->issue('health_days: día no válido', is_string($id) ? $id : '?', true);

                continue;
            }
            $day = ['date' => $id];
            foreach (self::FLAT as $source => [$target, $decimals, $min, $max]) {
                $value = self::number($document[$source] ?? null, $decimals, $min, $max);
                if ($value !== null) {
                    $day[$target] = $value;
                }
            }
            $heart = array_filter([
                'avg' => self::number($document['heartRate']['avg'] ?? null, 0, 20, 250),
                'min' => self::number($document['heartRate']['min'] ?? null, 0, 20, 250),
                'max' => self::number($document['heartRate']['max'] ?? null, 0, 20, 250),
            ], fn ($v) => $v !== null);
            if ($heart !== []) {
                $day['heart_rate'] = $heart;
            }
            $spo2 = array_filter([
                'avg' => self::number($document['spo2']['avg'] ?? null, 1, 50, 100),
                'min' => self::number($document['spo2']['min'] ?? null, 1, 50, 100),
            ], fn ($v) => $v !== null);
            if ($spo2 !== []) {
                $day['spo2'] = $spo2;
            }
            if (is_array($document['sleep'] ?? null)) {
                $sleep = [];
                foreach (self::SLEEP as $source => $target) {
                    $value = self::number($document['sleep'][$source] ?? null, 0, 0, $target === 'in_bed_minutes' ? 2880 : 1440);
                    if ($value !== null) {
                        $sleep[$target] = $value;
                    }
                }
                foreach (['start', 'end'] as $instant) {
                    if (is_string($document['sleep'][$instant] ?? null) && ExportReader::timestamp($document['sleep'][$instant])) {
                        $sleep[$instant] = $document['sleep'][$instant];
                    }
                }
                if ($sleep !== []) {
                    $day['sleep'] = $sleep;
                }
            }
            if (count($day) > 1) {
                $days[] = $day;
            }
        }
        foreach (array_chunk($days, 400) as $chunk) {
            try {
                $this->put->execute($context->user, $chunk, 'import');
            } catch (Throwable) {
                $context->report->issue('health_days: no se pudo guardar un bloque de días', $chunk[0]['date'], true);
            }
        }
    }

    private static function number(mixed $value, int $decimals, float $min, float $max): int|float|null
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < $min || $value > $max) {
            return null;
        }

        return $decimals === 0 ? (int) round($value) : round((float) $value, $decimals);
    }
}
