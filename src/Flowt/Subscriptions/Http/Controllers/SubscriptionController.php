<?php

namespace Flowt\Subscriptions\Http\Controllers;

use DateTimeImmutable;
use Flowt\Settings\Models\FlowtSettings;
use Flowt\Subscriptions\Actions\CreateSubscription;
use Flowt\Subscriptions\Actions\DeleteSubscription;
use Flowt\Subscriptions\Actions\UpdateSubscription;
use Flowt\Subscriptions\Exceptions\SubscriptionRejected;
use Flowt\Subscriptions\Http\SubscriptionInput;
use Flowt\Subscriptions\Http\SubscriptionResource;
use Flowt\Subscriptions\Models\Subscription;
use Flowt\Subscriptions\SubscriptionCalendar;
use Flowt\Subscriptions\SubscriptionMath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

#[OA\Tag(name: 'Flowt · Suscripciones', description: 'Suscripciones privadas y próximos cobros en el calendario local')]
class SubscriptionController
{
    #[OA\Get(path: '/api/v1/flowt/subscriptions', operationId: 'flowtSubscriptionIndex', summary: 'Listar suscripciones propias y totales de las efectivamente activas', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        parameters: [new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['active', 'inactive', 'all'], default: 'all'))],
        responses: [new OA\Response(response: 200, description: 'Suscripciones y totales', content: new OA\JsonContent(ref: '#/components/schemas/FlowtSubscriptionListResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 422, description: 'Filtro inválido')])]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'in:active,inactive,all']]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $today = SubscriptionCalendar::today($userId);
        $all = Subscription::query()->where('user_id', $userId)->with('wallet')->orderBy('name')->orderBy('id')->get();
        $active = $all->filter(fn (Subscription $subscription): bool => SubscriptionMath::isEffectivelyActive($subscription, $today));
        $status = $data['status'] ?? 'all';
        $base = FlowtSettings::forUser($userId)->base_currency;
        $visible = $all->filter(fn (Subscription $subscription): bool => $status === 'all'
            || SubscriptionMath::isEffectivelyActive($subscription, $today) === ($status === 'active'));

        return response()->json([
            'data' => $visible->map(fn (Subscription $subscription): array => SubscriptionResource::make($subscription, $today))->values()->all(),
            // Los totales nunca mezclan divisas: los principales son los de la divisa base.
            'meta' => ['currency' => $base, 'monthly_total_minor' => SubscriptionMath::monthlyTotalMinor($active->where('currency', $base)),
                'yearly_total_minor' => SubscriptionMath::yearlyTotalMinor($active->where('currency', $base)), 'count_active' => $active->count(),
                'totals' => $active->groupBy('currency')->sortKeys()->map(fn ($group, string $currency): array => [
                    'currency' => $currency, 'monthly_total_minor' => SubscriptionMath::monthlyTotalMinor($group),
                    'yearly_total_minor' => SubscriptionMath::yearlyTotalMinor($group), 'count_active' => $group->count(),
                ])->values()->all()],
        ]);
    }

    #[OA\Post(path: '/api/v1/flowt/subscriptions', operationId: 'flowtSubscriptionStore', summary: 'Crear una suscripción y mantener su cartera', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtCreateSubscriptionRequest')),
        responses: [new OA\Response(response: 201, description: 'Suscripción creada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtSubscriptionResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 422, description: 'Datos inválidos')])]
    public function store(Request $request, CreateSubscription $create): JsonResponse
    {
        $data = $request->validate(SubscriptionInput::rules());
        /** @var User $user */
        $user = $request->user();
        try {
            $subscription = $create->execute($user, $data);
        } catch (SubscriptionRejected $exception) {
            return $this->rejected($exception);
        }

        return response()->json(['data' => SubscriptionResource::make($subscription, SubscriptionCalendar::today($user->id))], 201);
    }

    #[OA\Get(path: '/api/v1/flowt/subscriptions/{subscription}', operationId: 'flowtSubscriptionShow', summary: 'Consultar una suscripción propia', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        parameters: [new OA\Parameter(name: 'subscription', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Suscripción', content: new OA\JsonContent(ref: '#/components/schemas/FlowtSubscriptionResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Suscripción no encontrada')])]
    public function show(Request $request, string $subscription): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $model = Subscription::query()->where('user_id', $userId)->whereKey($subscription)->with('wallet')->first();

        return $model === null ? $this->notFound() : response()->json(['data' => SubscriptionResource::make($model, SubscriptionCalendar::today($userId))]);
    }

    #[OA\Patch(path: '/api/v1/flowt/subscriptions/{subscription}', operationId: 'flowtSubscriptionUpdate', summary: 'Editar una suscripción o programar o retirar su baja', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        parameters: [new OA\Parameter(name: 'subscription', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtUpdateSubscriptionRequest')),
        responses: [new OA\Response(response: 200, description: 'Suscripción editada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtSubscriptionResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Suscripción no encontrada'), new OA\Response(response: 422, description: 'Datos inválidos o cambio de divisa')])]
    public function update(Request $request, string $subscription, UpdateSubscription $update): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! Subscription::query()->where('user_id', $user->id)->whereKey($subscription)->exists()) {
            return $this->notFound();
        }
        $data = $request->validate(SubscriptionInput::rules(true));
        try {
            $model = $update->execute($user, $subscription, $data);
        } catch (SubscriptionRejected $exception) {
            return $this->rejected($exception);
        }

