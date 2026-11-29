<?php

namespace Zenith\Imports\Collections;

use Illuminate\Support\Carbon;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\Imports\ExportReader;
use Zenith\Imports\ImportContext;
use Zenith\Imports\Models\ImportMapping;
use Zenith\Routines\Models\Routine;
use Zenith\Workouts\Actions\SaveWorkoutDocument;
use Zenith\Workouts\Actions\WorkoutDates;
use Zenith\Workouts\Models\CardioDetail;
use Zenith\Workouts\Models\Workout;

class WorkoutsImporter
{
    public function __construct(private ExercisesImporter $exercises, private SaveWorkoutDocument $save, private WorkoutDates $dates, private EvaluateAffectedWeeks $compliance) {}

    /** @param array<string, mixed> $document */
    public function import(ImportContext $context, array $document): void
    {
        $id = $document['id'];
        $interval = $this->interval($context, $document);
        if ($interval === null) {
            $context->report->omit('workouts', $id, 'fecha u horas inválidas');

            return;
        }
        [$start, $end] = $interval;
        if ($start->isFuture() || $end->isFuture()) {
            $context->report->omit('workouts', $id, 'sesión futura');

            return;
        }
        $type = $document['sessionType'] ?? 'strength';
        if (! in_array($type, ['strength', 'cardio'], true)) {
            $context->report->omit('workouts', $id, 'tipo de sesión desconocido');

            return;
        }
        $scale = $document['effortScale'] ?? $context->effortScale;
        $scale = is_string($scale) ? strtolower($scale) : '';
        if (! in_array($scale, ['rpe', 'rir'], true)) {
            $context->report->issue('escala de esfuerzo inválida; se usa ajuste de cuenta', $id, true);
            $scale = $context->effortScale;
        }
        $name = $context->text($document['name'] ?? $document['title'] ?? null, 200, $id, 'workout.name');
        if ($name === null || trim($name) === '') {
            $context->report->omit('workouts', $id, 'nombre ausente');

            return;
        }
        $data = ['name' => $name, 'notes' => $context->text($document['notes'] ?? null, 5000, $id, 'workout.notes'), 'effort_scale' => $scale,
            'session_type' => $type, 'started_at' => $start->toISOString(), 'completed_at' => $end->toISOString(), 'exercises' => [], 'cardio' => null];
        if ($type === 'cardio') {
            $data['cardio'] = $this->cardio($context, $document['cardioStats'] ?? null, $id);
            if ($data['cardio'] === null) {
                $context->report->omit('workouts', $id, 'duración de cardio inválida');

                return;
            }
        } else {
            foreach ($context->rows($document['exercises'] ?? null, (int) config('zenith.max_exercises_per_workout'), $id, 'workout.exercises') as $source) {
                $sets = [];
                foreach ($context->rows($source['sets'] ?? null, (int) config('zenith.max_sets_per_exercise'), $id, 'workout.sets') as $set) {
                    $converted = $this->set($context, $set, $id, $start, $end);
                    if ($converted !== null) {
                        $sets[] = $converted;
                    }
                }
                if ($sets === []) {
                    continue;
                }
                $exercise = $this->exercises->resolve($context, $source, $id);
                if ($exercise === null) {
                    $context->report->issue('ejercicio de sesión omitido', $id, true);

                    continue;
                }
                $snapshot = $this->exercises->historicalSnapshot($context, $source, $exercise, $id);
                $data['exercises'][] = ['exercise_id' => $exercise->id, ...$snapshot, 'sets' => $sets,
                    'notes' => $context->text($source['notes'] ?? null, 1000, $id, 'workout.exercise.notes')];
            }
            if ($data['exercises'] === []) {
                $context->report->omit('workouts', $id, 'sin series completadas importables');

                return;
            }
        }
        // Rutina de origen (si se importó) y nombre que tenía al entrenar.
        $routineMapping = is_string($document['routineId'] ?? null) ? $context->mapping('routines', $document['routineId']) : null;
        $data['routine_id'] = $routineMapping === null ? null : Routine::withTrashed()->where('user_id', $context->user->id)->whereKey($routineMapping->target_id)->value('id');
        $data['routine_name'] = $context->text($document['routineName'] ?? null, 200, $id, 'workout.routineName');
        $mapping = $context->mapping('workouts', $id);
        $target = $mapping === null ? null : Workout::query()->where('user_id', $context->user->id)->find($mapping->target_id);
        $context->sync('workouts', $id, ['source' => $document, 'resolved' => $data], function (?ImportMapping $mapping) use ($context, $target, $data, $id): Workout {
            $workout = $target ?? new Workout;
            $previousDate = $workout->exists ? $workout->local_date->toDateString() : null;
            $workout->user_id = $context->user->id;
            $workout->name = $data['name'];
            $workout->notes = $data['notes'];
            $workout->routine_id = $data['routine_id'];
            $workout->routine_name = $data['routine_name'] === null || trim($data['routine_name']) === '' ? null : trim($data['routine_name']);
            // El id de Firestore sirve de client_id: la aplicación lo reconoce y un reintento suyo no duplica la sesión.
            $workout->client_id = strlen($id) <= 128 && preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1 ? $id : null;
            $workout->effort_scale = $data['effort_scale'];
            $workout->session_type = $data['session_type'];
            $workout->completed_at = null;
            $workout->cancelled_at = null;
            $this->dates->start($workout, $data['started_at']);
            $this->dates->end($workout, $data['completed_at']);
            $workout->status = 'completed';
            if ($workout->exists) {
                $workout->version++;
            }
            $workout->save();
            // Full document replacement keeps the session UUID but not its child UUIDs.
            $workout->exercises()->delete();
            $workout->cardio()->delete();
            if ($data['cardio'] !== null) {
                $detail = new CardioDetail($data['cardio']);
                $detail->workout_id = $workout->id;
                $detail->save();
            } else {
                $this->save->importCompleted($workout, ['name' => $data['name'], 'notes' => $data['notes'], 'exercises' => $data['exercises']]);
            }
            $this->compliance->execute($context->user->id, $previousDate ?? $workout->local_date->toDateString(), $workout->local_date->toDateString());

            return $workout;
        }, $target !== null);
    }

