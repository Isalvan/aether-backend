<?php

namespace Zenith\Workouts\Actions;

use Illuminate\Support\Facades\DB;
use Zenith\Routines\Models\Routine;
use Zenith\Settings\Actions\GetSettings;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Shared\Support\ClientKey;
use Zenith\Workouts\Models\Workout;

class CreateWorkoutHeader
{
    public function __construct(private WorkoutDates $dates, private GetSettings $settings) {}

    public function routine(string $userId, ?string $id): ?Routine
    {
        if ($id === null) {
            return null;
        }

        return Routine::query()->where('user_id', $userId)->whereKey($id)->with(['slots.options.exercise', 'slots.sets'])->first()
            ?? throw ZenithException::invalid('routine_id', 'La rutina no está disponible.');
    }

    /** La sesión ya registrada con ese identificador del cliente, para responder a un reintento sin duplicarla.
     * Caller holds the account lock in a transaction.
     */
    public function existing(string $userId, ?string $clientId, ?string $id = null): ?Workout
    {
        if ($id !== null) {
            // Un id de una sesión ya borrada no se reutiliza: la app la daría por recuperada.
            if (DB::table('zenith_workout_deletions')->where('workout_id', $id)->exists()) {
                throw new ZenithException('Esa sesión se borró y su identificador no se puede reutilizar.', 409);
            }
            $found = ClientKey::existing(Workout::class, 'user_id', $userId, $id);
            if ($found !== null) {
                return $found->load(Workout::RELATIONS);
            }
        }
        if ($clientId === null || $clientId === '') {
            return null;
        }

        return Workout::query()->where('user_id', $userId)->where('client_id', $clientId)->first()?->load(Workout::RELATIONS);
    }

    /** @param array<string, mixed> $data */
    public function execute(string $userId, array $data, bool $completed = false, string $type = 'strength'): Workout
    {
        $routine = $this->routine($userId, $data['routine_id'] ?? null);
        $workout = new Workout(['name' => $data['name'] ?? $routine->name ?? 'Entrenamiento', 'notes' => $data['notes'] ?? null]);
        $workout->user_id = $userId;
        $requested = ClientKey::requested($data);
        if ($requested !== null) {
            $workout->id = $requested;
        }
        $workout->routine_id = $routine?->id;
        $routineName = isset($data['routine_name']) && $data['routine_name'] !== '' ? $data['routine_name'] : null;
        $workout->routine_name = $routineName ?? $routine?->name;
        $workout->client_id = isset($data['client_id']) && $data['client_id'] !== '' ? $data['client_id'] : null;
        $workout->effort_scale = $this->settings->execute($userId)->getAttribute('effort_scale');
        $workout->session_type = $type;
        $this->dates->start($workout, $data['started_at'] ?? now()->toISOString(), ! $completed);
        if ($completed) {
            $this->dates->end($workout, $data['completed_at']);
            $workout->status = 'completed';
        }
        $workout->save();

        return $workout;
    }
}
