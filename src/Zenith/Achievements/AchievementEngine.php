<?php

namespace Zenith\Achievements;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Normalizer;

/**
 * Motor de logros: port de src/utils/achievements/engine.js de zenith-fit. Función pura y determinista
 * que recalcula todo desde el historial; con los mismos datos y el mismo `now` devuelve siempre lo mismo.
 *
 * Recibe los datos con la forma de la aplicación (ver AchievementHistory) y devuelve la misma
 * estructura que evaluateAchievements: logros, árbol de habilidades y resumen.
 */
class AchievementEngine
{
    private const TIME_ZONE = 'Europe/Madrid';

    /** Lunes de la versión inicial del plan (weeklyPlanVersions.js). */
    private const BASELINE_MONDAY = '1970-01-05';

    private const LIFTS = [
        'bench' => ['ids' => ['bench_press', 'bench-press'], 'names' => ['PRESS DE BANCA', 'BENCH PRESS'], 'exclude' => ['INCLINAD', 'DECLINAD', 'MANCUERNA', 'DUMBBELL', 'MAQUINA', 'SMITH']],
        'squat' => ['ids' => ['barbell_squat', 'squat'], 'names' => ['SENTADILLA', 'SQUAT'], 'exclude' => ['BULGARA', 'BULGARIAN', 'GOBLET', 'HACK', 'MANCUERNA', 'DUMBBELL', 'MAQUINA', 'SMITH', 'SPLIT', 'PISTOL', 'SISSY']],
        'deadlift' => ['ids' => ['deadlift'], 'names' => ['PESO MUERTO', 'DEADLIFT'], 'exclude' => ['MANCUERNA', 'DUMBBELL']],
        'ohp' => ['ids' => ['overhead_press', 'overhead-press'], 'names' => ['PRESS MILITAR', 'OVERHEAD PRESS', 'PRESS DE HOMBROS CON BARRA'], 'exclude' => ['MANCUERNA', 'DUMBBELL', 'MAQUINA', 'SMITH']],
        'pullup' => ['ids' => ['pull_up', 'pull-ups'], 'names' => ['DOMINADA', 'PULL-UP', 'PULL UP', 'PULLUP'], 'exclude' => ['ASISTID', 'MAQUINA']],
        'row' => ['ids' => ['barbell_row', 'barbell-row'], 'names' => ['REMO CON BARRA', 'BARBELL ROW'], 'exclude' => []],
        'dips' => ['ids' => ['dips'], 'names' => ['FONDOS', 'DIPS'], 'exclude' => ['ASISTID', 'MAQUINA', 'BANCO']],
    ];

