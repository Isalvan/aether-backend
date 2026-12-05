<?php

namespace Zenith\Push\Http\Controllers;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;
use Zenith\Push\Actions\PushSubscriptions;
use Zenith\Push\Actions\RestAlarms;
use Zenith\Push\Actions\SendToDevices;
use Zenith\Push\Models\PushSubscription;
use Zenith\Push\WebPush;
use Zenith\Shared\Exceptions\ZenithException;
use Zenith\Shared\Http\HandlesZenithExceptions;
use Zenith\Shared\Http\Validation;

#[OA\Tag(name: 'Zenith push')]
class PushController
{
    use HandlesZenithExceptions;

    public const TEST_PAYLOAD = ['title' => 'Prueba de Zenith', 'body' => 'Las notificaciones funcionan.', 'url' => '/', 'tag' => 'zenith-test'];

    #[OA\Get(path: '/api/v1/zenith/push/config', operationId: 'zenithPushConfig', tags: ['Zenith push'], security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 200, description: 'Clave pública VAPID para PushManager.subscribe y si el servidor puede enviar', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'object', properties: [
            new OA\Property(property: 'enabled', type: 'boolean'), new OA\Property(property: 'vapid_public_key', type: 'string', nullable: true),
            new OA\Property(property: 'devices_count', type: 'integer'),
        ])])),
        new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'),
    ])]
    public function config(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => WebPush::configured(),
            'vapid_public_key' => WebPush::configured() ? (string) config('zenith.push.vapid_public_key') : null,
            'devices_count' => PushSubscription::query()->where('user_id', (string) $request->user()->getAuthIdentifier())->count(),
        ]]);
    }

    #[OA\Put(path: '/api/v1/zenith/push/subscriptions', operationId: 'zenithPushSubscribe', tags: ['Zenith push'], security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ZenithPushSubscriptionInput')), responses: [
            new OA\Response(response: 200, description: 'Dispositivo dado de alta o renovado (las claves no se devuelven)', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPushSubscription')])),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'),
            new OA\Response(response: 422, description: 'Validación o máximo de dispositivos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ])]
    public function subscribe(Request $request, PushSubscriptions $action): JsonResponse|Response
    {
        $data = $request->validate([
            'endpoint' => ['bail', 'required', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! WebPush::allowsEndpoint((string) $value)) {
                    $fail('El endpoint debe usar HTTPS en el puerto 443 y pertenecer a un proveedor de notificaciones push admitido.');
                }
            }],
            'keys' => ['required', 'array:p256dh,auth'],
            'keys.p256dh' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    WebPush::point((string) $value);
                } catch (InvalidArgumentException) {
                    $fail('La clave p256dh del dispositivo no es válida.');
                }
            }],
            'keys.auth' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]{16,50}$/'],
            'user_agent' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ], Validation::messages());
        /** @var User $user */
        $user = $request->user();

        /** @var array{endpoint: string, keys: array{p256dh: string, auth: string}, user_agent?: string|null} $data */
        return $this->respond(fn () => response()->json(['data' => $action->save($user, $data)->payload()]));
    }

    #[OA\Delete(path: '/api/v1/zenith/push/subscriptions', operationId: 'zenithPushUnsubscribe', tags: ['Zenith push'], security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['endpoint'], properties: [new OA\Property(property: 'endpoint', type: 'string', format: 'uri')])), responses: [
            new OA\Response(response: 204, description: 'Dispositivo dado de baja (también si no existía)'),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Validación'),
        ])]
    public function unsubscribe(Request $request, PushSubscriptions $action): Response
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']], Validation::messages());
        /** @var User $user */
        $user = $request->user();
        $action->delete($user, $data['endpoint']);

        return response()->noContent();
    }

    #[OA\Post(path: '/api/v1/zenith/push/test', operationId: 'zenithPushTest', tags: ['Zenith push'], security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 200, description: 'Notificación de prueba enviada a todos los dispositivos de la cuenta', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', ref: '#/components/schemas/ZenithPushResult')])),
        new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 503, description: 'Push sin configurar en el servidor'),
    ])]
    public function test(Request $request, SendToDevices $send): JsonResponse
    {
        if (! WebPush::configured()) {
            return response()->json(['message' => 'Las notificaciones push no están configuradas en el servidor.'], 503);
        }

        return response()->json(['data' => $send->execute((string) $request->user()->getAuthIdentifier(), self::TEST_PAYLOAD)]);
    }

    #[OA\Put(path: '/api/v1/zenith/push/rest', operationId: 'zenithPushRestSchedule', tags: ['Zenith push'], security: [['sessionCookie' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['fire_at'], properties: [
            new OA\Property(property: 'fire_at', type: 'string', format: 'date-time', description: 'Fin del descanso: entre 5 segundos y 15 minutos desde ahora'),
            new OA\Property(property: 'exercise_name', type: 'string', maxLength: 120, nullable: true),
            new OA\Property(property: 'target_seconds', type: 'integer', minimum: 0, maximum: 900, nullable: true),
        ])), responses: [
            new OA\Response(response: 200, description: 'Aviso programado; sustituye al pendiente', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'object', properties: [
                new OA\Property(property: 'scheduled', type: 'boolean'), new OA\Property(property: 'fire_at', type: 'string', format: 'date-time'),
            ])])),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'), new OA\Response(response: 422, description: 'Validación'),
        ])]
    public function scheduleRest(Request $request, RestAlarms $alarms): JsonResponse|Response
    {
        $data = $request->validate([
            'fire_at' => ['required', 'string', 'max:40', 'date'],
            'exercise_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'target_seconds' => ['sometimes', 'nullable', Validation::integer(), 'integer', 'min:0', 'max:900'],
        ], Validation::messages());

        return $this->respond(function () use ($request, $alarms, $data): JsonResponse {
            $fireAt = CarbonImmutable::parse($data['fire_at'])->utc();
            $now = CarbonImmutable::now();
            if ($fireAt->lt($now->addSeconds(5)) || $fireAt->gt($now->addMinutes(15))) {
                throw ZenithException::invalid('fire_at', 'El fin del descanso debe estar entre 5 segundos y 15 minutos desde ahora.');
            }
            $alarm = $alarms->schedule((string) $request->user()->getAuthIdentifier(), $fireAt, (string) ($data['exercise_name'] ?? ''), (int) ($data['target_seconds'] ?? 0));

            return response()->json(['data' => ['scheduled' => true, 'fire_at' => $alarm->fire_at->toISOString()]]);
        });
    }

    #[OA\Delete(path: '/api/v1/zenith/push/rest', operationId: 'zenithPushRestCancel', tags: ['Zenith push'], security: [['sessionCookie' => []]], responses: [
        new OA\Response(response: 204, description: 'Aviso pendiente cancelado (también si no había)'),
        new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin Zenith'),
    ])]
    public function cancelRest(Request $request, RestAlarms $alarms): Response
    {
        $alarms->cancel((string) $request->user()->getAuthIdentifier());

        return response()->noContent();
    }
}
