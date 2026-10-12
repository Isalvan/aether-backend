<?php

namespace Platform\Events\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Platform\Events\Correlation;
use Platform\Events\Models\OutboxMessage;

class RecordOutboxMessage
{
    /**
     * Debe llamarse dentro de la transacción del cambio de negocio.
     *
     * @param  array<string, mixed>  $payload
     */
    public function execute(string $eventName, int $eventVersion, string $producer, string $aggregateType, string $aggregateId, array $payload = [], ?string $userId = null): OutboxMessage
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('El evento debe registrarse dentro de una transacción.');
        }

        if (strlen($eventName) > 160 || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D', $eventName) !== 1) {
            throw new InvalidArgumentException('El nombre del evento no es válido o supera los 160 caracteres.');
        }
        if ($eventVersion < 1) {
            throw new InvalidArgumentException('La versión del evento debe ser al menos 1.');
        }
        if (strlen($producer) > 60 || preg_match('/^[a-z][a-z0-9_-]*$/D', $producer) !== 1) {
            throw new InvalidArgumentException('El productor no es válido o supera los 60 caracteres.');
        }
        if (trim($aggregateType) === '' || mb_strlen($aggregateType) > 120) {
            throw new InvalidArgumentException('El tipo de agregado es obligatorio y no puede superar los 120 caracteres.');
        }
        if (! Str::isUuid($aggregateId) || ($userId !== null && ! Str::isUuid($userId))) {
            throw new InvalidArgumentException('Los identificadores del agregado y del usuario deben ser UUID válidos.');
        }

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            // Validar también objetos serializables y persistir exactamente los datos validados.
            /** @var array<string, mixed> $normalized */
            $normalized = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('El payload del evento debe ser JSON válido.');
        }
        if (strlen($json) > 16 * 1024) {
            throw new InvalidArgumentException('El payload del evento no puede superar los 16 KB.');
        }
        $this->validateKeys($normalized);
        $now = now()->utc();

        return OutboxMessage::create([
            'event_name' => $eventName,
            'event_version' => $eventVersion,
            'producer' => $producer,
            'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId,
            'user_id' => $userId,
            'correlation_id' => Correlation::current(),
            'payload' => $normalized,
            'occurred_at' => $now,
            'available_at' => $now,
        ]);
    }

    /** @param  array<array-key, mixed>  $payload */
    private function validateKeys(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (preg_match('/password|token|secret|cookie|authorization|email/i', (string) $key) === 1) {
                throw new InvalidArgumentException('El payload del evento contiene una clave de datos personales o secretos no permitida.');
            }
            if (is_array($value)) {
                $this->validateKeys($value);
            }
        }
    }
}