    /**
     * @param  array{workouts?: list<array<string, mixed>>, weightLogs?: list<array<string, mixed>>, protections?: list<array<string, mixed>>,
     *     weeklyPlan?: array<string, mixed>|null, planVersions?: list<array<string, mixed>>, now?: string|null, timezone?: string|null}  $input
     * @return array{achievements: array<string, array<string, mixed>>, list: list<array<string, mixed>>, tree: array<string, mixed>, summary: array<string, int>}
     */
    public function evaluate(array $input): array
    {
        $timezone = self::timezone($input['timezone'] ?? null);
        $now = self::instant($input['now'] ?? null) ?? CarbonImmutable::createFromTimestampUTC(0);
        $todayId = self::dateId($now, $timezone);
        $weightLogs = $input['weightLogs'] ?? [];
        $prepared = array_values(array_filter(self::prepareWorkouts($input['workouts'] ?? [], $timezone), fn (array $w): bool => $w['dayId'] <= $todayId));
        $events = $this->workoutEvents($prepared);
        $cardio = array_values(array_filter($prepared, fn (array $w): bool => $w['type'] === 'cardio'));
        $cardioEvents = fn (callable $pick): array => array_map(fn (array $w): array => ['date' => $w['dayId'], 'amount' => self::num($pick($w['cardio']))], $cardio);
        $weeks = $this->preparePlanWeeks($input['weeklyPlan'] ?? null, $input['planVersions'] ?? [], $input['protections'] ?? [], $prepared, $todayId);
        $byId = Catalog::byId();
        $perWeek = fn (callable $amount): array => array_map(fn (array $w): array => ['date' => $w['sunday'], 'amount' => $amount($w)], $weeks);

        $metrics = [
            'disciplina_de_acero' => self::cumulative($events['sessions']),
            'fuego_semanal' => self::weekStreak($weeks, fn (array $w): bool => $w['completed']),
            'arquitecto_del_habito' => self::cumulative($perWeek(fn (array $w): int => $w['sessions'] >= $w['scheduled'] ? 1 : 0)),
            'maestro_de_la_descarga' => self::cumulative(array_map(fn (array $w): array => ['date' => $w['sunday'], 'amount' => 1],
                array_values(array_filter($weeks, fn (array $w): bool => $w['deload'] && $w['strength'] >= $w['target'])))),
            'escudo_tactico' => self::cumulative($perWeek(fn (array $w): int => $w['shielded'])),
            'madrugon_espartano' => self::cumulative($events['morning']),
            'bascula_implacable' => self::weightStreak($weightLogs),
            'trono_de_banca' => self::maximum($events['bench']),
            'pilar_de_la_tierra' => self::maximum($events['squat']),
            'levantamiento_ancestral' => self::maximum($events['deadlift']),
            'boveda_celeste' => self::maximum($events['ohp']),
            'gravedad_cero' => self::composite($byId['gravedad_cero'], $events['pullup']),
            'traccion_pesada' => self::maximum($events['row']),
            'bastion_de_fondos' => self::composite($byId['bastion_de_fondos'], $events['dips']),
            'leviatan_del_volumen' => self::maximum($events['sessionVolume']),
            'forja_milenaria' => self::cumulative($events['totalSets']),
            'tonelaje_titanico' => self::cumulative($events['totalVolume']),
            'semana_de_acero' => self::maximum($events['weekVolume']),
            'densidad_implacable' => self::maximum($events['sessionSets']),
            'devorador_de_asfalto' => self::maximum($cardioEvents(fn (array $c): mixed => $c['distance'] ?? null)),
            'resistencia_zenith' => self::cumulative($cardioEvents(fn (array $c): mixed => $c['duration'] ?? null)),
            'combustion_activa' => self::maximum($cardioEvents(fn (array $c): mixed => $c['calories'] ?? null)),
            'cadencia_infinita' => self::cumulative($cardioEvents(fn (array $c): mixed => $c['steps'] ?? null)),
            'zona_aerobica_prolongada' => self::maximum($cardioEvents(fn (array $c): mixed => self::num($c['heartRate'] ?? null) >= 110 ? ($c['duration'] ?? null) : 0)),
            'cazador_de_records' => self::cumulative($events['prTotal']),
            'tormenta_de_prs' => self::maximum($events['prSession']),
            'progresion_exponencial' => self::maximum($events['progression']),
            'fuerza_relativa_titan' => self::composite($byId['fuerza_relativa_titan'], self::relativeEvents($events['relative'], $weightLogs)),
            'guardia_nocturna' => self::cumulative($events['night']),
            'guerrero_del_fin_de_semana' => self::cumulative($events['weekend']),
            'vacio_muscular' => self::dropsets($events['dropDepth'], $events['deepDrops']),
            'al_limite_del_fallo' => self::cumulative($events['failure']),
            'sesion_relampago' => self::cumulative($events['lightning']),
        ];

        $list = array_map(fn (array $definition): array => self::levelInfo($definition, $metrics[$definition['id']] ?? ['value' => 0, 'timeline' => []]), Catalog::achievements());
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

    // --- Calendario (zona de la cuenta o Europe/Madrid por defecto, semanas de lunes a domingo) -----------

    private static function instant(mixed $value): ?CarbonImmutable
    {
        if (is_int($value) || is_float($value)) {
            return CarbonImmutable::createFromTimestampMsUTC((int) $value);
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function timezone(mixed $value): DateTimeZone
    {
        if (is_string($value) && trim($value) !== '') {
            try {
                return new DateTimeZone(trim($value));
            } catch (\Throwable) {
            }
        }

        return new DateTimeZone(self::TIME_ZONE);
    }

    private static function dateId(CarbonImmutable $instant, DateTimeZone $timezone): string
    {
        return $instant->setTimezone($timezone)->format('Y-m-d');
    }

    private static function shiftDay(string $id, int $days): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $id, 'UTC')->addDays($days)->format('Y-m-d');
    }

    /** 0 = domingo, como getUTCDay. */
    private static function weekday(string $id): int
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $id, 'UTC')->dayOfWeek;
    }

    private static function mondayOf(string $id): string
    {
        return self::shiftDay($id, -((self::weekday($id) + 6) % 7));
    }

    private static function daysBetween(string $a, string $b): int
    {
        return intdiv(CarbonImmutable::createFromFormat('!Y-m-d', $b, 'UTC')->getTimestamp() - CarbonImmutable::createFromFormat('!Y-m-d', $a, 'UTC')->getTimestamp(), 86400);
    }

    private static function isDayId(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1) {
            return false;
        }

        // Date.parse acepta 2026-02-30 (se desborda); solo rechaza meses o días fuera de rango.
        return (int) $m[2] >= 1 && (int) $m[2] <= 12 && (int) $m[3] >= 1 && (int) $m[3] <= 31;
    }

    private static function dayIdOf(array $entry): ?string
    {
        $date = $entry['date'] ?? null;
        if (self::isDayId($date)) {
            return $date;
        }

        return self::isDayId($entry['id'] ?? null) ? $entry['id'] : null;
    }

    private static function num(mixed $value): float
    {
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : 0.0;
        }
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? 0.0 : (is_numeric($trimmed) ? (float) $trimmed : 0.0);
        }

        return 0.0;
    }

    /** Math.round de JavaScript con decimales. */
    private static function round(float $value, int $decimals = 0): float
    {
        $factor = 10 ** $decimals;

        return floor($value * $factor + 0.5) / $factor;
    }

    /** Hora «HH:mm» normalizada (admite «8:05»); null si no es válida. */
    private static function clock(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $m) !== 1) {
            return null;
        }
        if ((int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return str_pad((string) (int) $m[1], 2, '0', STR_PAD_LEFT).':'.$m[2];
    }

    private static function clockMinutes(string $clock): int
    {
        return (int) substr($clock, 0, 2) * 60 + (int) substr($clock, 3, 2);
    }

    // --- Entrenos ----------------------------------------------------------------------------------------

    /**
     * Fecha efectiva = date ?? createdAt; día de calendario = local_date guardado o calculado en la zona dada.
     *
     * @param  array<mixed>  $workouts
     * @return list<array<string, mixed>>
     */
    private static function prepareWorkouts(array $workouts, DateTimeZone $timezone): array
    {
        $prepared = [];
        foreach (array_values($workouts) as $index => $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $at = self::instant($raw['date'] ?? null) ?? self::instant($raw['createdAt'] ?? null);
            if ($at === null) {
                continue;
            }
            $localDate = $raw['localDate'] ?? $raw['local_date'] ?? null;
            $dayId = is_string($localDate) && self::isDayId($localDate) ? $localDate : self::dateId($at, $timezone);
            $type = $raw['sessionType'] ?? null;
            $prepared[] = [
                'raw' => $raw, 'index' => $index, 'time' => $at->getTimestampMs(), 'dayId' => $dayId, 'weekId' => self::mondayOf($dayId),
                'type' => $type === 'cardio' ? 'cardio' : ($type === null || $type === 'strength' ? 'strength' : 'other'),
                'exercises' => is_array($raw['exercises'] ?? null) ? array_values(array_filter($raw['exercises'], fn (mixed $e): bool => is_array($e) && $e !== [])) : [],
                'cardio' => is_array($raw['cardioStats'] ?? null) ? $raw['cardioStats'] : [],
            ];
        }
        usort($prepared, fn (array $a, array $b): int => $a['time'] <=> $b['time'] ?: strcmp((string) ($a['raw']['id'] ?? ''), (string) ($b['raw']['id'] ?? '')) ?: $a['index'] <=> $b['index']);

        return $prepared;
    }

    /** Tipo de serie: por defecto R; un dropset nunca es calentamiento. */
    private static function setType(array $set): string
    {
        $type = ($set['setType'] ?? null) ?: 'R';
        $isDropset = ($set['setKind'] ?? null) === 'dropset' || (is_array($set['drops'] ?? null) && $set['drops'] !== []);

        return $isDropset && $type === 'W' ? 'R' : (string) $type;
    }

    /** @return list<array<string, mixed>> */
    private static function sets(array $exercise): array
    {
        return is_array($exercise['sets'] ?? null) ? array_values(array_filter($exercise['sets'], fn (mixed $s): bool => is_array($s) && $s !== [])) : [];
    }

    private static function isCompleted(array $set): bool
    {
        return self::num($set['reps'] ?? null) >= 1;
    }

    /** Serie efectiva: normal o al fallo (sin calentamiento) y con al menos una repetición. */
    private static function isEffective(array $set): bool
    {
        return self::setType($set) !== 'W' && self::isCompleted($set);
    }

    /** @return list<array<string, mixed>> */
    private static function effectiveSets(array $exercise): array
    {
        return array_values(array_filter(self::sets($exercise), self::isEffective(...)));
    }

    /** @return list<array<string, mixed>> */
    private static function validDrops(array $set): array
    {
        return is_array($set['drops'] ?? null) ? array_values(array_filter($set['drops'], fn (mixed $d): bool => is_array($d) && $d !== []
            && self::num($d['weight'] ?? null) > 0 && self::num($d['reps'] ?? null) > 0)) : [];
    }

    /** getSetVolume: serie principal y drops válidos. */
    private static function setVolume(array $set): float
    {
        $weight = self::num($set['weight'] ?? null);
        $reps = self::num($set['reps'] ?? null);
        $volume = $weight > 0 && $reps > 0 ? $weight * $reps : 0.0;
        foreach (self::validDrops($set) as $drop) {
            $volume += self::num($drop['weight']) * self::num($drop['reps']);
        }

        return $volume;
    }

    /** calculate1RM (Brzycki, con un decimal). */
    private static function oneRm(mixed $weight, mixed $reps): float
    {
        $w = self::num($weight);
        $r = self::num($reps);
        if ($w <= 0 || $r <= 0) {
            return 0.0;
        }
        if ($r == 1) {
            return $w;
        }

        return self::round($w * (36 / (37 - min($r, 30))) * 10) / 10;
    }

    /** normalizeExerciseString: sin tildes, espacios simples y en mayúsculas. */
    private static function normalize(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        $decomposed = Normalizer::normalize($value, Normalizer::FORM_D);
        $plain = (string) preg_replace('/[\x{0300}-\x{036f}]/u', '', $decomposed === false ? $value : $decomposed);

        return mb_strtoupper((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/^\s+|\s+$/u', '', $plain)));
    }

    private static function matchesLift(array $exercise, string $liftKey): bool
    {
        $lift = self::LIFTS[$liftKey];
        $id = $exercise['exerciseId'] ?? null;
        if ($id && in_array($id, $lift['ids'], true)) {
            return true;
        }
        $name = self::normalize($exercise['name'] ?? '');
        if ($name === '') {
            return false;
        }
        foreach ($lift['exclude'] as $excluded) {
            if (str_contains($name, $excluded)) {
                return false;
            }
        }
        foreach ($lift['names'] as $candidate) {
            if (str_contains($name, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private static function exerciseKey(array $exercise): string
    {
        return ($exercise['exerciseId'] ?? null) ? 'id:'.$exercise['exerciseId'] : 'name:'.self::normalize($exercise['name'] ?? '');
    }

    // --- Series temporales: cada métrica devuelve su valor final y su evolución (no decreciente) ----------

    /** @return array{value: float, timeline: list<array{date: string, value: float}>} */
    private static function cumulative(array $events): array
    {
        $value = 0.0;
        $timeline = [];
        foreach ($events as $event) {
            if (! ($event['amount'] > 0)) {
                continue;
            }
            $value += $event['amount'];
            $timeline[] = ['date' => $event['date'], 'value' => $value];
        }

        return ['value' => $value, 'timeline' => $timeline];
    }

    /** @return array{value: float, timeline: list<array{date: string, value: float}>} */
    private static function maximum(array $events): array
    {
        $value = 0.0;
        $timeline = [];
        foreach ($events as $event) {
            if ($event['amount'] > $value) {
                $value = (float) $event['amount'];
                $timeline[] = ['date' => $event['date'], 'value' => $value];
            }
        }

        return ['value' => $value, 'timeline' => $timeline];
    }

    /** Puntuación compuesta: el entero es el nivel alcanzado y la fracción, el avance al siguiente. */
    private static function subScore(float $value, array $thresholds): float
    {
        $level = count(array_filter($thresholds, fn ($t): bool => $value >= $t));
        if ($level >= count($thresholds)) {
            return (float) $level;
        }
        $previous = $level > 0 ? $thresholds[$level - 1] : 0;

        return $level + max(0, min(0.999, ($value - $previous) / ($thresholds[$level] - $previous)));
    }

    /** Logro compuesto: se queda con la mejor de varias vías (p. ej. reps corporales o lastre). */
    private static function composite(array $definition, array $events): array
    {
        $best = array_fill_keys(array_column($definition['subs'], 'key'), 0.0);
        $value = 0.0;
        $timeline = [];
        foreach ($events as $event) {
            $key = $event['key'];
            if (! ($event['amount'] > ($best[$key] ?? 0))) {
                continue;
            }
            $best[$key] = (float) $event['amount'];
            $score = max(array_map(fn (array $s): float => self::subScore($best[$s['key']], $s['thresholds']), $definition['subs']));
            if ($score > $value) {
                $value = $score;
                $timeline[] = ['date' => $event['date'], 'value' => $value];
            }
        }
        $ranked = array_map(fn (array $s): array => ['sub' => $s, 'score' => self::subScore($best[$s['key']], $s['thresholds'])], $definition['subs']);
        usort($ranked, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $sub = $ranked[0]['sub'];
        $level = (int) floor($value);

        return ['value' => $value, 'timeline' => $timeline, 'progress' => [
            'current' => self::round($best[$sub['key']], 2), 'target' => $level < count($sub['thresholds']) ? $sub['thresholds'][$level] : null,
            'unit' => $sub['unit'], 'label' => $sub['label'],
        ]];
    }

    // --- Métricas de entrenos ----------------------------------------------------------------------------

    /** @return array<string, list<array<string, mixed>>> */
    private function workoutEvents(array $workouts): array
    {
        $events = array_fill_keys(['sessions', 'morning', 'night', 'weekend', 'sessionVolume', 'totalVolume', 'totalSets', 'sessionSets', 'failure', 'lightning',
            'weekVolume', 'bench', 'squat', 'deadlift', 'ohp', 'row', 'pullup', 'dips', 'prTotal', 'prSession', 'progression', 'relative', 'dropDepth', 'deepDrops'], []);

        // Sesiones y horarios (fuerza y cardio)
        foreach ($workouts as $w) {
            if ($w['type'] === 'other') {
                continue;
            }
            $date = $w['dayId'];
            $events['sessions'][] = ['date' => $date, 'amount' => 1];
            $start = self::clock($w['raw']['startTime'] ?? null);
            if ($start !== null && $start <= '08:30') {
                $events['morning'][] = ['date' => $date, 'amount' => 1];
            }
            if ($start !== null && $start >= '21:00') {
                $events['night'][] = ['date' => $date, 'amount' => 1];
            }
            $weekday = self::weekday($date);
            if ($weekday === 0 || $weekday === 6) {
                $events['weekend'][] = ['date' => $date, 'amount' => 1];
            }
        }

        $weekVolumes = [];
        $bestOneRm = [];
        $firstBasicOneRm = [];

        foreach ($workouts as $w) {
            if ($w['type'] !== 'strength') {
                continue;
            }
            $date = $w['dayId'];
            $volume = 0.0;
            $completedSets = 0;
            $effectiveCount = 0;
            $sessionOneRm = [];
            $sessionLift = ['bench' => 0.0, 'squat' => 0.0, 'deadlift' => 0.0, 'ohp' => 0.0];

            foreach ($w['exercises'] as $exercise) {
                $completedSets += count(array_filter(self::sets($exercise), self::isCompleted(...)));
                $effective = self::effectiveSets($exercise);
                $effectiveCount += count($effective);

                foreach ($effective as $set) {
                    $volume += self::setVolume($set);
                    $weight = self::num($set['weight'] ?? null);
                    $reps = self::num($set['reps'] ?? null);
                    if (self::setType($set) === 'F' || self::num($set['rpe'] ?? null) == 10) {
                        $events['failure'][] = ['date' => $date, 'amount' => 1];
                    }

                    // Dropsets: profundidad = drops válidos tras la serie principal
                    $depth = count(self::validDrops($set));
                    if (($set['setKind'] ?? null) === 'dropset' || $depth > 0) {
                        $events['dropDepth'][] = ['date' => $date, 'amount' => $depth];
                        if ($depth >= 3) {
                            $events['deepDrops'][] = ['date' => $date, 'amount' => 1];
                        }
                    }

                    foreach (['bench', 'squat', 'deadlift', 'ohp'] as $lift) {
                        if (! self::matchesLift($exercise, $lift) || $weight <= 0) {
                            continue;
                        }
                        $events[$lift][] = ['date' => $date, 'amount' => $weight];
                        $sessionLift[$lift] = max($sessionLift[$lift], $weight);
                    }
                    if (self::matchesLift($exercise, 'row') && $weight > 0 && $reps >= 3) {
                        $events['row'][] = ['date' => $date, 'amount' => $weight];
                    }
                    foreach (['pullup', 'dips'] as $lift) {
                        if (! self::matchesLift($exercise, $lift)) {
                            continue;
                        }
                        if ($weight == 0) {
                            $events[$lift][] = ['date' => $date, 'key' => 'reps', 'amount' => $reps];
                        } elseif ($weight > 0 && $reps >= 3) {
                            $events[$lift][] = ['date' => $date, 'key' => 'lastre', 'amount' => $weight];
                        }
                    }

                    if ($weight > 0) {
                        $key = self::exerciseKey($exercise);
                        $sessionOneRm[$key] = max($sessionOneRm[$key] ?? 0.0, self::oneRm($weight, $reps));
                    }
                }
            }

            $events['sessionVolume'][] = ['date' => $date, 'amount' => $volume];
            $events['totalVolume'][] = ['date' => $date, 'amount' => $volume];
            $events['totalSets'][] = ['date' => $date, 'amount' => $completedSets];
            $events['sessionSets'][] = ['date' => $date, 'amount' => $completedSets];

            $weekVolumes[$w['weekId']] = ($weekVolumes[$w['weekId']] ?? 0.0) + $volume;
            $events['weekVolume'][] = ['date' => $date, 'amount' => $weekVolumes[$w['weekId']]];

            // Sesión relámpago: 12+ series efectivas en 45 minutos o menos
            $start = self::clock($w['raw']['startTime'] ?? null);
            $end = self::clock($w['raw']['endTime'] ?? null);
            if ($start !== null && $end !== null && $effectiveCount >= 12) {
                $minutes = self::clockMinutes($end) - self::clockMinutes($start);
                if ($minutes < 0) {
                    $minutes += 1440;
                }
                if ($minutes > 0 && $minutes <= 45) {
                    $events['lightning'][] = ['date' => $date, 'amount' => 1];
                }
            }

            // PRs: un ejercicio cuenta como récord si su mejor 1RM de la sesión supera el mejor previo
            $prs = 0;
            foreach ($sessionOneRm as $key => $oneRm) {
                $previous = $bestOneRm[$key] ?? null;
                if ($previous !== null && $oneRm > $previous) {
                    $prs++;
                }
                if ($previous === null || $oneRm > $previous) {
                    $bestOneRm[$key] = $oneRm;
                }
            }
            $events['prTotal'][] = ['date' => $date, 'amount' => $prs];
            $events['prSession'][] = ['date' => $date, 'amount' => $prs];

            // Progresión: mejora del 1RM respecto a la primera sesión de cada básico
            $progression = 0.0;
            foreach ($w['exercises'] as $exercise) {
                foreach (['bench', 'squat', 'deadlift', 'ohp'] as $lift) {
                    if (! self::matchesLift($exercise, $lift)) {
                        continue;
                    }
                    $best = max([0.0, ...array_map(fn (array $s): float => self::oneRm($s['weight'] ?? null, $s['reps'] ?? null), self::effectiveSets($exercise))]);
                    if ($best <= 0) {
                        continue;
                    }
                    $first = $firstBasicOneRm[$lift] ?? null;
                    if ($first === null) {
                        $firstBasicOneRm[$lift] = ['dayId' => $w['dayId'], 'value' => $best];
                    } elseif ($first['dayId'] === $w['dayId']) {
                        $firstBasicOneRm[$lift]['value'] = max($first['value'], $best);
                    } else {
                        $progression = max($progression, ($best - $first['value']) / $first['value'] * 100);
                    }
                }
            }
            $events['progression'][] = ['date' => $date, 'amount' => self::round($progression, 1)];

            $events['relative'][] = ['date' => $date, 'lifts' => $sessionLift];
        }

        return $events;
    }

    /** Fuerza relativa: mejor levantamiento de la sesión ÷ pesaje más cercano a esa fecha. @return list<array<string, mixed>> */
    private static function relativeEvents(array $relative, array $weightLogs): array
    {
        $logs = [];
        foreach ($weightLogs as $entry) {
            $date = is_array($entry) ? self::dayIdOf($entry) : null;
            $weight = is_array($entry) ? self::num($entry['weight'] ?? null) : 0.0;
            if ($date !== null && $weight > 0) {
                $logs[] = ['date' => $date, 'weight' => $weight];
            }
        }
        usort($logs, fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        if ($logs === []) {
            return [];
        }
        $bodyWeightOn = function (string $dayId) use ($logs): float {
            $best = $logs[0];
            foreach ($logs as $log) {
                if (abs(self::daysBetween($dayId, $log['date'])) < abs(self::daysBetween($dayId, $best['date']))) {
                    $best = $log;
                }
            }

            return $best['weight'];
        };
        $events = [];
        foreach ($relative as $entry) {
            foreach (['squat', 'bench', 'deadlift'] as $key) {
                if ($entry['lifts'][$key] > 0) {
                    $events[] = ['date' => $entry['date'], 'key' => $key, 'amount' => self::round($entry['lifts'][$key] / $bodyWeightOn($entry['date']), 3)];
                }
            }
        }

        return $events;
    }

    /** Vacío muscular: niveles I-III por profundidad de drops; IV con 10 series de 3+ drops. */
    private static function dropsets(array $depthEvents, array $deepEvents): array
    {
        $depths = [2, 3, 4];
        $merged = [...array_map(fn (array $e): array => [...$e, 'kind' => 'depth'], $depthEvents), ...array_map(fn (array $e): array => [...$e, 'kind' => 'deep'], $deepEvents)];
        $maxDepth = 0;
        $deep = 0;
        $value = 0.0;
        $timeline = [];
        // Orden cronológico estable (ambos vienen ya ordenados por entreno)
        usort($merged, fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        foreach ($merged as $event) {
            if ($event['kind'] === 'depth') {
                $maxDepth = max($maxDepth, $event['amount']);
            } else {
                $deep++;
            }
            $score = self::dropsetScore($maxDepth, $deep, $depths);
            if ($score > $value) {
                $value = $score;
                $timeline[] = ['date' => $event['date'], 'value' => $value];
            }
        }
        $level = (int) floor($value);
        $progress = $level < 3
            ? ['current' => $maxDepth, 'target' => $depths[$level], 'unit' => 'drops', 'label' => 'Profundidad máxima']
            : ['current' => $deep, 'target' => $level >= 4 ? null : 10, 'unit' => 'series', 'label' => 'Series con 3+ drops'];

        return ['value' => $value, 'timeline' => $timeline, 'progress' => $progress];
    }

    /** @param list<int> $depths */
    private static function dropsetScore(int|float $maxDepth, int $deep, array $depths): float
    {
        $level = count(array_filter($depths, fn (int $d): bool => $maxDepth >= $d));
        if ($level >= 3) {
            return $deep >= 10 ? 4.0 : 3 + min(0.999, $deep / 10);
        }
        $previous = $level > 0 ? $depths[$level - 1] : 0;

        return $level + max(0, min(0.999, ($maxDepth - $previous) / ($depths[$level] - $previous)));
    }

    /** Báscula: racha máxima de días consecutivos con pesaje. */
    private static function weightStreak(array $weightLogs): array
    {
        $ids = [];
        foreach ($weightLogs as $entry) {
            $id = is_array($entry) ? self::dayIdOf($entry) : null;
            if ($id !== null) {
                $ids[$id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids, SORT_STRING);
        $run = 0;
        $value = 0;
        $previous = null;
        $timeline = [];
        foreach ($ids as $id) {
            $id = (string) $id;
            $run = $previous !== null && self::shiftDay($previous, 1) === $id ? $run + 1 : 1;
            $previous = $id;
            if ($run > $value) {
                $value = $run;
                $timeline[] = ['date' => $id, 'value' => $value];
            }
        }

        return ['value' => $value, 'timeline' => $timeline];
    }

    // --- Plan: semanas cerradas según la versión del plan vigente en cada una -----------------------------

    /** normalizeWeeklyPlan (routineUtils.js) con fecha de inicio ya resuelta. */
    private static function normalizePlan(array $plan, string $todayId): array
    {
        if (! is_array($plan['weeks'] ?? null)) {
            $days = [];
            for ($d = 0; $d <= 6; $d++) {
                $days[(string) $d] = $plan[$d] ?? $plan[(string) $d] ?? null;
            }

            return ['weeksCount' => 1, 'startDate' => ($plan['startDate'] ?? null) ?: $todayId, 'manualActiveWeek' => null, 'weeks' => ['0' => $days]];
        }
        $count = (int) (($plan['weeksCount'] ?? 0) ?: count($plan['weeks']) ?: 1);
        $weeks = [];
        for ($i = 0; $i < $count; $i++) {
            $weeks[(string) $i] = ($plan['weeks'][$i] ?? $plan['weeks'][(string) $i] ?? null) ?: array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], null);
        }
        $manual = $plan['manualActiveWeek'] ?? null;

        return ['weeksCount' => $count, 'startDate' => ($plan['startDate'] ?? null) ?: $todayId,
            'manualActiveWeek' => is_int($manual) || is_float($manual) ? $manual : null, 'weeks' => $weeks];
    }

    private static function pendingApplies(array $plan, string $dayId): bool
    {
        $from = $plan['pendingPlan']['effectiveFrom'] ?? null;

        return is_string($from) && $from <= $dayId && is_array($plan['pendingPlan']['plan'] ?? null);
    }

    private static function cycleWeek(array $plan, string $dayId, string $todayId): int|float
    {
        if (self::pendingApplies($plan, $dayId)) {
            $plan = $plan['pendingPlan']['plan'];
        }
        $normalized = self::normalizePlan($plan, $todayId);
        $count = $normalized['weeksCount'];
        if ($count <= 1) {
            return 0;
        }
        if ($normalized['manualActiveWeek'] !== null && $normalized['manualActiveWeek'] >= 0) {
            return fmod($normalized['manualActiveWeek'], $count);
        }
        if (! self::isDayId($normalized['startDate'])) {
            return 0;
        }
        $diff = intdiv(self::daysBetween(self::mondayOf($normalized['startDate']), self::mondayOf($dayId)), 7);

        return (($diff % $count) + $count) % $count;
    }

    private static function assignedRoutine(array $plan, string $dayId, string $todayId): mixed
    {
        if (self::pendingApplies($plan, $dayId)) {
            $plan = $plan['pendingPlan']['plan'];
        }
        $normalized = self::normalizePlan($plan, $todayId);
        $week = $normalized['weeks'][(string) self::cycleWeek($normalized, $dayId, $todayId)] ?? [];
        $day = (string) self::weekday($dayId);

        return (is_array($week) ? ($week[$day] ?? $week[(int) $day] ?? null) : null) ?: null;
    }

    /** Sin versiones guardadas se usa el plan actual; si hay versiones, manda la última anterior o igual al lunes. */
    private static function planResolver(?array $weeklyPlan, array $planVersions): \Closure
    {
        $withStart = fn (array $plan): array => [...$plan, 'startDate' => ($plan['startDate'] ?? null) ?: self::BASELINE_MONDAY];
        $versions = [];
        foreach ($planVersions as $version) {
            if (is_array($version) && self::isDayId($version['id'] ?? null) && ! empty($version['weeks'])) {
                $versions[] = ['id' => $version['id'], 'plan' => $withStart($version)];
            }
        }
        usort($versions, fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        if ($versions !== []) {
            return function (string $monday) use ($versions): ?array {
                $found = null;
                foreach ($versions as $version) {
                    if ($version['id'] <= $monday) {
                        $found = $version['plan'];
                    }
                }

                return $found;
            };
        }

        return fn (string $monday): ?array => $weeklyPlan ? $withStart($weeklyPlan) : null;
    }

    /** @return list<array<string, mixed>> */
    private function preparePlanWeeks(?array $weeklyPlan, array $planVersions, array $protections, array $workouts, string $todayId): array
    {
        $sessions = array_values(array_filter($workouts, fn (array $w): bool => $w['type'] !== 'other'));
        if ($sessions === []) {
            return [];
        }
        $planFor = self::planResolver($weeklyPlan, $planVersions);
        $strengthDays = [];
        $byWeek = [];
        foreach ($sessions as $w) {
            $byWeek[$w['weekId']] ??= ['total' => 0, 'strength' => 0];
            $byWeek[$w['weekId']]['total']++;
            // Como en la racha, el cardio no cubre la cuota del plan
            if ($w['type'] === 'cardio') {
                continue;
            }
            $byWeek[$w['weekId']]['strength']++;
            $strengthDays[$w['dayId']] = true;
        }
        $protectedDays = [];
        foreach ($protections as $protection) {
            $id = is_array($protection) ? self::dayIdOf($protection) : null;
            if ($id !== null && ! isset($strengthDays[$id])) {
                $protectedDays[$id] = true;
            }
        }

        $weekIds = array_map('strval', array_keys($byWeek));
        sort($weekIds, SORT_STRING);
        $weeks = [];
        // El historial empieza en el primer entreno; solo cuentan semanas terminadas y con días de plan
        for ($id = $weekIds[0]; self::shiftDay($id, 7) <= $todayId; $id = self::shiftDay($id, 7)) {
            $plan = $planFor($id);
            $days = array_map(fn (int $i): string => self::shiftDay($id, $i), range(0, 6));
            // Antes de la fecha de inicio no había plan que cumplir
            if ($plan === null || $days[6] < $plan['startDate']) {
                continue;
            }
            $scheduled = count(array_filter($days, fn (string $day): bool => (bool) self::assignedRoutine($plan, $day, $todayId)));
            if ($scheduled === 0) {
                continue;
            }
            $active = self::pendingApplies($plan, $id) ? $plan['pendingPlan']['plan'] : $plan;
            $activeWeek = self::normalizePlan($active, $todayId)['weeks'][(string) self::cycleWeek($plan, $id, $todayId)] ?? null;
            $deload = is_array($activeWeek) && ($activeWeek['deload'] ?? null) === true;
            $target = $deload ? (int) ceil($scheduled / 2) : $scheduled;
            $done = $byWeek[$id] ?? ['total' => 0, 'strength' => 0];
            $shielded = min(count(array_filter($days, fn (string $day): bool => isset($protectedDays[$day]))), max(0, $target - $done['strength']));
            $weeks[] = [
                'id' => $id, 'sunday' => $days[6], 'scheduled' => $scheduled, 'target' => $target, 'deload' => $deload, 'shielded' => $shielded,
                'sessions' => $done['total'], 'strength' => $done['strength'], 'completed' => $target <= $done['strength'] + $shielded,
            ];
        }

        return $weeks;
    }

    /** Racha máxima de semanas que cumplen `isClean`; las semanas sin días de plan no cortan ni suman. */
    private static function weekStreak(array $weeks, callable $isClean): array
    {
        $run = 0;
        $value = 0;
        $timeline = [];
        foreach ($weeks as $week) {
            $run = $isClean($week) ? $run + 1 : 0;
            if ($run > $value) {
                $value = $run;
                $timeline[] = ['date' => $week['sunday'], 'value' => $value];
            }
        }

        return ['value' => $value, 'timeline' => $timeline];
    }

    // --- Ensamblado --------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function levelInfo(array $definition, array $metric): array
    {
        $thresholds = $definition['thresholds'];
        $value = $metric['value'];
        $level = count(array_filter($thresholds, fn ($t): bool => $value >= $t));
        $levelDates = [];
        foreach (array_slice($thresholds, 0, $level) as $threshold) {
            $date = null;
            foreach ($metric['timeline'] as $point) {
                if ($point['value'] >= $threshold) {
                    $date = $point['date'];
                    break;
                }
            }
            $levelDates[] = $date;
        }
        $next = $level < count($thresholds) ? $thresholds[$level] : null;
        $progress = $metric['progress'] ?? ['current' => $value, 'target' => $next, 'unit' => $definition['unit'] ?? null, 'label' => null];
        $target = $progress['target'];
        $ratio = $target === null ? 1 : ($target > 0 ? max(0, min(1, $progress['current'] / $target)) : 0);

        return [
            'id' => $definition['id'], 'family' => $definition['family'], 'level' => $level, 'maxLevel' => count($thresholds),
            'value' => self::clean($value), 'levelDates' => $levelDates, 'nextThreshold' => self::clean($next),
            'current' => self::clean($progress['current']), 'target' => self::clean($target), 'unit' => $progress['unit'], 'progressLabel' => $progress['label'],
            'ratio' => self::clean($ratio),
        ];
    }

    /** Número como en JavaScript: 25 y no 25.0. */
    private static function clean(int|float|null $value): int|float|null
    {
        return is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }

    /** @return array{nodes: list<array<string, mixed>>, unlockedCount: int, total: int} */
    private static function tree(array $results): array
    {
        $byId = Catalog::byId();
        $treeNodes = Catalog::treeNodes();
        $nodesById = array_column($treeNodes, null, 'id');
        $levelOf = fn (string $id): int => $results[$id]['level'] ?? 0;
        $nameOf = fn (string $id): string => $byId[$id]['name'] ?? $id;
        $levels = Catalog::levels();
        $roman = fn (int $level): string => $levels[$level - 1]['roman'] ?? (string) $level;
        $unlocked = [];
        $nodes = [];
        foreach ($treeNodes as $node) {
            $requires = $node['requires'];
            $requirements = [];
            if (isset($requires['after'])) {
                $requirements[] = ['text' => 'Nodo previo: '.($nodesById[$requires['after']]['name'] ?? $requires['after']), 'met' => ! empty($unlocked[$requires['after']])];
            }
            foreach ($requires['all'] ?? [] as [$id, $level]) {
                $requirements[] = ['text' => $nameOf($id).' · nivel '.$roman($level), 'met' => $levelOf($id) >= $level];
            }
            if (isset($requires['anyOf'])) {
                ['count' => $count, 'level' => $level, 'ids' => $ids] = $requires['anyOf'];
                $done = count(array_filter($ids, fn (string $id): bool => $levelOf($id) >= $level));
                $scope = $count === 1 ? 'Cualquiera de' : $count.' de';
                $requirements[] = ['text' => $scope.' '.implode(', ', array_map($nameOf, $ids)).' · nivel '.$roman($level).' ('.min($done, $count).'/'.$count.')', 'met' => $done >= $count];
            }
            if (isset($requires['nodes'])) {
                ['count' => $count, 'ids' => $ids] = $requires['nodes'];
                $done = count(array_filter($ids, fn (string $id): bool => ! empty($unlocked[$id])));
                $names = array_map(fn (string $id): string => $nodesById[$id]['name'] ?? $id, $ids);
                $requirements[] = ['text' => $count.' de los nodos finales: '.implode(', ', $names).' ('.min($done, $count).'/'.$count.')', 'met' => $done >= $count];
            }
            if (isset($requires['levelCount'])) {
                ['count' => $count, 'level' => $level] = $requires['levelCount'];
                $done = count(array_filter($results, fn (array $r): bool => $r['level'] >= $level));
                $requirements[] = ['text' => $count.' logros en nivel '.$roman($level).' ('.min($done, $count).'/'.$count.')', 'met' => $done >= $count];
            }
            $isUnlocked = array_reduce($requirements, fn (bool $carry, array $r): bool => $carry && $r['met'], true);
            $unlocked[$node['id']] = $isUnlocked;
            $nodes[] = ['id' => $node['id'], 'branch' => $node['branch'], 'name' => $node['name'], 'reward' => $node['reward'], 'requirements' => $requirements, 'unlocked' => $isUnlocked];
        }

        return ['nodes' => $nodes, 'unlockedCount' => count(array_filter($nodes, fn (array $n): bool => $n['unlocked'])), 'total' => count($nodes)];
    }
}
