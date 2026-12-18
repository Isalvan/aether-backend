<?php

namespace Zenith\Health\Series;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Throwable;
use Zenith\Shared\Exceptions\ZenithException;

/**
 * Guarda puntos por minuto: [instante, valor, mínimo?, máximo?, muestras?]. El instante se redondea al minuto (UTC);
 * un minuto que ya existía se sustituye, así reenviar una ventana no duplica nada.
 */
class PutHealthMinutes
{
    public const MAX_POINTS = 20000;

    /**
     * @param  list<array{metric: string, points: list<mixed>}>  $series
     * @return array<string, int> puntos guardados por métrica
     */
    public function execute(User $user, array $series): array
    {
        $rows = [];
        $saved = [];
        $errors = [];
        $limit = now()->addDay();
        foreach ($series as $s => $entry) {
            $metric = $entry['metric'];
            [$low, $high] = Metric::ALL[$metric];
            foreach ($entry['points'] as $p => $point) {
                $path = "series.$s.points.$p";
                if (! is_array($point) || ! array_is_list($point) || count($point) < 2 || count($point) > 5 || ! is_string($point[0])) {
                    $errors[$path] = ['Cada punto es [instante, valor, mínimo?, máximo?, muestras?].'];

                    continue;
                }
                try {
                    $minute = Carbon::parse($point[0])->utc()->startOfMinute();
                } catch (Throwable) {
                    $errors[$path] = ['Instante no válido.'];

                    continue;
                }
                $numbers = array_slice($point, 1);
                foreach ($numbers as $i => $n) {
                    if ($n !== null && ! is_int($n) && ! is_float($n)) {
                        $errors[$path] = ['Los valores deben ser números.'];

                        continue 2;
                    }
                }
                [$value, $min, $max, $samples] = [...$numbers, null, null, null];
                if ($value === null || $value < $low || $value > $high || ($min !== null && $min < $low) || ($max !== null && $max > $high) || $minute->gt($limit) || $minute->year < 2000) {
                    $errors[$path] = ['Valor fuera de rango.'];

                    continue;
                }
                $key = $metric.'|'.$minute->toISOString();
                $rows[$key] = ['user_id' => $user->id, 'metric' => $metric, 'minute' => $minute, 'value' => $value,
                    'min' => $min, 'max' => $max, 'samples' => is_int($samples) ? max(1, min($samples, 30000)) : 1];
                $saved[$metric] = ($saved[$metric] ?? 0) + 1;
            }
        }
        if ($errors !== []) {
            throw new ZenithException('Hay puntos no válidos.', 422, array_slice($errors, 0, 20, true));
        }
        DB::transaction(function () use ($rows): void {
            foreach (array_chunk(array_values($rows), 1000) as $chunk) {
                DB::table('zenith_health_minutes')->upsert($chunk, ['user_id', 'metric', 'minute'], ['value', 'min', 'max', 'samples']);
            }
        });

        return $saved;
    }
}
