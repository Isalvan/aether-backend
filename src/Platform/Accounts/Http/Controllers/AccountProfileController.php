<?php

namespace Platform\Accounts\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Accounts\Actions\UpdateProfile;
use Platform\Identity\Models\User;

class AccountProfileController
{
    #[OA\Get(path: '/api/v1/account/profile', operationId: 'accountProfileShow', tags: ['Cuenta'], summary: 'Consultar perfil de la cuenta', security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 200, description: 'Perfil de la cuenta', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', ref: '#/components/schemas/AccountProfile')])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
    ])]
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->profile($user)]);
    }

    #[OA\Patch(path: '/api/v1/account/profile', operationId: 'accountProfileUpdate', tags: ['Cuenta'], summary: 'Actualizar perfil de la cuenta', security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 120)])), responses: [
        new OA\Response(response: 200, description: 'Perfil actualizado', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', ref: '#/components/schemas/AccountProfile')])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 422, description: 'Datos no válidos'),
    ])]
    public function update(Request $request, UpdateProfile $updateProfile): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[^\p{Cc}]+$/u', function (string $attribute, mixed $value, \Closure $fail): void {
                $trimmed = is_string($value) ? trim($value) : '';
                if ($trimmed === '') {
                    $fail('El nombre es obligatorio.');
                } elseif (mb_strlen($trimmed) > 120) {
                    $fail('El nombre no puede superar los 120 caracteres.');
                }
            }],
        ], [
            'name.required' => 'El nombre es obligatorio.',
            'name.string' => 'El nombre debe ser texto.',
            'name.regex' => 'El nombre no puede contener caracteres de control.',
        ]);
        $name = trim($data['name']);
        /** @var User $user */
        $user = $request->user();
        $updated = $updateProfile->execute($user, $name, $request->ip());

        return response()->json(['data' => $this->profile($updated)]);
    }

    /** @return array{id: string, name: string, email: string, avatar_url: ?string, created_at: ?string} */
    private function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => $user->avatar_url,
            'created_at' => $user->created_at?->toISOString(),
        ];
    }
}
