<?php

namespace Platform\Events;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Platform\Events\Models\OutboxMessage;

/**
 * Sobre común de los eventos de integración. Es el contrato estable entre módulos:
 * un cambio incompatible del payload exige una versión nueva del evento.
 */
final readonly class Envelope
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $version,
        public string $producer,
        public CarbonImmutable $occurredAt,
        public string $correlationId,
        public string $aggregateType,
        public string $aggregateId,
        public ?string $userId,
        public array $payload,
    ) {}

    public static function fromOutbox(OutboxMessage $message): self
    {
        return new self(
            id: $message->id,
            name: $message->event_name,
            version: $message->event_version,
            producer: $message->producer,
            occurredAt: $message->occurred_at->toImmutable()->utc(),
            correlationId: $message->correlation_id,
            aggregateType: $message->aggregate_type,
            aggregateId: $message->aggregate_id,
            userId: $message->user_id,
            payload: $message->payload,
        );
    }

    /**
     * @throws InvalidArgumentException si el mensaje no es un sobre válido.
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('El mensaje no es JSON válido.');
        }

        if (! is_array($data)) {
            throw new InvalidArgumentException('El mensaje no es un sobre de evento.');
        }

        $aggregate = is_array($data['aggregate'] ?? null) ? $data['aggregate'] : [];
        $userId = $data['user_id'] ?? null;
        $payload = $data['payload'] ?? null;

        $valid = Str::isUuid($data['id'] ?? null)
            && is_string($data['name'] ?? null) && $data['name'] !== ''
            && is_int($data['version'] ?? null) && $data['version'] > 0
            && is_string($data['producer'] ?? null) && $data['producer'] !== ''
            && is_string($data['occurred_at'] ?? null)
            && Str::isUuid($data['correlation_id'] ?? null)
            && is_string($aggregate['type'] ?? null) && $aggregate['type'] !== ''
            && Str::isUuid($aggregate['id'] ?? null)
            && ($userId === null || Str::isUuid($userId))
            && is_array($payload);

        if (! $valid) {
            throw new InvalidArgumentException('El sobre del evento está incompleto o es inválido.');
        }

        try {
            $occurredAt = CarbonImmutable::parse($data['occurred_at'])->utc();
        } catch (\Throwable) {
            throw new InvalidArgumentException('La fecha del evento es inválida.');
        }

        return new self(
            id: $data['id'],
            name: $data['name'],
            version: $data['version'],
            producer: $data['producer'],
            occurredAt: $occurredAt,
            correlationId: $data['correlation_id'],
            aggregateType: $aggregate['type'],
            aggregateId: $aggregate['id'],
            userId: $userId,
            payload: $payload,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'version' => $this->version,
            'producer' => $this->producer,
            'occurred_at' => $this->occurredAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'correlation_id' => $this->correlationId,
            'aggregate' => ['type' => $this->aggregateType, 'id' => $this->aggregateId],
            'user_id' => $this->userId,
            // Un payload vacío debe viajar como objeto JSON, no como lista.
            'payload' => $this->payload === [] ? new \stdClass : $this->payload,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
