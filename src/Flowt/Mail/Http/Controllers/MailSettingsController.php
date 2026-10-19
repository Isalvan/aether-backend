<?php

namespace Flowt\Mail\Http\Controllers;

use Flowt\Mail\Actions\UpdateMailSettings;
use Flowt\Mail\Http\MailResource;
use Flowt\Mail\Models\MailConnection;
use Flowt\Mail\Models\MailSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

#[OA\Tag(name: 'Flowt · Correos', description: 'Gmail de solo lectura, extracción y revisión de avisos bancarios propios')]
class MailSettingsController
{
    #[OA\Get(
        path: '/api/v1/flowt/mail/settings', operationId: 'flowtMailSettingsShow', summary: 'Consultar ajustes propios sin revelar claves ni tokens',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        responses: [new OA\Response(response: 200, description: 'Ajustes y conexión', content: new OA\JsonContent(ref: '#/components/schemas/FlowtMailSettingsResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')],
    )]
    public function show(Request $request): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();

        return response()->json([
            'data' => MailResource::settings(MailSettings::forUser($userId)),
            'connection' => MailResource::connection(MailConnection::query()->where('user_id', $userId)->first()),
        ])->header('Cache-Control', 'no-store');
    }

    #[OA\Put(
        path: '/api/v1/flowt/mail/settings', operationId: 'flowtMailSettingsUpdate', summary: 'Guardar ajustes propios; omitir la clave la conserva, null la elimina',
        description: 'La confianza alta empieza en 90. El umbral puede restringirla más; el respaldo siempre requiere revisión. Remitentes: direcciones exactas, sin consultas Gmail. Clave cifrada, nunca devuelta.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtMailSettingsInput')),
        responses: [new OA\Response(response: 200, description: 'Ajustes guardados', content: new OA\JsonContent(ref: '#/components/schemas/FlowtMailSettingsData')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 422, description: 'Ajustes inválidos')],
    )]
    public function update(Request $request, UpdateMailSettings $update): JsonResponse
    {
        $rules = [
            'gemini_api_key' => ['sometimes', 'nullable', 'string', 'min:1', 'max:500', 'not_regex:/\s/u'],
            'model' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^gemini-[a-zA-Z0-9._-]+$/D'],
            'senders' => ['sometimes', 'present', 'array', 'list', 'max:100'],
            'senders.*' => ['required', 'string', 'email:rfc', 'max:254', 'regex:/^[a-zA-Z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[a-zA-Z0-9.-]+$/D', 'distinct:ignore_case'],
            'retention_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:3650'],
            'confidence_threshold' => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            'enabled' => ['sometimes', 'required', 'boolean'],
        ];
        foreach (array_keys($request->all()) as $key) {
            if (! array_key_exists($key, $rules)) {
                $rules[str_replace('.', '\\.', $key)] = ['missing'];
            }
        }
        $data = $request->validate($rules);
        if ($data === []) {
            throw ValidationException::withMessages(['settings' => 'Indica al menos un ajuste.']);
        }

        return response()->json(['data' => MailResource::settings($update->execute((string) $request->user()->getAuthIdentifier(), $data))])->header('Cache-Control', 'no-store');
    }
}
