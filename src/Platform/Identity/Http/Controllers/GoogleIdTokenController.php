<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\ConfirmGoogleReauthentication;
use Platform\Identity\Actions\ResolveGoogleCallback;
use Platform\Identity\Actions\VerifyGoogleIdToken;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Http\GoogleReauthentication;
use Platform\Identity\Models\User;

/**
 * Acceso con Google desde las apps nativas: reciben un ID token del sistema y lo envían aquí
 * en lugar de pasar por la redirección. Mismas reglas que el callback: nunca registra ni
 * vincula por coincidencia de correo, y la cuenta tiene que estar activa.
 */
class GoogleIdTokenController
{
    #[OA\Post(
        path: '/api/v1/auth/google/id-token',
        operationId: 'authGoogleIdToken',
        tags: ['Auth'],
        summary: 'Entrar o reautenticarse con un ID token de Google (apps nativas)',
        description: 'Comprueba el ID token con Google (firma, caducidad, emisor) y exige que su aud sea GOOGLE_CLIENT_ID o uno de GOOGLE_ID_TOKEN_AUDIENCES. intent=login inicia sesión en la cuenta con esa identidad de Google vinculada (rota la sesión). intent=reauth exige sesión y un token emitido hace como máximo cinco minutos y de un solo uso para reautenticación. Confirma la identidad vinculada y habilita una operación sensible para esa cuenta durante cinco minutos. Requiere cookies de sesión y CSRF.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['id_token'],
            properties: [
                new OA\Property(property: 'id_token', type: 'string', maxLength: 4096),
                new OA\Property(property: 'intent', type: 'string', enum: ['login', 'reauth'], default: 'login'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Acción completada', content: new OA\JsonContent(properties: [new OA\Property(property: 'action', type: 'string', enum: ['login', 'reauthenticated'])])),
            new OA\Response(response: 401, description: 'reauth sin sesión válida (code=unauthenticated)'),
            new OA\Response(response: 422, description: 'Token no válido o cuenta sin acceso (code=provider_error|email_not_verified|not_allowed|reauth_mismatch) o error de validación'),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 503, description: 'Google no está configurado (code=not_configured)'),
        ],
    )]
    public function __invoke(Request $request, VerifyGoogleIdToken $verify, ResolveGoogleCallback $resolve, ConfirmGoogleReauthentication $confirm): JsonResponse
    {
        $data = $request->validate([
            'id_token' => ['required', 'string', 'max:4096'],
            'intent' => ['sometimes', 'string', 'in:login,reauth'],
        ]);
        $intent = $data['intent'] ?? 'login';

        if (VerifyGoogleIdToken::audiences() === []) {
            return $this->error('not_configured', 503);
        }

        $currentUser = null;
        if ($intent === 'reauth') {
            $currentUser = $this->currentUser($request);
            if ($currentUser === null) {
                return $this->error('unauthenticated', 401);
            }
        }

        try {
            $profile = $verify->execute($data['id_token'], reauthenticate: $intent === 'reauth');
            if ($currentUser !== null) {
                $confirm->execute($profile, $currentUser);
                GoogleReauthentication::record($request->session(), $currentUser);

                return response()->json(['action' => 'reauthenticated']);
            }

            $result = $resolve->execute($profile, 'login', null, null, null);
        } catch (GoogleAuthException $exception) {
            return $this->error($exception->errorCode, 422);
        }

        Auth::guard('web')->login($result['user']);
        GoogleReauthentication::forget($request->session());
        $request->session()->regenerate();
        $request->session()->put('session_version', $result['user']->session_version);

        return response()->json(['action' => 'login']);
    }

    private function currentUser(Request $request): ?User
    {
        $authenticated = Auth::guard('web')->user();
        $user = $authenticated === null ? null : User::find($authenticated->getAuthIdentifier());

        return $user !== null && $user->isActive() && $request->session()->get('session_version') === $user->session_version ? $user : null;
    }

    private function error(string $code, int $status): JsonResponse
    {
        return response()->json(['message' => 'No se pudo completar el acceso con Google.', 'code' => $code], $status);
    }
}
