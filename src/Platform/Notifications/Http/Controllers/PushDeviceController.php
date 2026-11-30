<?php

namespace Platform\Notifications\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;
use Platform\Notifications\Models\PushDevice;

class PushDeviceController
{
    #[OA\Put(
        path: '/api/v1/account/push-devices',
        operationId: 'accountPushDeviceStore',
        tags: ['Notificaciones'],
        summary: 'Registrar este móvil para avisos push',
        description: 'Guarda (o renueva) el token FCM del móvil para la aplicación indicada. Un token que estaba en otra cuenta pasa a esta: es el mismo móvil con otra sesión.',
        security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['application', 'token'],
            properties: [
                new OA\Property(property: 'application', type: 'string', example: 'flowt'),
                new OA\Property(property: 'token', type: 'string', maxLength: 4096),
                new OA\Property(property: 'platform', type: 'string', enum: ['android', 'ios', 'web'], default: 'android'),
            ],
        )),
        responses: [new OA\Response(response: 204, description: 'Registrado'), new OA\Response(response: 422, description: 'Datos no válidos')],
    )]
    public function store(Request $request): Response
    {
        $data = $request->validate([
            'application' => ['required', 'string', Rule::in(Application::query()->pluck('key')->all())],
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'platform' => ['sometimes', 'string', 'in:android,ios,web'],
        ]);
        /** @var User $user */ $user = $request->user();

        PushDevice::query()->updateOrCreate(
            ['token_hash' => PushDevice::hashToken($data['token'])],
            ['user_id' => $user->id, 'application_key' => $data['application'], 'token' => $data['token'],
                'platform' => $data['platform'] ?? 'android', 'last_seen_at' => now()],
        );

        return response()->noContent();
    }

    #[OA\Delete(
        path: '/api/v1/account/push-devices',
        operationId: 'accountPushDeviceDestroy',
        tags: ['Notificaciones'],
        summary: 'Dejar de enviar avisos a este móvil',
        description: 'Borra el token de la cuenta (al cerrar sesión en el móvil). Idempotente.',
        security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['token'], properties: [new OA\Property(property: 'token', type: 'string')])),
        responses: [new OA\Response(response: 204, description: 'Borrado')],
    )]
    public function destroy(Request $request): Response
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);
        /** @var User $user */ $user = $request->user();
        PushDevice::query()->where('user_id', $user->id)->where('token_hash', PushDevice::hashToken($data['token']))->delete();

        return response()->noContent();
    }
}