    /** @param array<string, mixed> $document
     * @return array{Carbon, Carbon}|null
     */
    private function interval(ImportContext $context, array $document): ?array
    {
        $id = $document['id'];
        $effective = $document['date'] ?? $document['createdAt'] ?? null;
        if (ExportReader::day($effective)) {
            $start = $context->localInstant($effective, '00:00', $id);
        } elseif (ExportReader::timestamp($effective)) {
            $start = Carbon::parse($effective)->utc()->startOfSecond();
        } else {
            return null;
        }
        if ($start === null) {
            return null;
        }
        $day = $start->copy()->setTimezone($context->timezone)->toDateString();
        foreach (['startTime', 'endTime'] as $field) {
            if (isset($document[$field]) && ! ExportReader::time($document[$field])) {
                return null;
            }
        }
        if (isset($document['startTime'])) {
            $start = $context->localInstant($day, $document['startTime'], $id);
        }
        $endDay = $day;
        if ($start !== null && isset($document['endTime']) && $document['endTime'] < $start->copy()->setTimezone($context->timezone)->format('H:i')) {
            $endDay = Carbon::parse($day, $context->timezone)->addDay()->toDateString();
        }
        $end = isset($document['endTime']) ? $context->localInstant($endDay, $document['endTime'], $id) : $start?->copy();
        if ($start === null || $end === null) {
            return null;
        }
        if ($end->lt($start)) {
            $nextDay = Carbon::parse($day, $context->timezone)->addDay()->toDateString();
            $end = $context->localInstant($nextDay, $document['endTime'], $id);
            if ($end === null) {
                return null;
            }
        }
        $limit = (int) config('zenith.max_workout_hours') * 3600;
        if ($start->diffInSeconds($end) > $limit) {
            $end = $start->copy()->addSeconds($limit);
            $context->report->issue('duración de sesión acotada', $id);
        }

        return [$start, $end];
    }

