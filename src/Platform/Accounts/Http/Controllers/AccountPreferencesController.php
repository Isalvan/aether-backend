<?php

namespace Platform\Accounts\Http\Controllers;

use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Platform\Accounts\Actions\UpdatePreferences;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;

class AccountPreferencesController
{
    #[OA\Get(path: '/api/v1/account/preferences', operationId: 'accountPreferencesShow', tags: ['Cuenta'], summary: 'Consultar preferencias de la cuenta', security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 200, description: 'Preferencias de la cuenta', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', ref: '#/components/schemas/AccountPreferences')])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
    ])]
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->values(UserPreference::forUser($user->id))]);
    }

    #[OA\Put(path: '/api/v1/account/preferences', operationId: 'accountPreferencesUpdate', tags: ['Cuenta'], summary: 'Actualizar preferencias de la cuenta', security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'locale', type: 'string'), new OA\Property(property: 'timezone', type: 'string'), new OA\Property(property: 'theme', type: 'string')])), responses: [
        new OA\Response(response: 200, description: 'Preferencias actualizadas', content: new OA\JsonContent(type: 'object', properties: [new OA\Property(property: 'data', ref: '#/components/schemas/AccountPreferences')])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 422, description: 'Datos no válidos'),
    ])]
    public function update(Request $request, UpdatePreferences $updatePreferences): JsonResponse
    {
        $rules = [
            'locale' => ['sometimes', 'string', 'in:'.implode(',', (array) config('platform.accounts.locales'))],
            'timezone' => ['sometimes', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! in_array($value, DateTimeZone::listIdentifiers(), true)) {
                    $fail('La zona horaria debe ser un identificador IANA válido.');
                }
            }],
            'theme' => ['sometimes', 'string', 'in:system,light,dark'],
        ];
        $messages = [
            'locale.string' => 'El idioma debe ser texto.', 'locale.in' => 'El idioma seleccionado no está admitido.',
            'timezone.string' => 'La zona horaria debe ser texto.',
            'theme.string' => 'El tema debe ser texto.', 'theme.in' => 'El tema seleccionado no es válido.',
        ];
        if (array_intersect(['locale', 'timezone', 'theme'], array_keys($request->all())) === []) {
            throw ValidationException::withMessages(['preferences' => ['Debe indicar al menos una preferencia.']]);
        }
        $data = $request->validate($rules, $messages);

        /** @var User $user */
        $user = $request->user();
        /** @var array{locale?: string, timezone?: string, theme?: string} $data */
        $preference = $updatePreferences->execute($user, $data);

        return response()->json(['data' => $this->values($preference)]);
    }

    /** @return array{locale: string, timezone: string, theme: string} */
    private function values(UserPreference $preference): array
    {
        return ['locale' => $preference->locale, 'timezone' => $preference->timezone, 'theme' => $preference->theme];
    }
}
