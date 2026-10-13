<?php

namespace Zenith\Achievements\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Achievements\Actions\GetAchievements;
use Zenith\Achievements\Actions\SyncAchievements;

#[OA\Tag(name: 'Zenith logros')]
class AchievementController
{
    #[OA\Get(path: '/api/v1/zenith/achievements', operationId: 'zenithAchievementsIndex', tags: ['Zenith logros'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Progreso derivado del historial y niveles concedidos; solo lectura', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievement'))])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function index(Request $request, GetAchievements $action): JsonResponse
    {
        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier())]);
    }

    #[OA\Post(path: '/api/v1/zenith/achievements/sync', operationId: 'zenithAchievementsSync', tags: ['Zenith logros'], security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Guarda niveles nuevos de forma idempotente; nunca revoca niveles', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievement')), new OA\Property(property: 'meta', type: 'object', properties: [new OA\Property(property: 'newly_unlocked', type: 'array', items: new OA\Items(ref: '#/components/schemas/ZenithAchievementUnlock'))])])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith')])]
    public function sync(Request $request, SyncAchievements $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($action->execute($user));
    }
}
