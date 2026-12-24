<?php

namespace Zenith\Workouts\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Platform\System\Http\Pagination;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;
use Zenith\Shared\Support\ClientKey;
use Zenith\Workouts\Actions\CancelWorkout;
use Zenith\Workouts\Actions\CompleteWorkout;
use Zenith\Workouts\Actions\DeleteWorkout;
use Zenith\Workouts\Actions\GetCurrentWorkout;
use Zenith\Workouts\Actions\GetWorkout;
use Zenith\Workouts\Actions\ListDeletedWorkouts;
use Zenith\Workouts\Actions\ListWorkouts;
use Zenith\Workouts\Actions\LogWorkout;
use Zenith\Workouts\Actions\MergeWorkouts;
use Zenith\Workouts\Actions\ReplaceWorkout;
use Zenith\Workouts\Actions\SaveCardioWorkout;
use Zenith\Workouts\Actions\StartWorkout;
use Zenith\Workouts\Exceptions\WorkoutAlreadyInProgress;
use Zenith\Workouts\Http\ValidateWorkoutDocument;
use Zenith\Workouts\Models\Workout;

#[OA\Tag(name: 'Zenith entrenamientos')]
class WorkoutController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/workouts', operationId: 'zenithWorkoutsIndex', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
        new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)),
        new OA\Parameter(name: 'session_type', in: 'query', schema: new OA\Schema(type: 'string', enum: ['strength', 'cardio'])),
        new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        new OA\Parameter(name: 'routine_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
        new OA\Parameter(name: 'exercise_id', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
        new OA\Parameter(name: 'include', in: 'query', description: 'exercises devuelve documentos completos (ZenithWorkout) en vez de resúmenes', schema: new OA\Schema(type: 'string', enum: ['exercises'])),
        new OA\Parameter(name: 'updated_since', in: 'query', description: 'Solo sesiones cambiadas desde ese instante (no informa de borrados)', schema: new OA\Schema(type: 'string', format: 'date-time')),
    ], responses: [new OA\Response(response: 200, description: 'Historial completado por fin e id descendentes', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(oneOf: [new OA\Schema(ref: '#/components/schemas/ZenithWorkoutSummary'), new OA\Schema(ref: '#/components/schemas/ZenithWorkout')])), new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Filtros inválidos')])]
    public function index(Request $request, ListWorkouts $action): JsonResponse
    {
        $rules = [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1'],
            'session_type' => ['sometimes', 'string', 'in:strength,cardio'], 'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'], 'routine_id' => ['sometimes', 'uuid'], 'exercise_id' => ['sometimes', 'uuid'],
            'include' => ['sometimes', 'string', 'in:exercises'], 'updated_since' => ValidateWorkoutDocument::timestamp(),
        ];
        if ($request->has('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }
        $page = $action->execute((string) $request->user()->getAuthIdentifier(), $request->validate($rules, Validation::messages()));

        return response()->json(['data' => $page->items(), 'meta' => Pagination::meta($page)]);
    }

    #[OA\Post(path: '/api/v1/zenith/workouts', operationId: 'zenithWorkoutsStart', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutStart')), responses: [new OA\Response(response: 201, description: 'Sesión iniciada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 409, description: 'Sesión ya en curso', content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutConflict')), new OA\Response(response: 422, description: 'Validación'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function store(Request $request, StartWorkout $action): JsonResponse|Response
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:1', 'max:200'], 'routine_id' => ['sometimes', 'nullable', 'uuid'], 'started_at' => ValidateWorkoutDocument::timestamp()], Validation::messages());
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($action, $user, $data): JsonResponse {
            try {
                return response()->json(['data' => $action->execute($user, $data)->payload()], 201);
            } catch (WorkoutAlreadyInProgress $exception) {
                return response()->json(['message' => $exception->getMessage(), 'data' => ['workout_id' => $exception->workoutId]], 409);
            }
        });
    }

    #[OA\Get(path: '/api/v1/zenith/workouts/current', operationId: 'zenithWorkoutsCurrent', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Sesión en curso o null', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout', nullable: true)])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function current(Request $request, GetCurrentWorkout $action): JsonResponse
    {
        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier())?->payload()]);
    }

    #[OA\Get(path: '/api/v1/zenith/workouts/{workout}', operationId: 'zenithWorkoutsShow', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'workout', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Documento completo', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function show(Request $request, string $workout, GetWorkout $action): JsonResponse|Response
    {
        return $this->respond(fn () => response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $workout)->payload()]));
    }

    #[OA\Put(path: '/api/v1/zenith/workouts/{workout}', operationId: 'zenithWorkoutsReplace', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'workout', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutReplace')), responses: [new OA\Response(response: 200, description: 'Documento guardado y versión incrementada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 409, description: 'Estado o versión incompatible', content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutConflict')), new OA\Response(response: 422, description: 'Validación'), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function replace(Request $request, string $workout, GetWorkout $get, ValidateWorkoutDocument $validate, ReplaceWorkout $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $workout, $get, $validate, $action, $user): JsonResponse {
            $get->execute($user->id, $workout);

            return response()->json(['data' => $action->execute($user, $workout, $validate->execute($request, true))->payload()]);
        });
    }

    #[OA\Post(path: '/api/v1/zenith/workouts/{workout}/complete', operationId: 'zenithWorkoutsComplete', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'workout', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutComplete')), responses: [new OA\Response(response: 200, description: 'Completado, con marcas batidas', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout'), new OA\Property(property: 'meta', type: 'object', properties: [new OA\Property(property: 'personal_bests', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithWorkoutPersonalBest'))])])), new OA\Response(response: 409, description: 'Estado o versión incompatible', content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutConflict')), new OA\Response(response: 422, description: 'Validación o sin series completadas'), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function complete(Request $request, string $workout, GetWorkout $get, CompleteWorkout $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $workout, $get, $action, $user): JsonResponse {
            $get->execute($user->id, $workout);
            $data = $request->validate(['version' => ['required', Validation::integer(), 'integer', 'min:1'], 'completed_at' => ValidateWorkoutDocument::timestamp()], Validation::messages());
            $result = $action->execute($user, $workout, $data);

            return response()->json(['data' => $result['workout']->payload(), 'meta' => ['personal_bests' => $result['personal_bests']]]);
        });
    }

    #[OA\Post(path: '/api/v1/zenith/workouts/{workout}/cancel', operationId: 'zenithWorkoutsCancel', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'workout', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Cancelado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 409, description: 'No está en curso'), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function cancel(Request $request, string $workout, CancelWorkout $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => response()->json(['data' => $action->execute($user, $workout)->payload()]));
    }

    #[OA\Post(path: '/api/v1/zenith/workouts/log', operationId: 'zenithWorkoutsLog', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutLog')), responses: [new OA\Response(response: 201, description: 'Sesión pasada registrada', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 200, description: 'Ya registrada con ese client_id; se devuelve sin cambios', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 404, description: 'Sesión sustituida no encontrada'), new OA\Response(response: 409, description: 'Sesión sustituida en curso o versión incompatible', content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutConflict')), new OA\Response(response: 422, description: 'Validación o sin series completadas'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function log(Request $request, ValidateWorkoutDocument $validate, LogWorkout $action): JsonResponse|Response
    {
        $data = $validate->execute($request, false);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => $this->created($action->execute($user, $data)));
    }

    #[OA\Post(path: '/api/v1/zenith/workouts/merge', operationId: 'zenithWorkoutsMerge', summary: 'Fusionar dos entrenamientos de fuerza terminados',
        description: 'Crea un entrenamiento nuevo con los ejercicios de los dos agrupados y sus series alineadas por orden; si en una posición las dos series son distintas se queda la de más volumen (empate: la del primero). Empieza en el inicio más temprano y termina en el fin más tardío. Con delete_originals los originales se borran en la misma transacción.',
        tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', required: ['workout_ids'], properties: [
            new OA\Property(property: 'workout_ids', type: 'array', minItems: 2, maxItems: 2, items: new OA\Items(type: 'string', format: 'uuid')),
            new OA\Property(property: 'versions', type: 'object', description: 'Versión esperada de cada original, por identificador', additionalProperties: new OA\AdditionalProperties(type: 'integer')),
            new OA\Property(property: 'name', type: 'string', maxLength: 200), new OA\Property(property: 'notes', type: 'string', maxLength: 5000, nullable: true),
            new OA\Property(property: 'delete_originals', type: 'boolean', default: false),
            new OA\Property(property: 'client_id', type: 'string', nullable: true, maxLength: 128, pattern: '^[A-Za-z0-9_-]{1,128}$', description: 'Idempotencia: si ya hay una sesión de la cuenta con este valor, se devuelve con 200 sin duplicar ni repetir borrados.'),
        ])),
        responses: [new OA\Response(response: 201, description: 'Entrenamiento fusionado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout'), new OA\Property(property: 'meta', type: 'object', properties: [new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'deleted', type: 'array', items: new OA\Items(type: 'string', format: 'uuid'))])])), new OA\Response(response: 200, description: 'Ya fusionado con ese client_id; se devuelve sin duplicar ni repetir borrados', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout'), new OA\Property(property: 'meta', type: 'object', properties: [new OA\Property(property: 'conflicts', type: 'integer'), new OA\Property(property: 'deleted', type: 'array', items: new OA\Items(type: 'string', format: 'uuid'))])])), new OA\Response(response: 404, description: 'Entrenamiento no encontrado'), new OA\Response(response: 409, description: 'Versión distinta', content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutConflict')), new OA\Response(response: 422, description: 'Validación o entrenamientos no fusionables'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function merge(Request $request, MergeWorkouts $action): JsonResponse|Response
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $data = $request->validate([
            'workout_ids' => ['required', 'array', 'list', 'size:2'], 'workout_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'versions' => ['sometimes', 'array'], 'versions.*' => [Validation::integer(), 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'min:1', 'max:200'], 'notes' => ['sometimes', 'nullable', 'string', 'max:'.MergeWorkouts::MAX_NOTES],
            'delete_originals' => ['sometimes', 'boolean'],
            'client_id' => ValidateWorkoutDocument::clientId(),
        ], Validation::messages());
        /** @var User $user */
        $user = $request->user();
        $ids = array_map('strtolower', $data['workout_ids']);
        $versions = array_change_key_case($data['versions'] ?? []);
        $clientId = isset($data['client_id']) && $data['client_id'] !== '' ? $data['client_id'] : null;

        return $this->respond(function () use ($action, $user, $ids, $versions, $data, $clientId): JsonResponse {
            $result = $action->execute($user, [$ids[0], $ids[1]], $versions, $data['name'] ?? null,
                array_key_exists('notes', $data) ? $data['notes'] : null, (bool) ($data['delete_originals'] ?? false), $clientId);

            return response()->json(
                ['data' => $result['workout']->payload(), 'meta' => ['conflicts' => $result['conflicts'], 'deleted' => $result['deleted']]],
                $result['workout']->wasRecentlyCreated ? 201 : 200,
            );
        });
    }

    #[OA\Post(path: '/api/v1/zenith/workouts/cardio', operationId: 'zenithWorkoutsCardioStore', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithCardioCreate')), responses: [new OA\Response(response: 201, description: 'Cardio registrado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 200, description: 'Ya registrado con ese client_id; se devuelve sin cambios', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 422, description: 'Validación'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function cardioStore(Request $request, SaveCardioWorkout $action): JsonResponse|Response
    {
        $data = $this->validateCardio($request, false);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => $this->created($action->execute($user, $data)));
    }

    #[OA\Put(path: '/api/v1/zenith/workouts/{workout}/cardio', operationId: 'zenithWorkoutsCardioReplace', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'workout', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithCardioReplace')), responses: [new OA\Response(response: 200, description: 'Cardio corregido', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithWorkout')])), new OA\Response(response: 409, description: 'Tipo o versión incompatible', content: new OA\JsonContent(ref: '#/components/schemas/ZenithWorkoutConflict')), new OA\Response(response: 422, description: 'Validación'), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function cardioReplace(Request $request, string $workout, GetWorkout $get, SaveCardioWorkout $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $workout, $get, $action, $user): JsonResponse {
            $get->execute($user->id, $workout);

            return response()->json(['data' => $action->execute($user, $this->validateCardio($request, true), $workout)->payload()]);
        });
    }

    #[OA\Get(path: '/api/v1/zenith/workouts/deleted', operationId: 'zenithWorkoutsDeleted', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'since', in: 'query', required: true, description: 'Borradas desde ese instante (para completar updated_since)', schema: new OA\Schema(type: 'string', format: 'date-time')),
    ], responses: [new OA\Response(response: 200, description: 'Sesiones borradas, de la más antigua a la más reciente (máx. 1000)', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'), new OA\Property(property: 'client_id', type: 'string', nullable: true), new OA\Property(property: 'deleted_at', type: 'string', format: 'date-time'),
    ]))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Fecha no válida')])]
    public function deleted(Request $request, ListDeletedWorkouts $action): JsonResponse
    {
        $data = $request->validate(['since' => ValidateWorkoutDocument::timestamp(true)], Validation::messages());

        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data['since'])]);
    }

    #[OA\Delete(path: '/api/v1/zenith/workouts/{workout}', operationId: 'zenithWorkoutsDestroy', tags: ['Zenith entrenamientos'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'workout', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 204, description: 'Borrado y marcas recalculadas'), new OA\Response(response: 409, description: 'Sesión en curso'), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function destroy(Request $request, string $workout, DeleteWorkout $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($action, $user, $workout): Response {
            $action->execute($user, $workout);

            return response()->noContent();
        });
    }

    /** 201 si se creó; 200 con la sesión ya registrada si el client_id se repite. */
    private function created(Workout $workout): JsonResponse
    {
        return response()->json(['data' => $workout->payload()], $workout->wasRecentlyCreated ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function validateCardio(Request $request, bool $replacing): array
    {
        $rules = [
            'activity_type' => ['required', 'string', 'in:'.implode(',', array_keys(config('zenith.cardio_activities')))],
            'started_at' => ValidateWorkoutDocument::timestamp(true),
            'duration_seconds' => ['required', Validation::integer(), 'integer', 'min:1', 'max:'.min(172800, (int) config('zenith.max_workout_hours') * 3600)],
            'average_heart_rate' => ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:20', 'max:260'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'name' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
        foreach (['distance_meters', 'calories', 'steps'] as $field) {
            $rules[$field] = ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:0', 'max:2147483647'];
        }
        if ($replacing) {
            $rules['version'] = ['required', Validation::integer(), 'integer', 'min:1'];
        } else {
            $rules['client_id'] = ValidateWorkoutDocument::clientId();
            $rules['id'] = ClientKey::rule();
        }

        return $request->validate($rules, Validation::messages());
    }
}
