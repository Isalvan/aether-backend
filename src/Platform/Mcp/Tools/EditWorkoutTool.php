<?php

namespace Platform\Mcp\Tools;

use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Platform\Identity\Models\User;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Workouts\Actions\GetWorkout;
use Zenith\Workouts\Http\Controllers\WorkoutController;
use Zenith\Workouts\WorkoutOperations;

/**
 * Edición de un entrenamiento por operaciones puntuales. Lee el documento actual, aplica las operaciones
 * y lo guarda con el mismo endpoint de sustitución que la aplicación, comprobando la versión.
 */
class EditWorkoutTool extends ApiTool
{
    public function __construct()
    {
        parent::__construct(
            'edit_workout',
            'Edita un entrenamiento de fuerza con operaciones puntuales, sin reenviar el documento entero. Operaciones (en orden, índices desde 0, todas o ninguna): '
            .'update_set {exercise_index, set_index, weight_kg?, reps?, rpe?, target_rpe?, set_type?, set_kind?}; add_set {exercise_index, set, position?}; remove_set {exercise_index, set_index}; '
            .'add_exercise {exercise_id, sets?, notes?, position?}; remove_exercise {exercise_index}; replace_exercise {exercise_index, exercise_id} (conserva las series); '
            .'move_exercise {from, to}; update_exercise_notes {exercise_index, notes}. Pide antes get_workout para ver los índices y la versión.',
            'zenith', [WorkoutController::class, 'replace'], 'PUT', [
                'workout' => Arg::uuid('Entrenamiento', true),
                'version' => Arg::integer('Versión leída con get_workout; si otro cambio llegó antes, falla.', true),
                'operations' => Arg::list('Lista de {op, ...} con las operaciones descritas.', true),
                'name' => Arg::string('Nombre nuevo.'),
                'notes' => Arg::string('Notas nuevas de la sesión.'),
            ], ['workout' => 'uuid'],
        );
    }

    public function handle(Request $request): Response
    {
        $user = $request->user();
        $workoutId = $request->get('workout');
        if (! $user instanceof User || ! is_string($workoutId)) {
            return parent::handle($request);
        }
        $operations = $request->get('operations');
        if (! is_array($operations) || $operations === []) {
            return Response::error('operations debe ser una lista con al menos una operación.');
        }
        try {
            $workout = app(GetWorkout::class)->execute($user->id, strtolower($workoutId))->payload();
            $exercises = WorkoutOperations::apply($workout, $operations);
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        } catch (ZenithException $exception) {
            return Response::error($exception->getMessage());
        }
        if ($workout['session_type'] !== 'strength') {
            return Response::error('Solo se editan así los entrenamientos de fuerza; para cardio usa update_cardio.');
        }

        return parent::handle($request->merge([
            'name' => $request->get('name', $workout['name']),
            'notes' => $request->get('notes', $workout['notes']),
            'exercises' => $exercises,
        ]));
    }
}
