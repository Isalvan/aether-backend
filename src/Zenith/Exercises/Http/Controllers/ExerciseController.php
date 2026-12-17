<?php

namespace Zenith\Exercises\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Exercises\Actions\CreateExercise;
use Zenith\Exercises\Actions\DeleteExercise;
use Zenith\Exercises\Actions\GetExercise;
use Zenith\Exercises\Actions\ListExercises;
use Zenith\Exercises\Actions\UpdateExercise;
use Zenith\Exercises\Models\Exercise;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;
use Zenith\Shared\Support\ClientKey;

#[OA\Tag(name: 'Zenith ejercicios')]
class ExerciseController
{
    use HandlesZenithExceptions;

    #[OA\Get(path: '/api/v1/zenith/exercises', operationId: 'zenithExercisesIndex', tags: ['Zenith ejercicios'], security: [['sessionCookie' => []]], parameters: [
        new OA\Parameter(name: 'scope', in: 'query', schema: new OA\Schema(type: 'string', enum: ['all', 'system', 'custom'], default: 'all')),
        new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['active', 'archived', 'all'], default: 'active')),
        new OA\Parameter(name: 'muscle', in: 'query', schema: new OA\Schema(type: 'string', enum: Exercise::MUSCLES)),
        new OA\Parameter(name: 'equipment', in: 'query', schema: new OA\Schema(type: 'string', enum: Exercise::EQUIPMENT)),
        new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string', maxLength: 100)),
    ], responses: [new OA\Response(response: 200, description: 'Sistema y propios, ordenados por nombre normalizado e id', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithExercise'))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Filtros no válidos')])]
    public function index(Request $request, ListExercises $action): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['sometimes', 'string', 'in:all,system,custom'],
            'status' => ['sometimes', 'string', 'in:active,archived,all'],
            'muscle' => ['sometimes', 'string', 'in:'.implode(',', Exercise::MUSCLES)],
            'equipment' => ['sometimes', 'string', 'in:'.implode(',', Exercise::EQUIPMENT)],
            'search' => ['sometimes', 'string', 'max:100'],
        ], Validation::messages());

        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $data)->map(fn (Exercise $exercise) => $exercise->payload())->all()]);
    }

    #[OA\Post(path: '/api/v1/zenith/exercises', operationId: 'zenithExercisesStore', tags: ['Zenith ejercicios'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithExerciseCreate')), responses: [new OA\Response(response: 201, description: 'Ejercicio propio creado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithExercise')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Validación, duplicado o límite')])]
    public function store(Request $request, CreateExercise $action): JsonResponse|Response
    {
        $data = $this->validate($request, false);
        /** @var User $user */
        $user = $request->user();

        return $this->respond(fn () => response()->json(['data' => $action->execute($user, $data)->payload()], 201));
    }

    #[OA\Get(path: '/api/v1/zenith/exercises/{exercise}', operationId: 'zenithExercisesShow', tags: ['Zenith ejercicios'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'exercise', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Ejercicio', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithExercise')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 404, description: 'Ejercicio no encontrado')])]
    public function show(Request $request, string $exercise, GetExercise $action): JsonResponse|Response
    {
        return $this->respond(fn () => response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier(), $exercise)->payload()]));
    }

    #[OA\Patch(path: '/api/v1/zenith/exercises/{exercise}', operationId: 'zenithExercisesUpdate', tags: ['Zenith ejercicios'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'exercise', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithExerciseUpdate')), responses: [new OA\Response(response: 200, description: 'Actualizado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithExercise')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith o ejercicio del sistema'), new OA\Response(response: 404, description: 'No encontrado'), new OA\Response(response: 422, description: 'Validación o duplicado')])]
    public function update(Request $request, string $exercise, GetExercise $get, UpdateExercise $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $user, $exercise, $get, $action): JsonResponse {
            $model = $get->execute($user->id, $exercise);
            if ($model->owner_user_id === null) {
                // Resolve authorization before validating the submitted document.
                return response()->json(['message' => 'Los ejercicios del sistema no se pueden modificar.'], 403);
            }

            return response()->json(['data' => $action->execute($user, $exercise, $this->validate($request, true))->payload()]);
        });
    }

    #[OA\Delete(path: '/api/v1/zenith/exercises/{exercise}', operationId: 'zenithExercisesDestroy', tags: ['Zenith ejercicios'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'exercise', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 200, description: 'Archivado por estar usado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithExercise')])), new OA\Response(response: 204, description: 'Eliminado lógicamente'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith o ejercicio del sistema'), new OA\Response(response: 404, description: 'No encontrado')])]
    public function destroy(Request $request, string $exercise, DeleteExercise $action): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $exercise, $action): JsonResponse|Response {
            $model = $action->execute($user, $exercise);

            return $model === null ? response()->noContent() : response()->json(['data' => $model->payload()]);
        });
    }

    /** @return array<string, mixed> */
    private function validate(Request $request, bool $partial): array
    {
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $presence = $partial ? 'sometimes' : 'required';
        $rules = [
            'name' => [$presence, 'required', 'string', 'min:1', 'max:100', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && mb_strlen(Exercise::normalize($value), 'UTF-8') > Exercise::MAX_NORMALIZED_LENGTH) {
                    $fail('El nombre normalizado no puede superar '.Exercise::MAX_NORMALIZED_LENGTH.' caracteres.');
                }
            }],
            'muscle_code' => [$presence, 'required', 'string', 'in:'.implode(',', Exercise::MUSCLES)],
            'equipment_code' => [$presence, 'required', 'string', 'in:'.implode(',', Exercise::EQUIPMENT)],
        ];
        if ($partial) {
            $rules['is_active'] = ['sometimes', 'boolean'];
        } else {
            // Id generado en la app: el ejercicio propio tiene el mismo id en el dispositivo y en el backend.
            $rules['id'] = ClientKey::rule();
        }
        $data = $request->validate([...$rules, ...Validation::rest()], Validation::messages());
        if (array_key_exists('rest', $data)) {
            $data['rest'] = Validation::restValue($data['rest']);
        }

        return $data;
    }
}