    /** @param array<string, mixed> $source
     * @return array<string, mixed>|null
     */
    private function set(ImportContext $context, array $source, string $id, Carbon $start, Carbon $end): ?array
    {
        $reps = $context->integer($source['reps'] ?? null, 1, 1000, $id, 'workout.reps');
        if ($reps === null) {
            $context->report->issue('serie incompleta omitida', $id, true);

            return null;
        }
        [$type, $kind] = RoutinesImporter::kind($context, $source, $id);
        $timestamp = $source['timestamp'] ?? $source['completedAt'] ?? $source['completed_at'] ?? null;
        $completed = $end->copy();
        if ($timestamp !== null) {
            if (ExportReader::timestamp($timestamp)) {
                $completed = Carbon::parse($timestamp)->utc()->startOfSecond();
                if ($completed->lt($start) || $completed->gt($end)) {
                    $completed = $completed->lt($start) ? $start->copy() : $end->copy();
                    $context->report->issue('hora de serie acotada al intervalo', $id);
                }
            } else {
                $context->report->issue('hora de serie inválida; se usa fin de sesión', $id, true);
            }
        }
        $data = ['set_type' => $type, 'set_kind' => $kind, 'reps' => $reps,
            'weight_kg' => $context->weight($source['weight'] ?? null, 0, 9999.99, $id),
            'rpe' => $context->number($source['rpe'] ?? null, 0, 10, 1, $id, 'workout.rpe'),
            'target_rpe' => $context->number($source['targetRpe'] ?? null, 0, 10, 1, $id, 'workout.targetRpe'),
            'completed_at' => $completed->toISOString(), 'drops' => []];
        if ($kind === 'dropset') {
            foreach ($context->rows($source['drops'] ?? null, min(14, (int) config('zenith.max_drops_per_set')), $id, 'workout.drops') as $drop) {
                $dropReps = $context->integer($drop['reps'] ?? null, 1, 1000, $id, 'workout.drop.reps');
                if ($dropReps === null) {
                    $context->report->issue('descenso incompleto omitido', $id, true);

                    continue;
                }
                $data['drops'][] = ['weight_kg' => $context->weight($drop['weight'] ?? null, 0, 9999.99, $id), 'reps' => $dropReps,
                    'rpe' => $context->number($drop['rpe'] ?? null, 0, 10, 1, $id, 'workout.drop.rpe'),
                    'target_rpe' => $context->number($drop['targetRpe'] ?? null, 0, 10, 1, $id, 'workout.drop.targetRpe')];
            }
        } elseif (($source['drops'] ?? []) !== []) {
            $context->report->issue('descensos de serie normal descartados', $id, true);
        }

        return $data;
    }

    /** @return array<string, mixed>|null */
    private function cardio(ImportContext $context, mixed $source, string $id): ?array
    {
        if (! is_array($source)) {
            return null;
        }
        $minutes = $context->number($this->cardioField($context, $source, ['duration', 'durationMinutes'], $id), 0.001, PHP_FLOAT_MAX, 3, $id, 'cardio.duration');
        if ($minutes === null || round($minutes * 60, 0, PHP_ROUND_HALF_UP) < 1) {
            return null;
        }
        $limit = min(172800, (int) config('zenith.max_workout_hours') * 3600);
        if ($minutes > $limit / 60) {
            $context->report->issue('duración de cardio acotada', $id);
        }
        $duration = (int) round(min($minutes, $limit / 60) * 60, 0, PHP_ROUND_HALF_UP);
        $activities = ['CINTA' => 'treadmill', 'CORRER' => 'running', 'CICLISMO' => 'cycling', 'BICI ESTÁTICA' => 'stationary_bike', 'REMO' => 'rowing', 'ELÍPTICA' => 'elliptical', 'CAMINAR' => 'walking'];
        $activity = is_string($source['type'] ?? null) ? ($activities[mb_strtoupper(trim($source['type']), 'UTF-8')] ?? null) : null;
        if ($activity === null) {
            $context->report->issue('tipo de cardio desconocido', $id);
        }
        $distance = $context->number($this->cardioField($context, $source, ['distance', 'distanceKm'], $id), 0, 2147483, 6, $id, 'cardio.distance');

        return ['activity_type' => $activity ?? 'other', 'duration_seconds' => $duration,
            'distance_meters' => $distance === null ? null : (int) round($distance * 1000, 0, PHP_ROUND_HALF_UP),
            'calories' => $context->integer($source['calories'] ?? null, 0, 2147483647, $id, 'cardio.calories'),
            'average_heart_rate' => $context->integer($this->cardioField($context, $source, ['heartRate', 'avgHeartRate', 'averageHeartRate'], $id), 20, 260, $id, 'cardio.heartRate'),
            'steps' => $context->integer($source['steps'] ?? null, 0, 2147483647, $id, 'cardio.steps')];
    }

    /** Explicit numeric aliases in the same source units. Conflicts are reported, never guessed.
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private function cardioField(ImportContext $context, array $source, array $keys, string $id): mixed
    {
        $found = [];
        foreach ($keys as $key) {
            if (isset($source[$key])) {
                $found[$key] = $source[$key];
            }
        }
        if ($found === []) {
            return null;
        }
        $value = reset($found);
        foreach ($found as $other) {
            if ($other !== $value && (! is_numeric($other) || ! is_numeric($value) || (float) $other !== (float) $value)) {
                $context->report->issue('campos de cardio contradictorios: '.$keys[0], $id, true);

                return null;
            }
        }
        if (! isset($source[$keys[0]])) {
            $context->report->issue('alias de campo de cardio usado: '.array_key_first($found), $id);
        }

        return $value;
    }
}
