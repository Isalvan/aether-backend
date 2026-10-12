<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\CompletePasswordReset;
use Platform\Identity\Rules\NoNullByte;

class PasswordResetController
{
    #[OA\Post(
        path: '/api/v1/auth/password/reset',
        operationId: 'authCompletePasswordReset',
        tags: ['Auth'],
        summary: 'Restablecer la contraseña con un token administrativo',
        description: 'No exige sesión ni inicia una. Consume el token de un solo uso, cambia la contraseña e invalida todas las sesiones. La caducidad depende de platform.auth.password_reset_ttl_minutes. Token inválido, caducado o usado, correo inexistente y cuenta no activa producen el mismo error en token. Límite: 10 peticiones por minuto por IP.',
        security: [],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CompletePasswordResetRequest')),
        responses: [
            new OA\Response(response: 204, description: 'Contraseña restablecida sin iniciar sesión'),
            new OA\Response(response: 419, description: 'Token CSRF no válido o ausente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos no válidos o restablecimiento rechazado sin revelar el motivo', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function store(Request $request, CompletePasswordReset $completePasswordReset): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:255', new NoNullByte, 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ]);

        $completePasswordReset->execute($data['email'], $data['token'], $data['password'], $request->ip());

        return response()->json(null, 204);
    }
}
