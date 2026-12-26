<?php

namespace Zenith\Settings\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Accounts\Models\UserPreference;
use Platform\Identity\Models\User;
use Zenith\Achievements\Catalog;
use Zenith\Settings\Actions\GetSettings;
use Zenith\Settings\Actions\UpdateSettings;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith ajustes')]
class SettingsController
{
    #[OA\Get(path: '/api/v1/zenith/settings', operationId: 'zenithSettingsShow', tags: ['Zenith ajustes'], security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 200, description: 'Ajustes efectivos; no crea una fila', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithSettings')])),
        new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'),
    ])]
    public function show(Request $request, GetSettings $action): JsonResponse
    {
        return response()->json(['data' => $action->execute((string) $request->user()->getAuthIdentifier())->payload()]);
    }

    #[OA\Put(path: '/api/v1/zenith/settings', operationId: 'zenithSettingsUpdate', tags: ['Zenith ajustes'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithSettings')), responses: [
        new OA\Response(response: 200, description: 'Actualización parcial', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithSettings')])),
        new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Validación', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
    ])]
    public function update(Request $request, UpdateSettings $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $today = now(UserPreference::forUser($user->id)->timezone)->toDateString();
        $rules = [
            'weight_unit' => ['sometimes', 'string', 'in:kg,lb'],
            'distance_unit' => ['sometimes', 'string', 'in:km,mi'],
            'height_cm' => ['sometimes', 'nullable', Validation::number(1, 0, 300, true)],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:'.$today],
            'target_weight_kg' => ['sometimes', 'nullable', Validation::number(2, 0, 1000, true)],
            'goal' => ['sometimes', 'nullable', 'string', 'max:200'],
            'injuries' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'effort_scale' => ['sometimes', 'string', 'in:rpe,rir'],
            'internal_reminders_enabled' => ['sometimes', 'boolean'],
            'rest_push_enabled' => ['sometimes', 'boolean'],
            'theme' => ['sometimes', 'nullable', 'string', Rule::in(array_column(Catalog::themes(), 'id'))],
            'title' => ['sometimes', 'nullable', 'string', 'max:60'],
            'reminder_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'creatine_enabled' => ['sometimes', 'boolean'],
            'creatine_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'creatine_last_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'creatine_periods' => ['sometimes', 'nullable', 'array', 'list', 'max:200'],
            'creatine_periods.*' => ['array:from,to'],
            'creatine_periods.*.from' => ['required', 'date_format:Y-m-d'],
            'creatine_periods.*.to' => ['present', 'nullable', 'date_format:Y-m-d'],
        ];
        // Favoritos de la biblioteca (ids de la app) y configuraciones guardadas del constructor de informes.
        $rules['favorite_exercises'] = ['sometimes', 'nullable', 'array', 'list', 'max:500'];
        $rules['favorite_exercises.*'] = ['string', 'min:1', 'max:100', 'distinct:strict'];
        $rules['report_configs'] = ['sometimes', 'nullable', 'array', 'list', 'max:50', static function (string $attribute, mixed $value, Closure $fail): void {
            if (strlen((string) json_encode($value)) > 200_000) {
                $fail('Las configuraciones de informes no pueden ocupar más de 200 KB.');
            }
        }];
        $rules['report_configs.*'] = ['array'];
        foreach (['available_days', 'reminder_days'] as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'array', 'list', 'max:7'];
            $rules[$field.'.*'] = [Validation::integer(), 'integer', 'min:0', 'max:6', 'distinct:strict'];
        }
        $data = $request->validate($rules, Validation::messages());

        return response()->json(['data' => $action->execute($user, $data)->payload()]);
    }
}
