<?php

namespace Platform\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Platform\Identity\Actions\AcceptInvitation;
use Platform\Identity\Actions\ValidateInvitation;
use Platform\Identity\Enums\UserRole;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;

class AuthController
{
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

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->userPayload($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }

    /** @return array{id: string, name: string, email: string, status: string, role: string} */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status->value,
            'role' => $user->role->value,
        ];
    }
}
