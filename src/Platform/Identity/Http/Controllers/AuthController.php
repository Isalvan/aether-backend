<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Platform\Identity\Actions\AcceptInvitation;
use Platform\Identity\Actions\ValidateInvitation;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Platform\Identity\Models\UserIdentity;

class AuthController
{
    #[OA\Post(
        path: '/api/v1/auth/register',
        summary: 'Registro de nuevo usuario mediante invitación',
        description: 'Crea una cuenta activa con rol user a partir de una invitación válida no expirada, consumiéndola de forma atómica e iniciando la sesión de primera parte.',
        operationId: 'authRegister',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            description: 'Datos del nuevo usuario y token de invitación',
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/RegisterRequest',
                example: [
                    'name' => 'Usuario Ejemplo',
                    'email' => 'correo@ejemplo.com',
                    'password' => 'contrasena-segura-12',
                    'invitation_token' => 'abcdef0123456789abcdef0123456789',
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Usuario registrado y sesión iniciada correctamente',
                content: new OA\JsonContent(ref: '#/components/schemas/AuthUserResponse')
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'CSRF token mismatch.']
                )
            ),
            new OA\Response(
                response: 422,
                description: 'Fallo de validación o invitación no válida',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido (rate limiting)',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'Too Many Attempts.']
                )
            ),
        ]
    )]
    public function register(Request $request, ValidateInvitation $validateInvitation, AcceptInvitation $acceptInvitation): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:255'],
            'invitation_token' => ['required', 'string', 'min:32', 'max:255'],
        ]);

        $email = strtolower(trim($data['email']));
        $invitation = $validateInvitation->execute($data['invitation_token'], $email);

        if (! $invitation) {
            throw ValidationException::withMessages([
                'invitation_token' => ['Los datos de invitación no son válidos.'],
            ]);
        }

        try {
            $user = DB::transaction(function () use ($data, $email, $acceptInvitation): User {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $email,
                    'password' => $data['password'],
                    'status' => UserStatus::ACTIVE,
                    'role' => UserRole::USER,
                ]);

                $acceptInvitation->execute($data['invitation_token'], $user);

                return $user;
            });
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'invitation_token' => ['Los datos de invitación no son válidos.'],
            ]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('session_version', $user->session_version);

        return response()->json(['user' => $this->userPayload($user)], 201);
    }

    #[OA\Post(
        path: '/api/v1/auth/login',
        summary: 'Inicio de sesión',
        description: 'Autentica a un usuario con cuenta activa mediante correo y contraseña. Rota la sesión web, actualiza last_login_at y establece la cookie de sesión.',
        operationId: 'authLogin',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            description: 'Credenciales del usuario',
            required: true,
            content: new OA\JsonContent(
                ref: '#/components/schemas/LoginRequest',
                example: [
                    'email' => 'correo@ejemplo.com',
                    'password' => 'contrasena-segura-12',
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Inicio de sesión correcto',
                content: new OA\JsonContent(ref: '#/components/schemas/AuthUserResponse')
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'CSRF token mismatch.']
                )
            ),
            new OA\Response(
                response: 422,
                description: 'Credenciales no válidas o cuenta no activa',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')
            ),
            new OA\Response(
                response: 429,
                description: 'Límite de peticiones excedido (rate limiting)',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'Too Many Attempts.']
                )
            ),
        ]
    )]
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $credentials['email'] = strtolower(trim($credentials['email']));
        $credentials['status'] = UserStatus::ACTIVE->value;

        if (! Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['Las credenciales no son válidas.'],
            ]);
        }

        $request->session()->regenerate();
        /** @var User $user */
        $user = Auth::guard('web')->user();
        $request->session()->put('session_version', $user->session_version);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return response()->json(['user' => $this->userPayload($user)]);
    }

    #[OA\Get(
        path: '/api/v1/auth/me',
        summary: 'Consultar identidad actual',
        description: 'Devuelve los datos del usuario correspondiente a la sesión de primera parte activa. Requiere cookie de sesión válida y que la cuenta permanezca activa.',
        operationId: 'authMe',
        tags: ['Auth'],
        security: [
            ['sessionCookie' => []],
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Identidad del usuario autenticado',
                content: new OA\JsonContent(ref: '#/components/schemas/AuthUserResponse')
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'Unauthenticated.']
                )
            ),
        ]
    )]
    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($request->user())]);
    }

    #[OA\Post(
        path: '/api/v1/auth/logout',
        summary: 'Cierre de sesión',
        description: 'Cierra la sesión web del usuario autenticado, invalida la sesión y regenera el token CSRF.',
        operationId: 'authLogout',
        tags: ['Auth'],
        security: [
            ['sessionCookie' => []],
        ],
        responses: [
            new OA\Response(
                response: 204,
                description: 'Sesión cerrada correctamente (sin contenido)'
            ),
            new OA\Response(
                response: 401,
                description: 'Sin sesión válida o cuenta no activa',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'Unauthenticated.']
                )
            ),
            new OA\Response(
                response: 419,
                description: 'Token CSRF no válido o ausente',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/MessageResponse',
                    example: ['message' => 'CSRF token mismatch.']
                )
            ),
        ]
    )]
    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }

    /** @return array{id: string, name: string, email: string, status: string, role: string, has_password: bool, google_linked: bool} */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status->value,
            'role' => $user->role->value,
            'has_password' => $user->password !== null,
            'google_linked' => $user->identities()->where('provider', UserIdentity::PROVIDER_GOOGLE)->exists(),
        ];
    }
}