        return $model === null ? $this->notFound() : response()->json(['data' => SubscriptionResource::make($model, SubscriptionCalendar::today($user->id))]);
    }

    #[OA\Post(path: '/api/v1/flowt/subscriptions/{subscription}/cancel', operationId: 'flowtSubscriptionCancel', summary: 'Programar la baja en el próximo cobro o retirarla', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        description: 'Como «Cancelar» en Flowt: sigue activa hasta su próximo cobro posterior a hoy, que ya no se produce (cancel_effective_date). Con undo = true retira la baja.',
        parameters: [new OA\Parameter(name: 'subscription', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'undo', type: 'boolean', default: false)])),
        responses: [new OA\Response(response: 200, description: 'Suscripción', content: new OA\JsonContent(ref: '#/components/schemas/FlowtSubscriptionResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Suscripción no encontrada')])]
    public function cancel(Request $request, string $subscription, UpdateSubscription $update): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $model = Subscription::query()->where('user_id', $user->id)->whereKey($subscription)->first();
        if ($model === null) {
            return $this->notFound();
        }
        $undo = $request->validate(['undo' => ['sometimes', 'boolean']])['undo'] ?? false;
        $date = $undo ? null : SubscriptionMath::nextCharge($model, SubscriptionCalendar::today($user->id), false);
        try {
            $model = $update->execute($user, $model->id, ['cancel_effective_date' => $date]);
        } catch (SubscriptionRejected $exception) {
            return $this->rejected($exception);
        }

        return $model === null ? $this->notFound() : response()->json(['data' => SubscriptionResource::make($model, SubscriptionCalendar::today($user->id))]);
    }

    #[OA\Delete(path: '/api/v1/flowt/subscriptions/{subscription}', operationId: 'flowtSubscriptionDestroy', summary: 'Eliminar lógicamente una suscripción y conservar los enlaces históricos', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        parameters: [new OA\Parameter(name: 'subscription', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 204, description: 'Suscripción eliminada'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Suscripción no encontrada')])]
    public function destroy(Request $request, string $subscription, DeleteSubscription $delete): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        try {
            $deleted = $delete->execute($user, $subscription);
        } catch (SubscriptionRejected $exception) {
            return $this->rejected($exception);
        }

        return $deleted ? response()->noContent() : $this->notFound();
    }

    #[OA\Get(path: '/api/v1/flowt/subscriptions/upcoming', operationId: 'flowtSubscriptionUpcoming', summary: 'Consultar todos los próximos cobros en la ventana local, hasta la baja efectiva', security: [['sessionCookie' => []]], tags: ['Flowt · Suscripciones'],
        parameters: [new OA\Parameter(name: 'days', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 366, default: 30))],
        responses: [new OA\Response(response: 200, description: 'Cobros ordenados por fecha', content: new OA\JsonContent(ref: '#/components/schemas/FlowtSubscriptionUpcomingResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 422, description: 'Ventana inválida')])]
    public function upcoming(Request $request): JsonResponse
    {
        $data = $request->validate(['days' => ['sometimes', 'integer', 'between:1,366']]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $today = SubscriptionCalendar::today($userId);
        // La ventana incluye hoy y los siguientes days-1 días de calendario.
        $end = (new DateTimeImmutable($today))->modify('+'.(($data['days'] ?? 30) - 1).' days')->format('Y-m-d');
        $charges = [];
        foreach (Subscription::query()->where('user_id', $userId)->get() as $subscription) {
            if (! SubscriptionMath::isEffectivelyActive($subscription, $today)) {
                continue;
            }
            $date = SubscriptionMath::nextCharge($subscription, $today);
            while ($date <= $end && SubscriptionMath::isEffectivelyActive($subscription, $date)) {
                $charges[] = ['subscription_id' => $subscription->id, 'name' => $subscription->name,
                    'date' => $date, 'user_amount_minor' => $subscription->userAmountMinor(),
                    'currency' => $subscription->currency, 'wallet_id' => $subscription->wallet_id];
                $date = SubscriptionMath::nextCharge($subscription, $date, false);
            }
        }
        usort($charges, fn (array $a, array $b): int => [$a['date'], $a['name'], $a['subscription_id']] <=> [$b['date'], $b['name'], $b['subscription_id']]);

        return response()->json(['data' => $charges]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Suscripción no encontrada.'], 404);
    }

    private function rejected(SubscriptionRejected $exception): JsonResponse
    {
        return response()->json(['message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]]], $exception->status);
    }
}
