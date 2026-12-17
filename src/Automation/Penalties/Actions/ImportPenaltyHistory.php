<?php

namespace Automation\Penalties\Actions;

use Automation\Penalties\Models\Penalty;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;

/**
 * Importa las multas que ya cobró el worker antiguo (espejo `penalty_status/{uid}/days`).
 * El worker multaba por día; el backend multa por semana y unidad de déficit. Cada día multado
 * ocupa una unidad de su semana (lunes a domingo, fecha local), así EvaluatePenalties no la
 * vuelve a cobrar. El dinero ya está en Flowt por la importación de movimientos: aquí no se
 * crea ningún movimiento, y una multa importada nunca se reembolsa desde el backend.
 */
class ImportPenaltyHistory
{
    /**
     * @param  list<mixed>  $days  Documentos {date, status, amount}.
     * @return array{weeks: int, imported: int, existing: int, ignored: int}
     */
    public function execute(string $userId, array $days, bool $dryRun = false): array
    {
        $report = ['weeks' => 0, 'imported' => 0, 'existing' => 0, 'ignored' => 0];
        $weeks = [];
        foreach ($days as $day) {
            $date = is_array($day) ? ($day['date'] ?? $day['id'] ?? null) : null;
            $amount = is_array($day) ? self::minor($day['amount'] ?? null) : null;
            if (! is_array($day) || ($day['status'] ?? null) !== 'MULTADO') {
                // COMPLETADO y PROTEGIDO no dejaron multa vigente.
                if (! is_array($day) || ! in_array($day['status'] ?? null, ['COMPLETADO', 'PROTEGIDO'], true)) {
                    $report['ignored']++;
                }

                continue;
            }
            if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || $amount === null) {
                $report['ignored']++;

                continue;
            }
            $weeks[CarbonImmutable::parse($date)->startOfWeek(CarbonInterface::MONDAY)->toDateString()][$date] = $amount;
        }
        ksort($weeks);
        foreach ($weeks as $weekStart => $fined) {
            ksort($fined);
            $entries = array_slice($fined, 0, 7, true);
            $report['ignored'] += count($fined) - count($entries);
            $report['weeks']++;
            DB::transaction(function () use ($userId, $weekStart, $entries, $dryRun, &$report): void {
                // Mismo bloqueo que EvaluatePenalties: no se cruza con una evaluación simultánea.
                User::withTrashed()->whereKey($userId)->lockForUpdate()->firstOrFail();
                $existing = Penalty::query()->where('user_id', $userId)->where('week_start', $weekStart)->get()->keyBy('unit');
                $usedDates = [];
                foreach ($existing as $penalty) {
                    if ($penalty->missed_date !== null) {
                        $usedDates[$penalty->missed_date->toDateString()] = true;
                    }
                }
                $unit = 0;
                foreach ($entries as $finedDate => $amount) {
                    $unit++;
                    if ($existing->has($unit)) {
                        $report['existing']++;

                        continue;
                    }
                    $dateKey = (string) $finedDate;
                    $missedDate = isset($usedDates[$dateKey]) ? null : $dateKey;
                    if ($missedDate !== null) {
                        $usedDates[$missedDate] = true;
                    }
                    if (! $dryRun) {
                        Penalty::query()->create(['user_id' => $userId, 'week_start' => $weekStart, 'unit' => $unit,
                            'missed_date' => $missedDate,
                            'amount_minor' => $amount, 'currency' => 'EUR', 'status' => Penalty::IMPORTED]);
                    }
                    $report['imported']++;
                }
            });
        }

        return $report;
    }

    /** Euros del worker (número o texto, hasta dos decimales) a céntimos, sin coma flotante. */
    private static function minor(mixed $amount): ?int
    {
        if (is_int($amount)) {
            $amount = (string) $amount;
        } elseif (is_float($amount)) {
            $amount = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
        }
        if (! is_string($amount) || preg_match('/^(\d{1,4})(?:[.,](\d{1,2}))?$/D', trim($amount), $parts) !== 1) {
            return null;
        }
        $minor = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '0', 2, '0');

        return $minor >= 1 && $minor <= 100000 ? $minor : null;
    }
}
