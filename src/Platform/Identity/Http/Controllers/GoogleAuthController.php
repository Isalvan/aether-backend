<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use OpenApi\Attributes as OA;
use Platform\Applications\CatalogFrontends;
use Platform\Identity\Actions\ConfirmGoogleReauthentication;
use Platform\Identity\Actions\ResolveGoogleCallback;
use Platform\Identity\Exceptions\GoogleAuthException;
use Platform\Identity\Http\GoogleReauthentication;
use Platform\Identity\Models\User;
use Throwable;

class GoogleAuthController
{
    /** Destino de vuelta de este flujo: la URL configurada o una de las permitidas pedida con `return`. */
    private ?string $returnUrl = null;

    #[OA\Post(
        path: '/api/v1/auth/google/invitation',
        operationId: 'authGoogleInvitation',
        tags: ['Auth'],
        summary: 'Guardar la invitación para registrarse con Google',
        description: 'Guarda el token del cuerpo en sesión para el siguiente registro y sobrescribe cualquier token anterior. No comprueba si la invitación existe: se valida en el callback contra el correo verificado de Google. Disponible también sin Google configurado. Requiere cookies de sesión y protección CSRF.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['invitation_token'],
            properties: [new OA\Property(property: 'invitation_token', type: 'string', minLength: 32, maxLength: 255)],
        )),
        responses: [
            new OA\Response(response: 204, description: 'Token guardado en sesión, sin comprobar la invitación'),
            new OA\Response(response: 419, description: 'Token CSRF ausente o inválido'),
            new OA\Response(response: 422, description: 'Token ausente o con formato inválido en el cuerpo', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function invitation(Request $request): Response
    {
        $data = Validator::make($request->isJson() ? $request->json()->all() : $request->request->all(), [
            'invitation_token' => ['required', 'string', 'min:32', 'max:255'],
        ], [
            'invitation_token.required' => 'El token de invitación es obligatorio en el cuerpo de la petición.',
            'invitation_token.string' => 'El token de invitación debe ser una cadena de texto.',
            'invitation_token.min' => 'El token de invitación debe tener al menos 32 caracteres.',
            'invitation_token.max' => 'El token de invitación no debe superar los 255 caracteres.',
        ])->validate();

        $request->session()->put('google.invitation_token', $data['invitation_token']);

        return response()->noContent();
    }

    #[OA\Get(
        path: '/api/v1/auth/google/redirect',
        operationId: 'authGoogleRedirect',
        tags: ['Auth'],
        summary: 'Iniciar acceso o vinculación con Google',
        description: 'Guarda la intención en sesión y redirige a Google con state y los scopes openid, email y profile. register exige un token guardado previamente mediante POST /api/v1/auth/google/invitation; sin él retorna google=error&code=not_allowed. invitation_token en la consulta se rechaza con 422. login, link y reauth descartan cualquier invitación guardada; link y reauth exigen sesión válida. reauth confirma que quien usa la sesión es el titular de su Google vinculado y habilita durante cinco minutos operaciones sensibles (quitar el PIN de Flowt sin conocerlo). return elige el destino de vuelta entre los permitidos: AETHER_GOOGLE_RETURN_URLS y la frontend_url de las aplicaciones del catálogo no desactivadas (la barra final no cuenta); uno no permitido se ignora. Sin configuración retorna google=error&code=not_configured; sin sesión para link o reauth, code=unauthenticated.',
        parameters: [
            new OA\Parameter(name: 'intent', in: 'query', description: 'Intención del flujo', schema: new OA\Schema(type: 'string', enum: ['login', 'register', 'link', 'reauth'], default: 'login')),
            new OA\Parameter(name: 'return', in: 'query', description: 'URL de vuelta: una de AETHER_GOOGLE_RETURN_URLS o la frontend_url de una aplicación del catálogo', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 302, description: 'Redirección a Google o a la URL de retorno configurada', headers: [new OA\Header(header: 'Location', description: 'Destino de la redirección', schema: new OA\Schema(type: 'string'))]),
            new OA\Response(response: 422, description: 'Intención inválida o token de invitación enviado en la consulta', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ],
    )]
    public function redirect(Request $request): RedirectResponse
    {
        $invitationToken = $request->session()->get('google.invitation_token');
        $request->session()->forget(['google', 'state']);
        $requested = $request->query('return');
        if (is_string($requested) && self::isAllowedReturnUrl($requested)) {
            $this->returnUrl = $requested;
            $request->session()->put('google.return_url', $requested);
        }

        if (blank(config('services.google.client_id'))) {
            return $this->returnToFrontend('error', code: 'not_configured');
        }

        if ($request->query->has('invitation_token')) {
            throw ValidationException::withMessages([
                'invitation_token' => 'El token de invitación debe enviarse en el cuerpo de POST /api/v1/auth/google/invitation.',
            ]);
        }

        $data = $request->validate([
            'intent' => ['sometimes', 'required', 'string', 'in:login,register,link,reauth'],
        ]);
        $intent = $data['intent'] ?? 'login';

        if ($intent === 'register' && $invitationToken === null) {
            return $this->returnToFrontend('error', code: 'not_allowed');
        }

        $needsSession = in_array($intent, ['link', 'reauth'], true);
        $user = $needsSession ? $this->currentUser($request) : null;

        if ($needsSession && $user === null) {
            return $this->returnToFrontend('error', code: 'unauthenticated');
        }

        $request->session()->put('google.intent', $intent);
        if ($intent === 'register') {
            $request->session()->put('google.invitation_token', $invitationToken);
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
        description: 'Socialite valida state mediante sesión. Siempre redirige a la URL configurada (o a la permitida pedida al iniciar), sin correo, nombre ni sub. Éxito: google=ok y action=login|registered|linked|reauthenticated. Error: google=error y code=unauthenticated|not_configured|not_allowed|email_not_verified|already_linked|reauth_mismatch|provider_error. Nunca vincula por coincidencia de correo. Consume la invitación de registro de forma atómica y elimina el token de la sesión en todos los resultados.',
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
    public function callback(Request $request, ResolveGoogleCallback $resolveGoogleCallback, ConfirmGoogleReauthentication $confirmReauthentication): RedirectResponse
    {
        $stored = $request->session()->get('google.return_url');
        $this->returnUrl = is_string($stored) && self::isAllowedReturnUrl($stored) ? $stored : null;
        try {
            if (blank(config('services.google.client_id'))) {
                return $this->returnToFrontend('error', code: 'not_configured');
            }

            $intent = $request->session()->get('google.intent');
            if (! in_array($intent, ['login', 'register', 'link', 'reauth'], true) || $request->has('error')) {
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

            $needsSession = in_array($intent, ['link', 'reauth'], true);
            $currentUser = $needsSession ? $this->currentUser($request) : null;
            if ($needsSession && ($currentUser === null
                || $request->session()->get('google.link_user_id') !== $currentUser->id)) {
                return $this->returnToFrontend('error', code: 'unauthenticated');
            }

            if ($intent === 'reauth') {
                $confirmReauthentication->execute($profile, $currentUser);
                GoogleReauthentication::record($request->session(), $currentUser);

                return $this->returnToFrontend('ok', action: 'reauthenticated');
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
                GoogleReauthentication::forget($request->session());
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

    /** @return list<string> */
    public static function allowedReturnUrls(): array
    {
        return array_values(array_filter(array_map('trim', (array) config('platform.auth.google_return_urls', [])), fn (string $url): bool => $url !== ''));
    }

    /**
     * Una URL de vuelta vale si es exactamente una de AETHER_GOOGLE_RETURN_URLS o la frontend_url de una
     * aplicación del catálogo no desactivada. La barra final no cuenta; un prefijo o un subcamino, sí.
     */
    public static function isAllowedReturnUrl(string $url): bool
    {
        $normalized = CatalogFrontends::normalize($url);
        foreach (self::allowedReturnUrls() as $allowed) {
            if ($url === $allowed || ($normalized !== null && $normalized === CatalogFrontends::normalize($allowed))) {
                return true;
            }
        }

        return $normalized !== null && in_array($normalized, CatalogFrontends::urls(), true);
    }

    private function returnToFrontend(string $google, ?string $action = null, ?string $code = null): RedirectResponse
    {
        $url = $this->returnUrl ?? (string) config('platform.auth.google_return_url');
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
