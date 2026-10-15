<?php

namespace Platform\Notifications\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Platform\Applications\Models\Application;
use Platform\Identity\Enums\UserStatus;
use Platform\Identity\Models\User;
use Platform\Notifications\Exceptions\NotificationRecipientNotFound;
use Platform\Notifications\Models\Notification;
use Platform\Realtime\Actions\NotifyChange;

class SendNotification
{
    /** @param array<array-key, mixed> $context Claves de texto; valores escalares o nulos. Se valida en ejecución. */
    public function execute(string $userId, string $type, string $title, string $body, ?string $applicationKey = null, ?string $actionUrl = null, array $context = [], ?CarbonInterface $expiresAt = null): Notification
    {
        if (! Str::isUuid($userId) || ! User::query()->whereKey($userId)->where('status', '!=', UserStatus::DELETED->value)->exists()) {
            throw new NotificationRecipientNotFound;
        }

        if (mb_strlen($type) > 100 || ! preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/D', $type)) {
            throw new InvalidArgumentException('El tipo de notificación no es válido o supera los 100 caracteres.');
        }
        if (trim($title) === '' || mb_strlen($title) > 200) {
            throw new InvalidArgumentException('El título es obligatorio y no puede superar los 200 caracteres.');
        }
        if (trim($body) === '' || mb_strlen($body) > 2000) {
            throw new InvalidArgumentException('El cuerpo es obligatorio y no puede superar los 2000 caracteres.');
        }
        if ($actionUrl !== null && (mb_strlen($actionUrl) > 2000
            || ! str_starts_with($actionUrl, '/') || str_starts_with($actionUrl, '//')
            || str_starts_with($actionUrl, '/\\') || preg_match('/[\s\p{C}]/u', $actionUrl) !== 0)) {
            throw new InvalidArgumentException('La ruta de acción debe ser interna, sin espacios ni caracteres de control y de hasta 2000 caracteres.');
        }
        if (count($context) > 20) {
            throw new InvalidArgumentException('El contexto no puede contener más de 20 claves.');
        }
        foreach ($context as $key => $value) {
            if (! is_string($key) || preg_match('/password|token|secret|cookie|authorization/i', $key)
                || (! is_scalar($value) && $value !== null)) {
                throw new InvalidArgumentException('El contexto debe tener claves de texto sin secretos y valores escalares o nulos.');
            }
        }
        try {
            $serialized = json_encode((object) $context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new InvalidArgumentException('El contexto no se puede serializar como JSON.');
        }
        if (strlen($serialized) > 4096) {
            throw new InvalidArgumentException('El contexto serializado no puede superar los 4 KB.');
        }
        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo(now())) {
            throw new InvalidArgumentException('La caducidad debe ser una fecha futura.');
        }

        $application = null;
        if ($applicationKey !== null) {
            $application = Application::query()->where('key', $applicationKey)->first();
            if ($application === null) {
                throw new InvalidArgumentException('La aplicación de origen no existe en el catálogo.');
            }
        }

        $notification = Notification::query()->create([
            'user_id' => $userId,
            'application_id' => $application?->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'action_url' => $actionUrl,
            'context' => $context,
            'expires_at' => $expiresAt?->copy()->utc(),
        ]);
        app(NotifyChange::class)->execute($userId, 'platform', 'notifications', 'created', [$notification->id]);

        return $notification;
    }
}
