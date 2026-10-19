<?php

namespace Automation\Penalties\Http\Controllers;

use Automation\Penalties\Actions\UpdatePenaltyRule;
use Automation\Penalties\Exceptions\InvalidPenaltyRule;
use Automation\Penalties\Models\PenaltyRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

#[OA\Tag(name: 'Automation · Multas', description: 'Regla e historial de multas de Zenith de la cuenta autenticada.')]
class PenaltyRuleController
{
    #[OA\Get(
        path: '/api/v1/automation/penalty-rule', operationId: 'automationPenaltyRuleShow', tags: ['Automation · Multas'],
        summary: 'Consultar la regla propia, desactivada por defecto', security: [['sessionCookie' => []]],
        responses: [new OA\Response(response: 200, description: 'Regla efectiva', content: new OA\JsonContent(ref: '#/components/schemas/AutomationPenaltyRuleResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 429, description: 'Demasiadas solicitudes')]
    )]
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->values(PenaltyRule::forUser((string) $request->user()->getAuthIdentifier()))]);
    }

    #[OA\Put(
        path: '/api/v1/automation/penalty-rule', operationId: 'automationPenaltyRuleUpdate', tags: ['Automation · Multas'],
        summary: 'Configurar la regla propia de multas',
        description: 'Actualización parcial. Activar exige dos carteras propias, activas, distintas y de la divisa indicada. Cada activación fija como límite el lunes de su semana local. Las unidades omitidas nunca se cobran después.',
        security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AutomationPenaltyRuleInput')),
        responses: [new OA\Response(response: 200, description: 'Regla actualizada', content: new OA\JsonContent(ref: '#/components/schemas/AutomationPenaltyRuleResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 422, description: 'Datos o carteras no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')), new OA\Response(response: 429, description: 'Demasiadas solicitudes')]
    )]
    public function update(Request $request, UpdatePenaltyRule $update): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'required', 'boolean'],
            'amount_minor' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000'],
            'currency' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'source_wallet_id' => ['sometimes', 'nullable', 'uuid'],
            'target_wallet_id' => ['sometimes', 'nullable', 'uuid'],
        ], [
            'enabled.boolean' => 'La activación debe ser un booleano.',
            'amount_minor.integer' => 'El importe debe ser un entero de unidades menores.',
            'amount_minor.min' => 'El importe mínimo es 1.', 'amount_minor.max' => 'El importe máximo es 100000.',
            'currency.regex' => 'La divisa debe tener tres letras mayúsculas.',
            'source_wallet_id.uuid' => 'La cartera de origen debe tener un UUID válido.',
            'target_wallet_id.uuid' => 'La cartera de destino debe tener un UUID válido.',
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['rule' => ['Debe indicar al menos un ajuste.']]);
        }
        /** @var User $user */
        $user = $request->user();
        try {
            $rule = $update->execute($user, $data);
        } catch (InvalidPenaltyRule $exception) {
            throw ValidationException::withMessages($exception->errors);
        }

        return response()->json(['data' => $this->values($rule)]);
    }

    /** @return array<string, mixed> */
    private function values(PenaltyRule $rule): array
    {
        return ['enabled' => $rule->enabled, 'amount_minor' => $rule->amount_minor, 'currency' => $rule->currency,
            'source_wallet_id' => $rule->source_wallet_id, 'target_wallet_id' => $rule->target_wallet_id,
            'activated_at' => $rule->activated_at?->toISOString(), 'activation_week_start' => $rule->activation_week_start?->toDateString()];
    }
}
