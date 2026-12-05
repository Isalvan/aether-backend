<?php

namespace Flowt\Settings\Http\Controllers;

use Flowt\Settings\Actions\RemovePin;
use Flowt\Settings\Actions\SetPin;
use Flowt\Settings\Actions\UpdateSettings;
use Flowt\Settings\Actions\VerifyPin;
use Flowt\Settings\Exceptions\PinRejected;
use Flowt\Settings\Models\FlowtSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Platform\Identity\Http\Controllers\GoogleAuthController;
use Platform\Identity\Models\User;

#[OA\Tag(name: 'Flowt · Ajustes', description: 'Ajustes de Flowt y PIN de privacidad.')]
class SettingsController
{
    #[OA\Get(path: '/api/v1/flowt/settings', operationId: 'flowtSettingsShow', tags: ['Flowt · Ajustes'], summary: 'Consultar ajustes de Flowt', security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Ajustes'), new OA\Response(response: 401, description: 'Sin sesión')])]
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->values(FlowtSettings::forUser($user->id))]);
    }

    #[OA\Put(path: '/api/v1/flowt/settings', operationId: 'flowtSettingsUpdate', tags: ['Flowt · Ajustes'], summary: 'Actualizar ajustes de Flowt', security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Ajustes actualizados'), new OA\Response(response: 422, description: 'Datos no válidos')])]
    public function update(Request $request, UpdateSettings $action): JsonResponse
    {
        $allowed = ['base_currency', 'period_start', 'weekly_hours', 'small_purchase_threshold_minor', 'highlighted_figure'];
        if (array_intersect($allowed, array_keys($request->all())) === []) {
            throw ValidationException::withMessages(['settings' => ['Debe indicar al menos un ajuste.']]);
        }
        $data = $request->validate([
            'base_currency' => ['sometimes', 'required', 'string', 'in:'.implode(',', config('flowt.currencies'))],
            'period_start' => ['sometimes', 'required', function ($attribute, $value, $fail): void {
                if ($value !== 'payroll' && (! is_int($value) || $value < 1 || $value > 28)) {
                    $fail('El inicio debe ser payroll o un entero del 1 al 28.');
                }
            }],
            'weekly_hours' => ['sometimes', 'nullable', function ($attribute, $value, $fail): void {
                if ($value !== null && (! is_int($value) || $value < 1 || $value > 80)) {
                    $fail('Debe ser un entero entre 1 y 80 o null.');
                }
            }],
            'small_purchase_threshold_minor' => ['sometimes', 'required', function ($attribute, $value, $fail): void {
                if (! is_int($value) || $value < 100 || $value > 10000) {
                    $fail('Debe ser un entero entre 100 y 10000.');
                }
            }],
            'highlighted_figure' => ['sometimes', 'nullable', 'string', 'min:1', 'max:128', 'regex:/^[^\x00-\x1F\x7F]*$/u'],
        ]);
        /** @var User $user */ $user = $request->user();

        return response()->json(['data' => $this->values($action->execute($user, $data))]);
    }

    #[OA\Put(path: '/api/v1/flowt/settings/pin', operationId: 'flowtSettingsSetPin', tags: ['Flowt · Ajustes'], summary: 'Establecer o cambiar el PIN', security: [['sessionCookie' => []]], responses: [new OA\Response(response: 204, description: 'PIN guardado'), new OA\Response(response: 422, description: 'PIN incorrecto'), new OA\Response(response: 423, description: 'PIN bloqueado')])]
    public function setPin(Request $request, SetPin $action): JsonResponse
    {
        /** @var User $user */ $user = $request->user();
        $hasPin = FlowtSettings::forUser($user->id)->privacy_pin_hash !== null;
        $request->validate(['pin' => ['required', 'string', 'regex:/^[0-9]{4,8}$/'], 'current_pin' => [$hasPin ? 'required' : 'sometimes', 'string', 'regex:/^[0-9]{4,8}$/']]);
        try {
            $action->execute($user, $request->string('pin')->toString(), $request->input('current_pin'), $request->ip());
        } catch (PinRejected $e) {
            return $this->pinError($e);
        }

        return response()->json([], 204);
    }

    #[OA\Delete(path: '/api/v1/flowt/settings/pin', operationId: 'flowtSettingsRemovePin', tags: ['Flowt · Ajustes'], summary: 'Eliminar el PIN', description: 'Pide current_pin, salvo en los cinco minutos siguientes a volver a entrar con Google (GET /api/v1/auth/google/redirect?intent=reauth); esa confirmación sirve una sola vez.', security: [['sessionCookie' => []]], responses: [new OA\Response(response: 204, description: 'PIN eliminado'), new OA\Response(response: 422, description: 'PIN incorrecto'), new OA\Response(response: 423, description: 'PIN bloqueado')])]
    public function removePin(Request $request, RemovePin $action): JsonResponse
    {
        $request->validate(['current_pin' => ['nullable', 'string', 'regex:/^[0-9]{4,8}$/']]);
        /** @var User $user */ $user = $request->user();
        $pin = $request->filled('current_pin') ? $request->string('current_pin')->toString() : null;
        if ($pin === null && ! GoogleAuthController::consumeRecentReauthentication($request)) {
            return response()->json(['message' => 'Los datos no son válidos.', 'errors' => ['current_pin' => ['Introduce el PIN actual o vuelve a entrar con Google.']]], 422);
        }
        try {
            $action->execute($user, $pin, $request->ip());
        } catch (PinRejected $e) {
            return $this->pinError($e);
        }

        return response()->json([], 204);
    }

    #[OA\Post(path: '/api/v1/flowt/settings/pin/verify', operationId: 'flowtSettingsVerifyPin', tags: ['Flowt · Ajustes'], summary: 'Verificar el PIN', security: [['sessionCookie' => []]], responses: [new OA\Response(response: 200, description: 'Resultado de verificación'), new OA\Response(response: 409, description: 'No hay PIN configurado'), new OA\Response(response: 422, description: 'PIN incorrecto'), new OA\Response(response: 423, description: 'PIN bloqueado')])]
    public function verifyPin(Request $request, VerifyPin $action): JsonResponse
    {
        $request->validate(['pin' => ['required', 'string', 'regex:/^[0-9]{4,8}$/']]);
        /** @var User $user */ $user = $request->user();
        try {
            $action->execute($user, $request->string('pin')->toString(), $request->ip());
        } catch (PinRejected $e) {
            return $this->pinError($e);
        }

        return response()->json(['data' => ['valid' => true]]);
    }

    private function pinError(PinRejected $error): JsonResponse
    {
        if ($error->status === 422) {
            return response()->json(['message' => 'Los datos no son válidos.', 'errors' => ['pin' => ['El PIN no es correcto.']]], 422);
        }

        return response()->json(['message' => $error->getMessage()], $error->status);
    }

    private function values(FlowtSettings $settings): array
    {
        return ['base_currency' => $settings->base_currency, 'period_start' => ctype_digit((string) $settings->period_start) ? (int) $settings->period_start : $settings->period_start, 'weekly_hours' => $settings->weekly_hours, 'small_purchase_threshold_minor' => $settings->small_purchase_threshold_minor, 'highlighted_figure' => $settings->highlighted_figure, 'has_pin' => $settings->privacy_pin_hash !== null, 'pin_locked_until' => $settings->pin_locked_until?->toISOString()];
    }
}
