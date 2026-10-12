<?php

namespace Platform\Notifications\Consumers;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Platform\Applications\Models\Application;
use Platform\Events\Contracts\EventConsumer;
use Platform\Events\Envelope;
use Platform\Notifications\Actions\SendNotification;
use Platform\Notifications\Exceptions\NotificationRecipientNotFound;

class NotificationsConsumer implements EventConsumer
{
    public function __construct(private SendNotification $send) {}

    public function handle(Envelope $envelope): void
    {
        if (! in_array($envelope->name, ['platform.user.registered', 'platform.application.access_granted'], true)) {
            return;
        }

        $userId = $envelope->payload['user_id'] ?? null;
        if (! is_string($userId) || ! Str::isUuid($userId)) {
            throw new InvalidArgumentException('El evento debe contener un user_id UUID válido.');
        }

        $application = null;
        if ($envelope->name === 'platform.application.access_granted') {
            $applicationId = $envelope->payload['application_id'] ?? null;
            $key = $envelope->payload['application_key'] ?? null;
            if (! is_string($applicationId) || ! Str::isUuid($applicationId) || ! is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException('El evento debe contener application_id y application_key válidos.');
            }
            $application = Application::query()->where('key', $key)->first();
            if ($application === null) {
                return;
            }
            if ($application->id !== $applicationId) {
                throw new InvalidArgumentException('La clave y el identificador de la aplicación no coinciden.');
            }
        }

        try {
            if ($application === null) {
                $this->send->execute($userId, 'platform.welcome', 'Te damos la bienvenida a Aether', 'Tu cuenta está lista. Aquí verás los avisos de tus aplicaciones.');
            } else {
                $this->send->execute(
                    $userId, 'platform.application.access_granted',
                    'Tienes acceso a '.$application->name,
                    'Un administrador te ha dado acceso a '.$application->name.'.',
                    applicationKey: $application->key,
                    context: ['application_key' => $application->key],
                );
            }
        } catch (NotificationRecipientNotFound) {
            // La eliminación del destinatario es definitiva; no se reintenta.
        }
    }
}
