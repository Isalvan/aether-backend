<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\ResolveGoogleCallback;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Models\User;
use Throwable;

class GoogleAuthController
{
    #[OA\Get(
        path: '/api/v1/auth/google/redirect',
        operationId: 'authGoogleRedirect',
        tags: ['Auth'],
        summary: 'Iniciar acceso o vinculación con Google',
        description: 'Guarda la intención en sesión y redirige a Google con state y los scopes openid, email y profile. register exige invitación; link exige sesión válida. Sin configuración retorna google=error&code=not_configured; sin sesión para link, code=unauthenticated.',
        parameters: [
            new OA\Parameter(name: 'intent', in: 'query', description: 'Intención del flujo', schema: new OA\Schema(type: 'string', enum: ['login', 'register', 'link'], default: 'login')),
            new OA\Parameter(name: 'invitation_token', in: 'query', description: 'Obligatorio para register; se elimina de la sesión al terminar el callback', schema: new OA\Schema(type: 'string', minLength: 32, maxLength: 255)),
        ],
        responses: [
            new OA\Response(response: 302, description: 'Redirección a Google o a la URL de retorno configurada', headers: [new OA\Header(header: 'Location', description: 'Destino de la redirección', schema: new OA\Schema(type: 'string'))]),
            new OA\Response(response: 422, description: 'Intención o invitación ausente o con formato inválido', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function redirect(Request $request): RedirectResponse
    {
        $request->session()->forget(['google', 'state']);

        if (blank(config('services.google.client_id'))) {
            return $this->returnToFrontend('error', code: 'not_configured');
        }

        $data = $request->validate([
            'intent' => ['sometimes', 'required', 'string', 'in:login,register,link'],
            'invitation_token' => ['required_if:intent,register', 'nullable', 'string', 'min:32', 'max:255'],
        ]);
        $intent = $data['intent'] ?? 'login';
        $user = $intent === 'link' ? $this->currentUser($request) : null;

        if ($intent === 'link' && $user === null) {
            return $this->returnToFrontend('error', code: 'unauthenticated');
        }

        $request->session()->put('google.intent', $intent);
        if ($intent === 'register') {
            $request->session()->put('google.invitation_token', $data['invitation_token']);
        }
        if ($user !== null) {
            $request->session()->put('google.link_user_id', $user->id);
        }

        try {
            /** @var GoogleProvider $provider */
            $provider = Socialite::driver('google');

            return $provider->scopes(['openid', 'email', 'profile'])->redirect();
        } catch (Throwable $exception) {
            $request->session()->forget(['google', 'state']);

            return $this->returnToFrontend('error', code: 'provider_error');
        }
    }

    #[OA\Get(
        path: '/api/v1/auth/google/callback',
        operationId: 'authGoogleCallback',
        tags: ['Auth'],
        summary: 'Completar el flujo OAuth de Google',
        description: 'Socialite valida state mediante sesión. Siempre redirige a la URL configurada, sin correo, nombre ni sub. Éxito: google=ok y action=login|registered|linked. Error: google=error y code=unauthenticated|not_configured|not_allowed|email_not_verified|already_linked|provider_error. Nunca vincula por coincidencia de correo. Consume la invitación de registro de forma atómica y elimina el token de la sesión en todos los resultados.',
        parameters: [
            new OA\Parameter(name: 'state', in: 'query', description: 'Estado OAuth validado contra la sesión', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'code', in: 'query', description: 'Código de autorización de Google', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'error', in: 'query', description: 'Cancelación o error comunicado por Google', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 302, description: 'Retorno al frontend con el resultado del flujo', headers: [new OA\Header(header: 'Location', description: 'URL configurada con los parámetros del esquema GoogleAuthResult', schema: new OA\Schema(type: 'string'))]),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function callback(Request $request, ResolveGoogleCallback $resolveGoogleCallback): RedirectResponse
    {
        try {
            if (blank(config('services.google.client_id'))) {
                return $this->returnToFrontend('error', code: 'not_configured');
            }

            $intent = $request->session()->get('google.intent');
            if (! in_array($intent, ['login', 'register', 'link'], true) || $request->has('error')) {
                return $this->returnToFrontend('error', code: 'provider_error');
            }

            try {
                // No usar stateless: user() consume y valida el state almacenado en sesión.
                $profile = Socialite::driver('google')->user();
            } catch (Throwable $exception) {
                return $this->returnToFrontend('error', code: 'provider_error');
            }

            if (! $profile instanceof GoogleUser) {
                return $this->returnToFrontend('error', code: 'provider_error');
            }

            $currentUser = $intent === 'link' ? $this->currentUser($request) : null;
            if ($intent === 'link' && ($currentUser === null
                || $request->session()->get('google.link_user_id') !== $currentUser->id)) {
                return $this->returnToFrontend('error', code: 'unauthenticated');
            }

            $result = $resolveGoogleCallback->execute(
                $profile,
                $intent,
                $request->session()->get('google.invitation_token'),
                $currentUser,
                $request->session()->get('session_version'),
            );

            if ($result['action'] !== 'linked') {
                Auth::guard('web')->login($result['user']);
                $request->session()->regenerate();
                $request->session()->put('session_version', $result['user']->session_version);
            }

            return $this->returnToFrontend('ok', action: $result['action']);
        } catch (GoogleAuthException $exception) {
            return $this->returnToFrontend('error', code: $exception->errorCode);
        } finally {
            $request->session()->forget(['google', 'state']);
        }
    }

    private function currentUser(Request $request): ?User
    {
        $authenticatedUser = Auth::guard('web')->user();
        $user = $authenticatedUser === null ? null : User::find($authenticatedUser->getAuthIdentifier());

        if ($user === null || ! $user->isActive()
            || $request->session()->get('session_version') !== $user->session_version) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return null;
        }

        return $user;
    }

    private function returnToFrontend(string $google, ?string $action = null, ?string $code = null): RedirectResponse
    {
        $url = (string) config('platform.auth.google_return_url');
        $fragmentPosition = strpos($url, '#');
        $fragment = $fragmentPosition === false ? '' : substr($url, $fragmentPosition);
        $url = $fragmentPosition === false ? $url : substr($url, 0, $fragmentPosition);
        $queryPosition = strpos($url, '?');
        $base = $queryPosition === false ? $url : substr($url, 0, $queryPosition);
        $query = $queryPosition === false ? '' : substr($url, $queryPosition + 1);
        parse_str($query, $parameters);
        unset($parameters['google'], $parameters['action'], $parameters['code']);
        $parameters['google'] = $google;
        if ($action !== null) {
            $parameters['action'] = $action;
        }
        if ($code !== null) {
            $parameters['code'] = $code;
        }

        return redirect()->away($base.'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986).$fragment);
    }
}
