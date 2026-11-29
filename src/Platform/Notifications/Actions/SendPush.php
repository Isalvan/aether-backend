<?php

namespace Platform\Notifications\Actions;

use Illuminate\Support\Facades\Log;
use Platform\Notifications\Clients\FcmClient;
use Platform\Notifications\Models\PushDevice;
use Throwable;

/**
 * Avisa a los móviles de una cuenta registrados para una aplicación. Un aviso que falla nunca
 * interrumpe a quien lo pide: se registra y se sigue. Borra los tokens que FCM da por muertos
 * (app desinstalada o token sustituido) para no volver a intentarlo.
 */
class SendPush
{
    public function __construct(private FcmClient $fcm) {}

    /**
     * @param  array<string, string>  $data
     * @return int Avisos que FCM aceptó.
     */
    public function execute(string $userId, string $applicationKey, string $title, string $body, ?string $channelId = null, array $data = []): int
    {
        if (! $this->fcm->configured()) {
            return 0;
        }
        $delivered = 0;
        $devices = PushDevice::query()->where('user_id', $userId)->where('application_key', $applicationKey)->get();
        foreach ($devices as $device) {
            try {
                $result = $this->fcm->send($device->token, $title, $body, $channelId, $data);
            } catch (Throwable $exception) {
                Log::warning('No se pudo enviar un aviso push.', ['device_id' => $device->id, 'error' => $exception->getMessage()]);

                continue;
            }
            if ($result === FcmClient::SENT) {
                $delivered++;
            } elseif ($result === FcmClient::DEAD) {
                $device->delete();
            }
        }

        return $delivered;
    }
}
