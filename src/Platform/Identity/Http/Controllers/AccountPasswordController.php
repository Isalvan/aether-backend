<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\ChangePassword;
use Platform\Identity\Actions\RevokeOtherSessions;
use Platform\Identity\Models\User;

class AccountPasswordController
{
    #[OA\Put(
        path: '/api/v1/account/password',
        operationId: 'accountChangePassword',
        tags: ['Cuenta'],
        summary: 'Cambiar o establecer la contraseña',
        description: 'Exige la contraseña actual si ya existe. La nueva debe ser distinta. Invalida las demás sesiones y conserva la actual, rotando su identificador. Límite sensible compartido: 6 peticiones por minuto por cuenta.',
        security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ChangePasswordRequest')),
        responses: [
            new OA\Response(response: 204, description: 'Contraseña guardada; solo se conserva la sesión actual'),
            new OA\Response(response: 401, description: 'Sin sesión válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'Token CSRF no válido o ausente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Contraseña actual incorrecta, nueva igual a la actual o datos no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function update(Request $request, ChangePassword $changePassword): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['nullable', 'string'],
            'password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $account = $changePassword->execute($user, $data['password'], $data['current_password'] ?? null, $request->ip());
        // Sanctum guarda de nuevo password_hash_web al salir; actualizar también su usuario en memoria.
        $user->setRawAttributes($account->getAttributes(), true);
        $request->session()->put('session_version', $account->session_version);
        $request->session()->regenerate();

        return response()->json(null, 204);
    }

    #[OA\Post(
        path: '/api/v1/account/sessions/revoke-others',
        operationId: 'accountRevokeOtherSessions',
        tags: ['Cuenta'],
        summary: 'Cerrar las demás sesiones',
        description: 'Invalida las sesiones anteriores y conserva la actual, rotando su identificador. No cambia la contraseña. Límite sensible compartido: 6 peticiones por minuto por cuenta.',
        security: [['sessionCookie' => []]],
        responses: [
            new OA\Response(response: 204, description: 'Solo se conserva la sesión actual'),
            new OA\Response(response: 401, description: 'Sin sesión válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'Token CSRF no válido o ausente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function revokeOthers(Request $request, RevokeOtherSessions $revokeOtherSessions): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $account = $revokeOtherSessions->execute($user, $request->ip());
        $request->session()->put('session_version', $account->session_version);
        $request->session()->regenerate();

        return response()->json(null, 204);
    }
}
