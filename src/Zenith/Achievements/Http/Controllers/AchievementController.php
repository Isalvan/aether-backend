<?php

namespace Zenith\Achievements\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Achievements\Actions\GetAchievements;
use Zenith\Achievements\Actions\SeenAchievements;
use Zenith\Achievements\Actions\SyncAchievements;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith logros')]
class AchievementController
{
    #[OA\Get(path: '/api/v1/zenith/achievements', operationId: 'zenithAchievementsIndex', tags: ['Zenith logros'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Los 33 logros de la aplicación calculados desde el historial, el árbol de habilidades y los niveles guardados; solo lectura', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievement')), new OA\Property(property: 'meta', ref: '#/components/schemas/ZenithAchievementsMeta')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function index(Request $request, GetAchievements $action): JsonResponse
    {
        return response()->json($action->execute((string) $request->user()->getAuthIdentifier()));
    }

    #[OA\Post(path: '/api/v1/zenith/achievements/sync', operationId: 'zenithAchievementsSync', tags: ['Zenith logros'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Guarda niveles nuevos de forma idempotente; nunca revoca niveles', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievement')), new OA\Property(property: 'meta', ref: '#/components/schemas/ZenithAchievementsMeta')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function sync(Request $request, SyncAchievements $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($action->execute($user));
    }

    #[OA\Get(path: '/api/v1/zenith/achievements/seen', operationId: 'zenithAchievementsSeenShow', tags: ['Zenith logros'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Nivel ya celebrado de cada logro; seen es null si la aplicación aún no lo ha inicializado', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithAchievementsSeen')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function seen(Request $request, SeenAchievements $action): JsonResponse
    {
        $seen = $action->get((string) $request->user()->getAuthIdentifier());

        return response()->json(['data' => ['seen' => $seen === null ? null : (object) $seen]]);
    }

    #[OA\Put(path: '/api/v1/zenith/achievements/seen', operationId: 'zenithAchievementsSeenReplace', tags: ['Zenith logros'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['seen'], properties: [new OA\Property(property: 'seen', ref: '#/components/schemas/ZenithAchievementsSeenMap')])), responses: [new OA\Response(response: 200, description: 'Mapa sustituido entero', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithAchievementsSeen')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Validación', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse'))])]
    public function saveSeen(Request $request, SeenAchievements $action): JsonResponse
    {
        $request->validate(['seen' => ['present', 'array', 'max:'.SeenAchievements::MAX_ENTRIES, function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                $fail('Debe ser un objeto con el nivel visto de cada logro.');

                return;
            }
            foreach ($value as $code => $level) {
                if (! is_string($code) || preg_match('/^[a-z0-9_-]{1,100}$/D', $code) !== 1 || ! is_int($level) || $level < 1 || $level > 1000) {
                    $fail('Cada logro necesita un código válido y un nivel entero entre 1 y 1000.');

                    return;
                }
            }
        }]], Validation::messages());
        /** @var User $user */
        $user = $request->user();
        /** @var array<string, int> $seen */
        $seen = $request->input('seen');

        return response()->json(['data' => ['seen' => (object) $action->put($user, $seen)]]);
    }
}
