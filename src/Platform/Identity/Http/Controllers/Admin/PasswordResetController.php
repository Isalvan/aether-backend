<?php

namespace Platform\Identity\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\IssuePasswordReset;
use Platform\Identity\Models\User;

class PasswordResetController
{
    #[OA\Post(
        path: '/api/v1/admin/users/{user}/password-reset',
        operationId: 'adminIssuePasswordReset',
        tags: ['Admin · Usuarios'],
        summary: 'Emitir un restablecimiento de contraseña',
        description: 'Requiere platform.admin y una cuenta objetivo activa. Devuelve el token una sola vez, guarda únicamente su hash y sustituye cualquier token anterior. La caducidad depende de platform.auth.password_reset_ttl_minutes. No envía correos ni notificaciones.',
        security: [['sessionCookie' => []]],
        parameters: [new OA\Parameter(name: 'user', in: 'path', required: true, description: 'UUID de la cuenta', schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 201, description: 'Token emitido y fecha de caducidad', content: new OA\JsonContent(ref: '#/components/schemas/PasswordResetIssuedResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Usuario inexistente o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 409, description: 'La cuenta no está activa o está eliminada', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'Token CSRF no válido o ausente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function store(Request $request, User $user, IssuePasswordReset $issuePasswordReset): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        try {
            $data = $issuePasswordReset->execute($user, $actor, $request->ip());
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json($data, 201);
    }
}
