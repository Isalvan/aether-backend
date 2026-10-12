<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\UnlinkGoogleIdentity;
use Platform\Identity\Exceptions\LoginMethodRequiredException;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

class AccountIdentityController
{
    #[OA\Get(
        path: '/api/v1/account/identities',
        operationId: 'accountIdentities',
        tags: ['Cuenta'],
        summary: 'Listar las identidades de la cuenta propia',
        description: 'Devuelve únicamente las identidades del usuario autenticado; nunca expone provider_subject.',
        security: [['sessionCookie' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Identidades vinculadas', content: new OA\JsonContent(ref: '#/components/schemas/AccountIdentityListResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $user->identities()->orderBy('provider')->get()->map(fn (UserIdentity $identity): array => [
            'provider' => $identity->provider,
            'provider_email' => $identity->provider_email,
            'linked_at' => $identity->linked_at->toIso8601String(),
            'last_used_at' => $identity->last_used_at?->toIso8601String(),
        ])]);
    }

    #[OA\Delete(
        path: '/api/v1/account/identities/google',
        operationId: 'accountUnlinkGoogle',
        tags: ['Cuenta'],
        summary: 'Desvincular Google de la cuenta propia',
        description: 'Operación idempotente. Si hay una identidad vinculada, exige contraseña para conservar una forma de acceso. Límite sensible: 6 peticiones por minuto por cuenta.',
        security: [['sessionCookie' => []]],
        responses: [
            new OA\Response(response: 204, description: 'Identidad desvinculada o ya ausente'),
            new OA\Response(response: 401, description: 'Sin sesión válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'La cuenta no tiene contraseña', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse', example: ['message' => 'Establece una contraseña antes de desvincular Google.'])),
            new OA\Response(response: 419, description: 'Token CSRF inválido o ausente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function destroy(Request $request, UnlinkGoogleIdentity $unlinkGoogleIdentity): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $unlinkGoogleIdentity->execute($user);
        } catch (LoginMethodRequiredException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(null, 204);
    }
}
