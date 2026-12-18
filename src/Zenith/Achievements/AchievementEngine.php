<?php

namespace Zenith\Achievements;

use Normalizer;

/**
 * Motor de logros de la app de Zenith (computeAchievements y tree de src/stat-logic.ts).
 *
 * Función pura: recibe el historial con la forma de la app (ver AchievementHistory) y la fecha
 * de hoy en la zona de la cuenta, y devuelve los 33 logros con su nivel, el árbol y el resumen.
 * Con los mismos datos devuelve lo mismo que la pantalla de logros de la app.
 */
class AchievementEngine
{
    /** Umbrales de la fuerza relativa: sentadilla, banca y peso muerto entre el peso corporal. */
    private const RELATIVE = [[0.5, 0.3, 0.6], [0.75, 0.5, 0.9], [1, 0.75, 1.2], [1.4, 1, 1.65]];

    private const PULL_REPS = [1, 4, 8, 12];

    private const PULL_KG = [5, 10, 15, 25];

    private const DIP_REPS = [2, 6, 10, 15];

    private const DIP_KG = [5, 10, 20, 30];

    /**
     * @param  array{workouts?: list<array<string, mixed>>, weights?: list<array{date: string, kg: float}>, protections?: list<array{date: string}>,
     *     plan?: array{weeks: list<array{days: list<?string>, deload: bool}>, start: string, manual: ?int}|null, goal?: int, today: string}  $data
     * @return array{achievements: array<string, array<string, mixed>>, list: list<array<string, mixed>>, tree: array<string, mixed>, summary: array<string, int>}
     */
    public function evaluate(array $data): array
    {
        $today = $data['today'];
        $workouts = $data['workouts'] ?? [];
        $weights = $data['weights'] ?? [];
        usort($weights, fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        $protections = $data['protections'] ?? [];
        $plan = $data['plan'] ?? null;
        $goal = max(1, (int) ($data['goal'] ?? 4));

        $strength = array_values(array_filter($workouts, fn (array $w): bool => ! self::isCardio($w)));
        $cardio = array_values(array_filter($workouts, fn (array $w): bool => self::isCardio($w)));
        [$lifts, $prs] = self::analyze($strength);
        $weeks = self::weeks($workouts, $protections, $today);

        $done = [];
        foreach ($strength as $w) {
            foreach ($w['moves'] as $move) {
                foreach ($move['sets'] as $set) {
                    if (self::effective($set) && self::filled($set)) {
                        $done[] = ['set' => $set, 'exercise' => $move['exercise'], 'date' => $w['date']];
                    }
                }
            }
        }
        $maxKg = function (callable $test, int $minReps = 1) use ($done): float {
            $best = 0.0;
            foreach ($done as $x) {
                if ($test($x['exercise']) && ($x['set']['reps'] ?? 0) >= $minReps) {
                    $best = max($best, (float) ($x['set']['kg'] ?? 0));
                }
            }

            return $best;
        };
        $maxReps = function (callable $test) use ($done): int {
            $best = 0;
            foreach ($done as $x) {
                if ($test($x['exercise'])) {
                    $best = max($best, (int) ($x['set']['reps'] ?? 0));
                }
            }

            return $best;
        };
        $setsIn = function (array $w): int {
            $n = 0;
            foreach ($w['moves'] as $move) {
                foreach ($move['sets'] as $set) {
                    $n += self::effective($set) && self::filled($set) ? 1 : 0;
                }
            }

            return $n;
        };

        // Constancia
        $architect = 0;
        $deload = 0;
        foreach ($weeks as $week) {
            $planned = self::plannedFor($plan, $week['monday']);
            $n = $planned === null ? $goal : count(array_filter($planned['days']));
            if ($n > 0 && $week['strength'] >= $n) {
                $architect++;
            }
            if ($planned !== null && $planned['deload']) {
                $n = count(array_filter($planned['days']));
                if ($n > 0 && $week['strength'] >= (int) ceil($n / 2)) {
                    $deload++;
                }
            }
        }
        $strengthDays = array_flip(array_column($strength, 'date'));
        $anyPlan = false;
        foreach ($plan['weeks'] ?? [] as $week) {
            $anyPlan = $anyPlan || count(array_filter($week['days'])) > 0;
        }
        $shield = 0;
        foreach ($protections as $p) {
            if ($p['date'] > $today || isset($strengthDays[$p['date']])) {
                continue;
            }
            if (! $anyPlan) {
                $shield++;

                continue;
            }
            $planned = self::plannedFor($plan, $p['date']);
            if ($planned !== null && ($planned['days'][self::weekday($p['date'])] ?? null)) {
                $shield++;
            }
        }
        $weightDates = array_values(array_unique(array_column($weights, 'date')));
        sort($weightDates);
        $run = 0;
        $weightBest = 0;
        foreach ($weightDates as $i => $date) {
            $run = $i > 0 && self::diffDays($weightDates[$i - 1], $date) === 1 ? $run + 1 : 1;
            $weightBest = max($weightBest, $run);
        }

        // Volumen y récords
        $volumes = array_map(fn (array $w): float => self::volume($w), $strength);
        $prBySession = [];
        foreach ($prs as $pr) {
            $prBySession[$pr['workout']] = ($prBySession[$pr['workout']] ?? 0) + 1;
        }
        $basicTests = ['bench', 'squat', 'deadlift', 'ohp', 'row'];
        $growth = 0.0;
        foreach ($lifts as $lift) {
            if (! array_filter($basicTests, fn (string $basic): bool => self::basic($basic, $lift['exercise']))) {
                continue;
            }
            $first = 0.0;
            foreach ($lift['sessions'] as $session) {
                if ($session['e1rm'] > 0) {
                    $first = $session['e1rm'];
                    break;
                }
            }
            $best = max([0, ...array_column($lift['sessions'], 'e1rm')]);
            $growth = max($growth, $first > 0 ? round(($best / $first - 1) * 1000) / 10 : 0);
        }
        $relBest = [];
        foreach (['squat', 'bench', 'deadlift'] as $basic) {
            $best = 0.0;
            foreach ($done as $x) {
                if (self::basic($basic, $x['exercise'])) {
                    $bw = self::nearestWeight($weights, $x['date']);
                    $best = max($best, $bw ? (float) ($x['set']['kg'] ?? 0) / $bw : 0);
                }
            }
            $relBest[] = $best;
        }
        $relLevel = count(array_filter(self::RELATIVE, function (array $row) use ($relBest): bool {
            foreach ($row as $i => $value) {
                if ($relBest[$i] >= $value) {
                    return true;
                }
            }

            return false;
        }));
        $useCounts = [];
        foreach ($strength as $w) {
            if (! empty($w['routineId'])) {
                $useCounts[$w['routineId']] = ($useCounts[$w['routineId']] ?? 0) + 1;
            }
        }
        $pullR = $maxReps(fn (array $e): bool => self::basic('pull', $e));
        $pullK = $maxKg(fn (array $e): bool => self::basic('pull', $e));
        $dipR = $maxReps(fn (array $e): bool => self::basic('dip', $e));
        $dipK = $maxKg(fn (array $e): bool => self::basic('dip', $e));
        $dual = fn (float $r, float $k, array $rt, array $kt): int => count(array_filter([0, 1, 2, 3], fn (int $i): bool => $r >= $rt[$i] || $k >= $kt[$i]));

        $cardioMax = fn (string $field, ?callable $filter = null): float => max([0, ...array_map(fn (array $w): float => (float) ($w['cardio'][$field] ?? 0), $filter ? array_filter($cardio, $filter) : $cardio)]);
        $cardioSum = fn (string $field): float => array_sum(array_map(fn (array $w): float => (float) ($w['cardio'][$field] ?? 0), $cardio));

        $values = [
            'discipline' => count($workouts),
            'fire' => self::longestWeekStreak($weeks, $goal, self::monday($today)),
            'architect' => $architect,
            'dawn' => count(array_filter($workouts, fn (array $w): bool => ($w['start'] ?? '') !== '' && $w['start'] < '08:30')),
            'scale' => $weightBest,
            'deload' => $deload,
            'shield' => $shield,
            'bench' => $maxKg(fn (array $e): bool => self::basic('bench', $e)),
            'squat' => $maxKg(fn (array $e): bool => self::basic('squat', $e)),
            'deadlift' => $maxKg(fn (array $e): bool => self::basic('deadlift', $e)),
            'ohp' => $maxKg(fn (array $e): bool => self::basic('ohp', $e)),
            'row' => $maxKg(fn (array $e): bool => self::basic('row', $e), 3),
            'leviathan' => max([0, ...$volumes]),
            'forge' => count($done),
            'tonnage' => array_sum($volumes) / 1000,
            'steelweek' => max([0, ...array_column($weeks, 'volume')]),
            'density' => max([0, ...array_map($setsIn, $strength)]),
            'asphalt' => $cardioMax('km'),
            'endurance' => $cardioSum('minutes'),
            'combustion' => $cardioMax('kcal'),
            'cadence' => $cardioSum('steps'),
            'aerobic' => $cardioMax('minutes', fn (array $w): bool => (float) ($w['cardio']['bpm'] ?? 0) >= 110),
            'hunter' => count($prs),
            'storm' => max([0, ...array_values($prBySession)]),
            'growth' => $growth,
            'night' => count(array_filter($workouts, fn (array $w): bool => ($w['start'] ?? '') !== '' && $w['start'] >= '21:00')),
            'weekend' => count(array_filter($workouts, fn (array $w): bool => self::weekday($w['date']) >= 5)),
            'effort' => count(array_filter($strength, function (array $w): bool {
                foreach ($w['moves'] as $move) {
                    foreach ($move['sets'] as $set) {
                        if (self::effective($set) && self::filled($set) && ($set['rpe'] ?? null) !== null) {
                            return true;
                        }
                    }
                }

                return false;
            })),
            'repeat' => max([0, ...array_values($useCounts)]),
            'lightning' => count(array_filter($strength, function (array $w) use ($setsIn): bool {
                $minutes = self::duration($w);

                return $minutes > 0 && $minutes <= 45 && $setsIn($w) > 0;
            })),
        ];
        $composite = [
            'pullups' => [$dual($pullR, $pullK, self::PULL_REPS, self::PULL_KG), $pullR.' reps · +'.self::num($pullK, 1).' kg',
                fn (int $l): float => min(1, max($pullR / self::PULL_REPS[$l], $pullK / self::PULL_KG[$l]))],
            'dips' => [$dual($dipR, $dipK, self::DIP_REPS, self::DIP_KG), $dipR.' reps · +'.self::num($dipK, 1).' kg',
                fn (int $l): float => min(1, max($dipR / self::DIP_REPS[$l], $dipK / self::DIP_KG[$l]))],
            'relative' => [$relLevel, 'Sentadilla '.self::num($relBest[0], 2).'× · Banca '.self::num($relBest[1], 2).'× · Peso muerto '.self::num($relBest[2], 2).'×',
                fn (int $l): float => min(1, max(array_map(fn (int $i): float => $relBest[$i] / self::RELATIVE[$l][$i], [0, 1, 2])))],
        ];

        $list = [];
        foreach (Catalog::achievements() as $definition) {
            $id = $definition['id'];
            $list[] = isset($composite[$id])
                ? self::compositeInfo($definition, ...$composite[$id])
                : self::levelInfo($definition, (float) $values[$id]);
        }
        $achievements = array_column($list, null, 'id');

        return [
            'achievements' => $achievements,
            'list' => $list,
            'tree' => self::tree($achievements),
            'summary' => [
                'unlocked' => count(array_filter($list, fn (array $r): bool => $r['level'] > 0)),
                'total' => count($list),
                'levels' => array_sum(array_column($list, 'level')),
                'maxLevels' => array_sum(array_column($list, 'maxLevel')),
            ],
        ];
    }

    // --- Utilidades de la app (model.ts y stat-logic.ts) ---------------------------------------------

    private static function isCardio(array $w): bool
    {
        return is_array($w['cardio'] ?? null);
    }

    private static function effective(array $set): bool
    {
        return ($set['type'] ?? 'R') !== 'W';
    }

    private static function filled(array $entry): bool
    {
        return ($entry['reps'] ?? 0) > 0;
    }

    /** norm(): minúsculas, sin tildes y con espacios en lugar de signos. */
    public static function norm(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');
        $value = (string) Normalizer::normalize($value, Normalizer::FORM_D);
        $value = (string) preg_replace('/\p{Mn}+/u', '', $value);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
    }

    private static function has(array $exercise, string ...$words): bool
    {
        $name = self::norm((string) ($exercise['name'] ?? ''));
        foreach ($words as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }

    /** basics de stat-logic.ts. */
    private static function basic(string $kind, array $e): bool
    {
        $id = $e['id'] ?? null;

        return match ($kind) {
            'bench' => $id === 'bench-press' || (self::has($e, 'press de banca', 'press banca', 'bench press') && ! self::has($e, 'inclin', 'mancuern', 'maquina')),
            'squat' => $id === 'squat' || (self::has($e, 'sentadilla', 'squat') && ! self::has($e, 'bulgara', 'goblet', 'hack', 'maquina', 'smith')),
            'deadlift' => self::has($e, 'peso muerto', 'deadlift'),
            'ohp' => $id === 'overhead-press' || (self::has($e, 'press militar', 'overhead press') && ! self::has($e, 'mancuern', 'maquina', 'sentado')),
            'pull' => $id === 'pull-ups' || self::has($e, 'dominada', 'pull up', 'chin up'),
            'row' => $id === 'barbell-row' || self::has($e, 'remo con barra', 'pendlay'),
            'dip' => self::has($e, 'fondos', 'dips'),
            default => false,
        };
    }

    /** @return list<array{kg?: mixed, reps?: mixed}> */
    private static function entries(array $set): array
    {
        return [$set, ...($set['drops'] ?? [])];
    }

    private static function tonnage(array $set): float
    {
        $total = 0.0;
        foreach (self::entries($set) as $entry) {
            $total += (float) ($entry['kg'] ?? 0) * (float) ($entry['reps'] ?? 0);
        }

        return $total;
    }

    private static function volume(array $w): float
    {
        $total = 0.0;
        foreach ($w['moves'] as $move) {
            foreach ($move['sets'] as $set) {
                $total += self::tonnage($set);
            }
        }

        return $total;
    }

    /** Máximo estimado de Brzycki con un decimal (rm de model.ts). */
    private static function rm(array $entry): float
    {
        $kg = (float) ($entry['kg'] ?? 0);
        $reps = (int) ($entry['reps'] ?? 0);
        if ($kg <= 0 || $reps <= 0) {
            return 0;
        }

        return round((10 * $kg * 36) / (37 - min($reps, 30))) / 10;
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    private static function duration(array $w): float
    {
        if (self::isCardio($w)) {
            return (float) ($w['cardio']['minutes'] ?? 0);
        }
        if (($w['start'] ?? '') === '' || ($w['end'] ?? '') === '') {
            return 0;
        }

        return (self::minutes($w['end']) - self::minutes($w['start']) + 1440) % 1440;
    }

    private static function dayNumber(string $date): int
    {
        return intdiv((int) strtotime(substr($date, 0, 10).' 12:00:00 UTC'), 86400);
    }

    private static function diffDays(string $from, string $to): int
    {
        return self::dayNumber($to) - self::dayNumber($from);
    }

    /** 0 lunes … 6 domingo. */
    private static function weekday(string $date): int
    {
        return ((int) gmdate('w', (int) strtotime(substr($date, 0, 10).' 12:00:00 UTC')) + 6) % 7;
    }

    private static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', (int) strtotime(substr($date, 0, 10).' 12:00:00 UTC') + 86400 * $days);
    }

    private static function monday(string $date): string
    {
        return self::addDays($date, -self::weekday($date));
    }

    private static function num(float $value, int $decimals): string
    {
        $text = number_format($value, $decimals, ',', '.');

        return str_contains($text, ',') ? rtrim(rtrim($text, '0'), ',') : $text;
    }

    /** weekIndex de model.ts. */
    private static function weekIndex(array $plan, string $date): int
    {
        $count = count($plan['weeks']);
        if (is_int($plan['manual'] ?? null)) {
            return $plan['manual'];
        }
        $weeks = intdiv(self::diffDays(self::monday($plan['start']), self::monday($date)), 7);

        return (($weeks % $count) + $count) % $count;
    }

    /** @return array{days: list<?string>, deload: bool}|null */
    private static function plannedFor(?array $plan, string $date): ?array
    {
        if ($plan === null || ($plan['weeks'] ?? []) === []) {
            return null;
        }

        return $plan['weeks'][self::weekIndex($plan, $date)] ?? null;
    }

    /** @param list<array{date: string, kg: float}> $weights */
    private static function nearestWeight(array $weights, string $date): ?float
    {
        $best = null;
        $distance = PHP_INT_MAX;
        foreach ($weights as $weight) {
            $d = abs(self::diffDays($weight['date'], $date));
            if ($d < $distance || ($d === $distance && $best !== null && $weight['date'] <= $date)) {
                $distance = $d;
                $best = (float) $weight['kg'];
            }
        }

        return $best ?: null;
    }

    /**
     * Ejercicios agrupados por id o nombre, sesiones con su máximo estimado y récords (analyze de stat-logic.ts).
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function analyze(array $strength): array
    {
        usort($strength, fn (array $a, array $b): int => strcmp($a['date'].($a['start'] ?? ''), $b['date'].($b['start'] ?? '')));
        $ids = [];
        $names = [];
        $key = function (array $e) use (&$ids, &$names): string {
            $n = self::norm((string) ($e['name'] ?? ''));
            $id = (string) ($e['id'] ?? '');
            $k = ($id !== '' ? ($ids[$id] ?? null) : null) ?? $names[$n] ?? ($id !== '' ? $id : $n);
            if ($id !== '') {
                $ids[$id] = $k;
            }
            $names[$n] = $k;

            return $k;
        };
        $lifts = [];
        $prs = [];
        foreach ($strength as $w) {
            $per = [];
            foreach ($w['moves'] as $move) {
                $k = $key($move['exercise']);
                $lifts[$k] ??= ['sessions' => []];
                $lifts[$k]['exercise'] = $move['exercise'];
                $per[$k] ??= ['workout' => $w['id'], 'date' => $w['date'], 'e1rm' => 0.0, 'volume' => 0.0, 'sets' => 0];
                foreach ($move['sets'] as $set) {
                    $per[$k]['volume'] += self::tonnage($set);
                    if (! self::effective($set) || ! self::filled($set)) {
                        continue;
                    }
                    $per[$k]['sets']++;
                    $per[$k]['e1rm'] = max($per[$k]['e1rm'], self::rm($set));
                }
            }
            foreach ($per as $k => $session) {
                $previous = max([0, ...array_column($lifts[$k]['sessions'], 'e1rm')]);
                if ($previous > 0 && $session['e1rm'] > $previous) {
                    $prs[] = ['workout' => $w['id'], 'key' => $k];
                }
                if ($session['sets'] > 0 || $session['volume'] > 0) {
                    $lifts[$k]['sessions'][] = $session;
                }
            }
        }

        return [array_values(array_filter($lifts, fn (array $l): bool => $l['sessions'] !== [])), $prs];
    }

    /** @return list<array{monday: string, days: int, strength: int, volume: float, protected: int}> */
    private static function weeks(array $workouts, array $protections, string $today): array
    {
        $map = [];
        $get = function (string $date) use (&$map): string {
            $monday = self::monday($date);
            $map[$monday] ??= ['monday' => $monday, 'dates' => [], 'strength' => 0, 'volume' => 0.0, 'protected' => 0];

            return $monday;
        };
        $strengthDays = [];
        foreach ($workouts as $w) {
            $m = $get($w['date']);
            if (! self::isCardio($w)) {
                $map[$m]['dates'][$w['date']] = true;
                $map[$m]['strength']++;
                $map[$m]['volume'] += self::volume($w);
                $strengthDays[$w['date']] = true;
            }
        }
        foreach ($protections as $p) {
            if ($p['date'] <= $today && ! isset($strengthDays[$p['date']])) {
                $map[$get($p['date'])]['protected']++;
            }
        }
        if ($map === []) {
            return [];
        }
        ksort($map);
        $out = [];
        for ($m = array_key_first($map); $m <= self::monday($today); $m = self::addDays($m, 7)) {
            $week = $map[$m] ?? ['monday' => $m, 'dates' => [], 'strength' => 0, 'volume' => 0.0, 'protected' => 0];
            $out[] = ['monday' => $m, 'days' => count($week['dates']), 'strength' => $week['strength'], 'volume' => $week['volume'], 'protected' => $week['protected']];
        }

        return $out;
    }

    private static function longestWeekStreak(array $weeks, int $goal, string $currentMonday): int
    {
        $run = 0;
        $best = 0;
        foreach ($weeks as $week) {
            $need = max(0, $goal - $week['protected']);
            if ($need === 0) {
                continue;
            }
            if ($week['days'] >= $need) {
                $run++;
                $best = max($best, $run);
            } elseif ($week['monday'] !== $currentMonday) {
                $run = 0;
            }
        }

        return $best;
    }

    // --- Ensamblado --------------------------------------------------------------------------------------

    private static function amount(float $value, array $definition): string
    {
        $unit = $definition['unit'];
        $singular = ['sesiones' => 'sesión', 'semanas' => 'semana', 'series' => 'serie', 'días' => 'día', 'pasos' => 'paso'];

        return self::num($value, $definition['decimals'] ?? 0).' '.($value == 1 ? ($singular[$unit] ?? $unit) : $unit);
    }

    /** @return array<string, mixed> */
    private static function levelInfo(array $definition, float $value): array
    {
        $thresholds = $definition['thresholds'];
        $level = count(array_filter($thresholds, fn ($t): bool => $value >= $t));
        $next = $level < count($thresholds) ? $thresholds[$level] : null;
        if ($next === null) {
            $ratio = 1.0;
        } else {
            $low = $level > 0 ? $thresholds[$level - 1] : 0;
            $ratio = max(0, min(1, ($value - $low) / ($next - $low)));
        }

        return [
            'id' => $definition['id'], 'family' => $definition['family'], 'level' => $level, 'maxLevel' => count($thresholds),
            'value' => self::clean(round($value, 2)), 'levelDates' => array_fill(0, $level, null), 'nextThreshold' => self::clean($next),
            'current' => self::clean(round($value, 2)), 'target' => self::clean($next), 'unit' => $definition['unit'],
            'progressLabel' => self::amount($value, $definition), 'ratio' => self::clean(round($ratio, 4)),
            'tiers' => array_map(fn ($t): string => self::amount((float) $t, $definition), $thresholds),
        ];
    }

    /** Logros de varios criterios: nivel ya calculado, texto del valor actual y avance hacia el siguiente nivel. @return array<string, mixed> */
    private static function compositeInfo(array $definition, int $level, string $current, callable $progress): array
    {
        $ratio = $level >= 4 ? 1.0 : (float) $progress($level);

        return [
            'id' => $definition['id'], 'family' => $definition['family'], 'level' => $level, 'maxLevel' => 4,
            'value' => $level, 'levelDates' => array_fill(0, $level, null), 'nextThreshold' => $level < 4 ? $level + 1 : null,
            'current' => $level, 'target' => $level < 4 ? $level + 1 : null, 'unit' => null,
            'progressLabel' => $current, 'ratio' => self::clean(round($ratio, 4)), 'tiers' => $definition['levelLabels'],
        ];
    }

    /** Número como en JavaScript: 25 y no 25.0. */
    private static function clean(int|float|null $value): int|float|null
    {
        return is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }

    /**
     * Árbol de diez nodos (tree de stat-logic.ts). Cada nodo exige el anterior de su rama.
     *
     * @return array{nodes: list<array<string, mixed>>, unlockedCount: int, total: int}
     */
    private static function tree(array $results): array
    {
        $byId = Catalog::byId();
        $level = fn (string $id): int => $results[$id]['level'] ?? 0;
        $name = fn (string $id): string => $byId[$id]['name'] ?? $id;
        $lv = fn (string $id, int $n): array => ['text' => $name($id).' nivel '.$n, 'met' => $level($id) >= $n];
        $some = fn (array $ids, int $n, int $k): array => ['text' => $k.' de: '.implode(', ', array_map($name, $ids)).' a nivel '.$n,
            'met' => count(array_filter($ids, fn (string $id): bool => $level($id) >= $n)) >= $k];
        $nodes = [];
        $node = function (string $id, string $nodeName, string $branch, array $requirements, ?string $previous = null) use (&$nodes): void {
            if ($previous !== null) {
                $before = $nodes[$previous];
                array_unshift($requirements, ['text' => $before['id'].' · '.$before['name'], 'met' => $before['unlocked']]);
            }
            $nodes[$id] = ['id' => $id, 'name' => $nodeName, 'branch' => $branch, 'reward' => null, 'requirements' => $requirements,
                'unlocked' => array_reduce($requirements, fn (bool $ok, array $r): bool => $ok && $r['met'], true)];
        };
        $node('T1', 'Primeros pesos', 'fuerza', [$lv('discipline', 1), $lv('leviathan', 1)]);
        $node('T2', 'Fuerza constante', 'fuerza', [$lv('forge', 2), $some(['bench', 'squat', 'deadlift', 'growth', 'row'], 2, 2)], 'T1');
        $node('T3', 'Fuerza consolidada', 'fuerza', [$lv('tonnage', 3), $some(['bench', 'squat', 'deadlift', 'ohp', 'pullups', 'growth'], 3, 1)], 'T2');
        $node('G1', 'Primera semana', 'constancia', [$lv('fire', 1)]);
        $node('G2', 'Hábito estable', 'constancia', [$lv('architect', 2), $lv('discipline', 2)], 'G1');
        $node('G3', 'Tres meses en racha', 'constancia', [$lv('fire', 3)], 'G2');
        $node('M1', 'Ritmo Constante', 'cardio', [$lv('asphalt', 1), $lv('endurance', 1)]);
        $node('M2', 'Motor Híbrido', 'cardio', [$lv('asphalt', 2), $lv('endurance', 2)], 'M1');
        $node('M3', 'Fondo acumulado', 'cardio', [$lv('asphalt', 3), $lv('endurance', 3)], 'M2');
        $tops = count(array_filter(['T3', 'G3', 'M3'], fn (string $id): bool => $nodes[$id]['unlocked']));
        $fours = count(array_filter($results, fn (array $r): bool => $r['level'] >= 4));
        $node('APEX', 'Zenith Prime', 'cima', [
            ['text' => '2 de los nodos T3, G3 y M3 ('.$tops.'/2)', 'met' => $tops >= 2],
            ['text' => '4 logros de nivel IV ('.$fours.'/4)', 'met' => $fours >= 4],
        ]);
        $nodes = array_values($nodes);

        return ['nodes' => $nodes, 'unlockedCount' => count(array_filter($nodes, fn (array $n): bool => $n['unlocked'])), 'total' => count($nodes)];
    }
}
