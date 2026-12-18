<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\Audit\Actions\RecordAuditEntry;
use Platform\Identity\Models\User;
use Zenith\Compliance\Actions\EvaluateAffectedWeeks;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Shared\Support\ClientKey;
use Zenith\Workouts\Exceptions\WorkoutVersionConflict;
use Zenith\Workouts\Models\CardioDetail;
use Zenith\Workouts\Models\Workout;

class SaveCardioWorkout
{
    public function __construct(private GetWorkout $get, private CreateWorkoutHeader $header, private WorkoutDates $dates, private RecordAuditEntry $audit, private EvaluateAffectedWeeks $compliance) {}

    /** @param array<string, mixed> $data */
    public function execute(User $user, array $data, ?string $id = null): Workout
    {
        return DB::transaction(function () use ($user, $data, $id): Workout {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $id === null ? $this->header->existing($user->id, $data['client_id'] ?? null, ClientKey::requested($data)) : null;
            if ($existing !== null) {
                return $existing;
            }
            $data['completed_at'] = Carbon::parse($data['started_at'])->utc()->addSeconds($data['duration_seconds'])->toISOString();
            // Sin nombre (la app), el del tipo de actividad; el MCP conserva el que le den, como el Worker.
            $data['name'] = isset($data['name']) && trim($data['name']) !== '' ? trim($data['name']) : 'Cardio: '.config('zenith.cardio_activities.'.$data['activity_type']);
            $previousDate = null;
            if ($id === null) {
                $workout = $this->header->execute($user->id, $data, true, 'cardio');
                $detail = new CardioDetail;
                $detail->workout_id = $workout->id;
            } else {
                $workout = $this->get->execute($user->id, $id, true);
                $previousDate = $workout->local_date->toDateString();
                if ($workout->session_type !== 'cardio' || $workout->status !== 'completed') {
                    throw new ZenithException('Solo se puede corregir una sesión de cardio completada.', 409);
                }
                if ($workout->version !== $data['version']) {
                    throw new WorkoutVersionConflict($workout->version);
                }
                // Validate the new pair, without comparing the new start to the old finish.
                $workout->completed_at = null;
                $this->dates->start($workout, $data['started_at']);
                $this->dates->end($workout, $data['completed_at']);
                $workout->name = $data['name'];
                $workout->notes = $data['notes'] ?? null;
                $workout->version++;
                $workout->save();
                $detail = CardioDetail::query()->findOrFail($workout->id);
            }
            $detail->fill(['distance_meters' => null, 'calories' => null, 'average_heart_rate' => null, 'steps' => null, ...Arr::only($data, CardioDetail::FIELDS)]);
            $detail->save();
            if ($id === null) {
                $this->audit->execute('zenith.workout.logged', $user, $workout);
            }
            $this->compliance->execute($user->id, $previousDate ?? $workout->local_date->toDateString(), $workout->local_date->toDateString());

            return $workout->load(Workout::RELATIONS);
        });
    }
}
