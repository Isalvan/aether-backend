<?php

namespace Zenith\Push\Actions;

use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Zenith\Push\Models\PushSubscription;
use Zenith\Shared\Exceptions\ZenithException;

class PushSubscriptions
{
    public const MAX_DEVICES = 20;

    /**
     * Alta o renovación del dispositivo. El endpoint identifica el dispositivo: si estaba en otra cuenta
     * (otro usuario en el mismo navegador), pasa a esta.
     *
     * @param  array{endpoint: string, keys: array{p256dh: string, auth: string}, user_agent?: string|null}  $data
     */
    public function save(User $user, array $data): PushSubscription
    {
        return DB::transaction(function () use ($user, $data): PushSubscription {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $hash = PushSubscription::hash($data['endpoint']);
            $subscription = PushSubscription::query()->where('endpoint_hash', $hash)->lockForUpdate()->first();
            if ($subscription?->user_id !== $user->id
                && PushSubscription::query()->where('user_id', $user->id)->count() >= self::MAX_DEVICES) {
                throw ZenithException::invalid('endpoint', 'Has alcanzado el máximo de '.self::MAX_DEVICES.' dispositivos con notificaciones.');
            }
            $subscription ??= new PushSubscription;
            $subscription->user_id = $user->id;
            $subscription->endpoint = $data['endpoint'];
            $subscription->endpoint_hash = $hash;
            $subscription->p256dh = $data['keys']['p256dh'];
            $subscription->auth = $data['keys']['auth'];
            $subscription->user_agent = isset($data['user_agent']) ? mb_substr($data['user_agent'], 0, 300) : $subscription->user_agent;
            $subscription->touch();
            $subscription->save();

            return $subscription;
        });
    }

    public function delete(User $user, string $endpoint): void
    {
        PushSubscription::query()->where('user_id', $user->id)->where('endpoint_hash', PushSubscription::hash($endpoint))->delete();
    }
}
