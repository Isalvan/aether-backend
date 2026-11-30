<?php

namespace Zenith\Push\Actions;

use Throwable;
use Zenith\Push\Models\PushSubscription;
use Zenith\Push\WebPush;

/** Envía a todos los dispositivos de la cuenta; un fallo en uno no impide el resto y los que ya no existen se borran. */
class SendToDevices
{
    public function __construct(private WebPush $push) {}

    /**
     * @param  array<string, string>  $payload
     * @return array{sent: int, failed: int, removed: int}
     */
    public function execute(string $userId, array $payload): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'removed' => 0];
        if (! WebPush::configured()) {
            return $result;
        }
        foreach (PushSubscription::query()->where('user_id', $userId)->orderBy('created_at')->get() as $subscription) {
            try {
                $response = $this->push->send($subscription->device(), $payload, now()->getTimestamp());
            } catch (Throwable) {
                // Nunca se registran el endpoint ni las claves del dispositivo.
                $result['failed']++;

                continue;
            }
            if ($response['ok']) {
                $result['sent']++;
            } else {
                $result['failed']++;
            }
            if ($response['gone']) {
                $subscription->delete();
                $result['removed']++;
            }
        }

        return $result;
    }
}
